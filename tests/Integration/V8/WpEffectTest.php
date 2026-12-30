<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\V8;

use League\Tactician\CommandBus;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use TangibleDDD\Application\Events\IntegrationEnvelope;
use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\Runtime\Effects\EffectInProgress;
use TangibleDDD\Runtime\Effects\EffectInsideTransaction;
use TangibleDDD\Runtime\Effects\EffectMiddleware;
use TangibleDDD\Runtime\Effects\EffectResult;
use TangibleDDD\Runtime\Effects\NoEffectJournal;
use TangibleDDD\Runtime\Effects\RecordEffect;
use TangibleDDD\Runtime\FrozenClock;
use TangibleDDD\Runtime\Ids\DeterministicCommandId;
use TangibleDDD\Runtime\Lock\LockNotAcquired;
use TangibleDDD\Runtime\TransactionFailed;
use TangibleDDD\Tests\Integration\V8\Fakes\V8ChargeFailed;
use TangibleDDD\Tests\Integration\V8\Fakes\V8Deposit;
use TangibleDDD\Tests\Integration\V8\Fakes\V8Fact;
use TangibleDDD\Tests\Integration\V8\Fakes\V8SuppliedConnectionConfig;
use TangibleDDD\WordPress\Adapter\WpdbEffectJournal;
use TangibleDDD\WordPress\Adapter\WpdbHostConnection;
use TangibleDDD\WordPress\Adapter\WpdbTransactionBoundary;
use TangibleDDD\WordPress\Adapter\WpDeliveryLedger;
use TangibleDDD\WordPress\Adapter\WpEffectLock;
use TangibleDDD\WordPress\Adapter\WpEffectRepair;
use TangibleDDD\WordPress\Adapter\WpLedgeredDelivery;
use TangibleDDD\WordPress\Adapter\WpOperatorView;

use function TangibleDDD\WordPress\ddd_maybe_migrate;
use function TangibleDDD\WordPress\ddd_schema_version_key;
use function TangibleDDD\WordPress\integration_listener;
use function TangibleDDD\WordPress\register_delivery_hooks;

/**
 * External effects on real WordPress (ADR 0031): the shipped bus definition,
 * the `$wpdb` journal, and two workers with one key, the second on a MySQL
 * session of its own.
 */
final class WpEffectTest extends V8TestCase {

  private const EVENT_ID = 'f0000000-0000-4000-8000-0000000000ee';

  /** @var list<\wpdb> */
  private array $sessions = [];

  protected function setUp(): void {
    parent::setUp();
    $this->installCurrent();
    WpLedgeredDelivery::reset_for_tests();
    V8Deposit::reset();
    V8ChargeFailed::$sent = V8ChargeFailed::$ids = [];
  }

  protected function tearDown(): void {
    foreach ($this->sessions as $session) {
      $session->close();
    }
    $this->sessions = [];
    $GLOBALS['wpdb'] = $this->wpdb;
    V8Deposit::reset();
    WpLedgeredDelivery::reset_for_tests();
    parent::tearDown();
  }

  private function session(): \wpdb {
    $session = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $session->set_prefix($this->wpdb->prefix);
    return $this->sessions[] = $session;
  }

  /** Run $work as another worker: WordPress' connection is its own session. */
  private function elsewhere(callable $work): mixed {
    $GLOBALS['wpdb'] = $this->session();
    try {
      return $work();
    } finally {
      $GLOBALS['wpdb'] = $this->wpdb;
    }
  }

  /** The command bus of the consumer template, compiled as a plugin's container is. */
  private function bus(): CommandBus {
    $container = new ContainerBuilder();
    $loader = new YamlFileLoader($container, new FileLocator(dirname(__DIR__, 3) . '/packages/ddd-wp/wordpress/di'));
    $loader->load('tactician.yaml');
    $loader->load('services.yaml');
    $container->register(IDDDConfig::class)->setSynthetic(true)->setPublic(true);
    $container->compile();
    $container->set(IDDDConfig::class, $this->config);
    return $container->get(CommandBus::class);
  }

  /** The effect stage alone, not waiting for a lock another worker holds. */
  private function impatient(V8Deposit $command): mixed {
    return (new EffectMiddleware(consumer: $this->config, lock: new WpEffectLock($this->config, 0)))
      ->execute($command, static fn (RecordEffect $r) => (new WpdbTransactionBoundary())->run($r->apply(...)));
  }

  private function journal(): WpdbEffectJournal {
    return new WpdbEffectJournal($this->config);
  }

  /** @return list<string> external refs whose record() committed, as another session sees them */
  private function recorded(): array {
    $names = $this->elsewhere(static fn () => $GLOBALS['wpdb']->get_col("SELECT option_name FROM `{$GLOBALS['wpdb']->options}` WHERE option_name LIKE 'ddd8it\\_deposit\\_%' ORDER BY option_name"));
    return array_map(static fn (string $name) => (string) preg_replace('/^ddd8it_deposit_\d+_/', '', $name), $names);
  }

  private function deliver(int $n = 1): void {
    do_action(V8Fact::integration_action(), IntegrationEnvelope::wrap((new V8Fact($n))->integration_payload(), '44444444-4444-4444-8444-4444444444ee', 1, self::EVENT_ID));
  }

  // ── the shipped bus ──────────────────────────────────────────────────────

  public function test_a_consumer_bus_performs_outside_the_transaction_and_records_once(): void {
    $bus = $this->bus();
    $in_transaction = null;
    V8Deposit::$during_perform = static function () use (&$in_transaction): void {
      $in_transaction = (new WpdbTransactionBoundary())->is_active();
    };

    $first = $bus->handle(new V8Deposit(1));
    $again = $bus->handle(new V8Deposit(1));

    self::assertFalse($in_transaction);
    self::assertSame('dep-1', $first->external_ref);
    self::assertEquals($first, $again);
    self::assertSame(1, V8Deposit::$performs);
    self::assertSame(['dep-1'], $this->recorded());
    self::assertTrue($this->journal()->find_entry('deposit:1')?->is_recorded());
  }

  public function test_a_failed_record_rolls_back_and_the_retry_reuses_the_stored_result(): void {
    $bus = $this->bus();
    V8Deposit::$record_failures = 1;

    try {
      $bus->handle(new V8Deposit(1));
      self::fail('record() must fail');
    } catch (\RuntimeException $e) {
      self::assertSame('domain write failed', $e->getMessage());
    }
    self::assertSame([], $this->recorded());
    self::assertFalse($this->journal()->find_entry('deposit:1')?->is_recorded(), 'stored, not recorded');

    $bus->handle(new V8Deposit(1));

    self::assertSame(1, V8Deposit::$performs);
    self::assertSame(['dep-1'], $this->recorded());
  }

  /** Without the check the domain write is lost and the mark stays, so no retry would ever make up for it. */
  public function test_a_connection_lost_while_recording_leaves_the_effect_to_be_recorded(): void {
    $bus = $this->bus();
    $cut = function (string $sql) use (&$cut): string {
      if (str_contains($sql, 'ddd_effect_journal') && str_starts_with(ltrim($sql), 'UPDATE')) {
        remove_filter('query', $cut);
        $id = (int) mysqli_thread_id($this->wpdb->dbh);
        $this->session()->query("KILL $id");
        usleep(200000);
      }
      return $sql;
    };
    add_filter('query', $cut);
    try {
      $bus->handle(new V8Deposit(1));
      self::fail('the lost connection must surface');
    } catch (TransactionFailed) {
    } finally {
      remove_filter('query', $cut);
    }
    self::assertSame([], $this->recorded());
    self::assertFalse($this->journal()->find_entry('deposit:1')?->is_recorded());

    $bus->handle(new V8Deposit(1));

    self::assertSame(1, V8Deposit::$performs);
    self::assertSame(['dep-1'], $this->recorded());
  }

  public function test_an_effect_is_refused_before_it_performs_inside_a_transaction_or_without_the_journal_table(): void {
    $bus = $this->bus();
    try {
      (new WpdbTransactionBoundary())->run(static fn () => $bus->handle(new V8Deposit(1)));
      self::fail('expected EffectInsideTransaction');
    } catch (EffectInsideTransaction) {
    }

    update_option(ddd_schema_version_key($this->config), 13, false);
    try {
      $bus->handle(new V8Deposit(1));
      self::fail('expected NoEffectJournal');
    } catch (NoEffectJournal) {
    }

    self::assertSame(0, V8Deposit::$performs);
  }

  // ── two workers ──────────────────────────────────────────────────────────

  public function test_a_second_worker_does_not_perform_and_gets_the_first_ones_result_later(): void {
    $refused = null;
    V8Deposit::$during_perform = function () use (&$refused): void {
      V8Deposit::$during_perform = null;
      try {
        $this->elsewhere(fn () => $this->impatient(new V8Deposit(1)));
      } catch (EffectInProgress $e) {
        $refused = $e;
      }
    };

    $first = $this->impatient(new V8Deposit(1));

    self::assertInstanceOf(EffectInProgress::class, $refused);
    self::assertSame(1, V8Deposit::$performs);
    self::assertEquals($first, $this->elsewhere(fn () => $this->impatient(new V8Deposit(1))));
    self::assertSame(1, V8Deposit::$performs);
    self::assertSame(['dep-1'], $this->recorded());
  }

  public function test_workers_with_other_keys_or_other_consumers_do_not_wait_for_each_other(): void {
    $other = new \TangibleDDD\Infra\DDDConfig('ddd8it_other', 'Other', '1.0');
    $ran = (new WpEffectLock($this->config, 0))->hold('k', fn () => $this->elsewhere(fn () => [
      (new WpEffectLock($this->config, 0))->hold('K', static fn () => 'another key'),
      (new WpEffectLock($other, 0))->hold('k', static fn () => 'another consumer'),
    ]));

    self::assertSame(['another key', 'another consumer'], $ran);
  }

  public function test_the_lock_of_a_worker_that_dies_is_free(): void {
    $this->elsewhere(function (): void {
      $lock = new WpEffectLock($this->config, 0);
      $lock->hold('k', static fn () => $GLOBALS['wpdb']->close());
    });

    self::assertSame('ran', (new WpEffectLock($this->config, 5))->hold('k', static fn () => 'ran'));
  }

  /** Waiting would never end on a server that cannot lock, so it has to count as a failure. */
  public function test_a_server_that_cannot_lock_is_a_failure_and_not_another_worker(): void {
    $broken = static fn (string $sql): string => str_contains($sql, 'GET_LOCK') ? 'SELECT no_such_function()' : $sql;
    add_filter('query', $broken);
    $suppressed = $this->wpdb->suppress_errors(true);
    try {
      $this->impatient(new V8Deposit(1));
      self::fail('expected LockNotAcquired');
    } catch (LockNotAcquired) {
    } finally {
      remove_filter('query', $broken);
      $this->wpdb->suppress_errors($suppressed);
    }

    self::assertSame(0, V8Deposit::$performs);
  }

  // ── as a listener ────────────────────────────────────────────────────────

  /** A listener has one attempt by default. Running into another worker must not spend it and send the failure command. */
  public function test_a_listener_that_meets_another_worker_waits_without_spending_its_attempt(): void {
    register_delivery_hooks($this->config);
    integration_listener(V8Fact::class, static fn (V8Fact $e) => new V8Deposit($e->n));
    V8Deposit::$dispatch = fn (V8Deposit $c) => $this->impatient($c);
    [$id] = WpLedgeredDelivery::subscribers(V8Fact::integration_action());
    $ledger = new WpDeliveryLedger($this->config->prefix());

    $held = $this->session();
    $this->elsewhere(fn () => (new WpEffectLock($this->config, 0))->hold('deposit:1', function () use ($held): void {
      $GLOBALS['wpdb'] = $this->wpdb;
      $this->deliver();
      $GLOBALS['wpdb'] = end($this->sessions);
    }));

    self::assertSame(0, V8Deposit::$performs);
    self::assertSame(0, $ledger->attempts($id, self::EVENT_ID));
    self::assertFalse($ledger->exhausted($id, self::EVENT_ID));
    self::assertSame([], V8ChargeFailed::$sent);

    $pending = $this->pendingActions('ddd8it_ddd_redeliver');
    self::assertCount(1, $pending);
    \ActionScheduler::runner()->process_action($pending[0]->id, 'ddd-v8-test');

    self::assertSame(1, V8Deposit::$performs);
    self::assertTrue($ledger->delivered($id, self::EVENT_ID));
    self::assertSame([], V8ChargeFailed::$sent);
  }

  public function test_a_listener_out_of_attempts_sends_the_failure_command_with_an_id_of_the_fact(): void {
    register_delivery_hooks($this->config);
    integration_listener(V8Fact::class, static fn (V8Fact $e) => new V8Deposit($e->n));
    V8Deposit::$dispatch = fn (V8Deposit $c) => $this->impatient($c);
    V8Deposit::$record_failures = 1;
    [$id] = WpLedgeredDelivery::subscribers(V8Fact::integration_action());

    $this->deliver(4);
    $this->deliver(4);

    self::assertSame([['n' => 4, 'error' => 'domain write failed']], V8ChargeFailed::$sent);
    self::assertSame([DeterministicCommandId::for_fact(self::EVENT_ID, "$id#failure")], V8ChargeFailed::$ids);
  }

  /** Looking for a failure command asks the listener for its command again. One that cannot answer must still end. */
  public function test_a_listener_that_cannot_build_its_command_ends_at_its_budget(): void {
    register_delivery_hooks($this->config);
    integration_listener(V8Fact::class, static fn (V8Fact $e) => throw new \RuntimeException("no order for $e->n"));
    [$id] = WpLedgeredDelivery::subscribers(V8Fact::integration_action());

    $this->deliver(4);

    self::assertTrue((new WpDeliveryLedger($this->config->prefix()))->exhausted($id, self::EVENT_ID));
    self::assertSame([], $this->pendingActions('ddd8it_ddd_redeliver'));
  }

  // ── the journal ──────────────────────────────────────────────────────────

  public function test_a_result_round_trips_and_keys_are_compared_byte_for_byte(): void {
    $data = ['customer' => 'cus_1', 'ratio' => 1.0, 'live' => false, 'note' => null, 'name' => "naïve \u{1F600} 100% 'q' \\", 'lines' => [['qty' => 2]], 'z' => 1, 'a' => 2];
    $this->journal()->store('stripe:Ünï:1', new EffectResult($data, 'cus_1'));
    $this->journal()->store('empty', new EffectResult());

    $entry = $this->elsewhere(fn () => $this->journal()->find_entry('stripe:Ünï:1'));
    self::assertSame($data, $entry?->result->data);
    self::assertSame('cus_1', $entry->result->external_ref);
    self::assertNull($this->journal()->find('STRIPE:Ünï:1'));
    self::assertSame([[], null], [$this->journal()->find('empty')?->data, $this->journal()->find('empty')?->external_ref]);
  }

  /** WordPress runs MySQL without strict mode, where a long key would be cut off and never found again. */
  public function test_a_key_too_long_for_the_column_is_refused_before_the_effect_performs(): void {
    try {
      $this->impatient(new V8Deposit(1, str_repeat('k', 192)));
      self::fail('expected a refusal');
    } catch (\RuntimeException $e) {
      self::assertStringContainsString('191', $e->getMessage());
    }
    self::assertSame(0, V8Deposit::$performs);

    $this->journal()->store(str_repeat('é', 191), new EffectResult([], 'fits'));
    self::assertSame('fits', $this->journal()->find(str_repeat('é', 191))?->external_ref);
  }

  public function test_marks_and_invalidations_commit_or_roll_back_with_the_command(): void {
    $journal = $this->journal();
    $journal->store('k', new EffectResult(['v' => 1]));
    $rolled_back = static function (callable $work): void {
      try {
        (new WpdbTransactionBoundary())->run(static function () use ($work): never {
          $work();
          throw new \DomainException('the command failed');
        });
      } catch (\DomainException) {
      }
    };

    $rolled_back(static fn () => $journal->mark_recorded('k'));
    self::assertFalse($journal->find_entry('k')?->is_recorded());

    $journal->mark_recorded('k');
    $rolled_back(static fn () => $journal->invalidate('k', 'undone'));
    self::assertTrue($journal->find_entry('k')?->is_recorded());

    $journal->invalidate('k', 'deleted at the provider');
    self::assertNull($journal->find('k'));

    $journal->store('k', new EffectResult(['v' => 2]));
    self::assertSame(['v' => 2], $journal->find('k')?->data);
    self::assertFalse($journal->find_entry('k')->is_recorded(), 'a new result has yet to be recorded');
    self::assertSame(
      [['invalidation_reason' => 'deleted at the provider', 'invalidations' => '1']],
      $this->rows("SELECT invalidation_reason, invalidations FROM `{$this->table('ddd_effect_journal')}`"),
    );
  }

  public function test_a_supplied_connection_carries_the_journal_with_the_consumers_own_writes(): void {
    $connection = new WpdbHostConnection($this->session());
    $journal = new WpdbEffectJournal(new V8SuppliedConnectionConfig($this->config, $connection));
    $journal->store('k', new EffectResult());

    $connection->begin();
    $journal->mark_recorded('k');
    self::assertFalse($this->journal()->find_entry('k')?->is_recorded(), 'not visible to $wpdb before the commit');
    $connection->rollback();
    self::assertFalse($journal->find_entry('k')?->is_recorded());
  }

  // ── operating it ─────────────────────────────────────────────────────────

  public function test_an_unrecorded_effect_is_listed_and_can_be_invalidated(): void {
    $clock = new FrozenClock(new \DateTimeImmutable('2026-12-30 12:00:00', new \DateTimeZone('UTC')));
    (new WpdbEffectJournal($this->config, $clock))->store('deposit:1', new EffectResult([], 'dep-1'));
    $view = new WpOperatorView($this->config, $clock);
    self::assertSame([], $view->list('effect'), 'the record may still follow');
    $clock->advance('PT6M');

    [$item] = $view->list();
    self::assertSame(['effect', 'deposit:1', '2026-12-30 12:00:00', ['invalidate']], [$item['layer'], $item['key'], $item['first_seen'], $item['repair_actions']]);

    $repair = new WpEffectRepair($this->config);
    self::assertTrue($repair->invalidate('deposit:1', 'refunded by hand'));
    self::assertFalse($repair->invalidate('deposit:1', 'refunded by hand'), 'nothing left to invalidate');
    self::assertSame([], $view->list('effect'));
  }

  public function test_an_upgrade_from_0_9_7_creates_the_journal(): void {
    $this->wpdb->query("DROP TABLE `{$this->table('ddd_effect_journal')}`");
    update_option(ddd_schema_version_key($this->config), 13, false);

    ddd_maybe_migrate($this->config);

    self::assertSame(14, (int) get_option(ddd_schema_version_key($this->config)));
    self::assertTrue($this->tableExists($this->table('ddd_effect_journal')));
    $this->journal()->store('k', new EffectResult([], 'ref'));
    self::assertSame('ref', $this->journal()->find('k')?->external_ref);
  }
}
