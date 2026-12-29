<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\V8;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use TangibleDDD\Application\BehaviourWorkflows\IWorkflowWaitStore;
use TangibleDDD\Application\BehaviourWorkflows\WaitingWorkflowCatalog;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowWaits;
use TangibleDDD\Application\Events\IntegrationEnvelope;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\IncorrectUsage;
use TangibleDDD\Runtime\HostDefaults;
use TangibleDDD\Runtime\Scheduling\IWakeupScheduler;
use TangibleDDD\Runtime\Scheduling\WakeKind;
use TangibleDDD\Runtime\Scheduling\WakeupIntent;
use TangibleDDD\Tests\Integration\V8\Fakes\V8Fact;
use TangibleDDD\Tests\Integration\V8\Fakes\WaitingConfig;
use TangibleDDD\Tests\Integration\V8\Fakes\WaitingWorkflow;
use TangibleDDD\WordPress\Adapter\WpdbTransactionBoundary;
use TangibleDDD\WordPress\Adapter\WpdbWakeupScheduler;
use TangibleDDD\WordPress\Adapter\WpdbWorkflowWaitStore;
use TangibleDDD\WordPress\Adapter\WpRelayTick;
use TangibleDDD\WordPress\Admin\Dashboard\Query\WorkflowQuery;
use TangibleDDD\WordPress\Admin\Dashboard\WpDatabase;

use function TangibleDDD\WordPress\ddd_maybe_migrate;
use function TangibleDDD\WordPress\ddd_schema_version_key;
use function TangibleDDD\WordPress\register_hooks;

use const TangibleDDD\WordPress\DDD_SCHEMA_VERSION;

require_once __DIR__ . '/Fakes/WaitingWorkflow.php';

/**
 * Parked workflow runs on real WordPress: register_hooks() wires them, an
 * event arrives on its own hook, Action Scheduler fires the wakes, and the
 * wakeup row records what became of each. The rules are ddd-core's
 * SagaWaitTest; storage is WorkflowWaitScenarios.
 */
final class WpWorkflowWaitTest extends V8TestCase {

  private const HOOK = 'ddd8it_ddd_workflow_wake';

  protected function setUp(): void {
    parent::setUp();
    WaitingWorkflow::reset();
    BaseBehaviourConfig::register_type('v12_waiting', WaitingConfig::class);
  }

  /** register_hooks(), as a plugin's boot runs it, over a kept ContainerBuilder with the tag. */
  private function boot(): void {
    $container = new ContainerBuilder();
    $container->register(WaitingWorkflow::class)->setAutowired(false)->addTag(WaitingWorkflowCatalog::TAG);
    register_hooks($this->config, static fn () => $container);
  }

  private function installed(): void {
    $this->installCurrent();
    $this->boot();
  }

  private function arrives(int $n, string $event_id): void {
    do_action(V8Fact::integration_action(), IntegrationEnvelope::wrap((new V8Fact($n))->integration_payload(), '44444444-4444-4444-8444-444444444449', 1, $event_id));
  }

  /** @return array<string, array{status: string, attempts: int, last_error: ?string}> by key, without the wait's id */
  private function wakes(): array {
    $wakes = [];
    foreach ($this->rows("SELECT idempotency_key, status, attempts, last_error FROM `{$this->table('ddd_wakeups')}` ORDER BY id") as $row) {
      $wakes[preg_replace('/^wait:[0-9a-f]{32}:/', '', $row['idempotency_key'])] = ['status' => $row['status'], 'attempts' => (int) $row['attempts'], 'last_error' => $row['last_error']];
    }
    return $wakes;
  }

  /** Fire every wake Action Scheduler holds that is due. A failed action is Action Scheduler's to record. */
  private function fire_due(): int {
    $due = array_filter($this->pendingActions(self::HOOK), static fn (object $a) => $a->due === null || $a->due <= time());
    foreach ($due as $action) {
      \ActionScheduler::runner()->process_action($action->id, 'ddd-v12-test');
    }
    return count($due);
  }

  private function waits(): int {
    return (int) $this->wpdb->get_var("SELECT COUNT(*) FROM `{$this->table('behaviour_workflow_waits')}`");
  }

  public function test_an_upgrade_from_schema_11_adds_the_tables_and_wires_the_waits_in_the_same_request(): void {
    $this->installCurrent();
    foreach (['behaviour_workflow_waits', 'behaviour_workflow_wait_routes'] as $table) {
      $this->wpdb->query("DROP TABLE `{$this->table($table)}`");
    }
    update_option(ddd_schema_version_key($this->config), 11, false);
    $this->boot();
    self::assertNull(HostDefaults::for(IWorkflowWaitStore::class, $this->config));
    self::assertFalse(has_action(self::HOOK));

    ddd_maybe_migrate($this->config);

    self::assertSame(DDD_SCHEMA_VERSION, (int) get_option(ddd_schema_version_key($this->config)));
    self::assertInstanceOf(WpdbWorkflowWaitStore::class, HostDefaults::for(IWorkflowWaitStore::class, $this->config));
    self::assertNotFalse(has_action(self::HOOK));
    WaitingWorkflow::begin();
    self::assertSame(1, $this->waits());
    $this->arrives(7, 'aaaaaaaa-0000-4000-8000-000000000001');
    self::assertArrayHasKey('event:aaaaaaaa-0000-4000-8000-000000000001', $this->wakes());
  }

  public function test_before_the_migration_a_saga_that_waits_is_refused_before_it_invites_anyone(): void {
    $this->installCurrent();
    update_option(ddd_schema_version_key($this->config), 11, false);

    try {
      WaitingWorkflow::begin();
      self::fail('expected IncorrectUsage');
    } catch (IncorrectUsage $e) {
      self::assertStringContainsString('migration', $e->getMessage());
    }
    self::assertSame([], WaitingWorkflow::$did);
  }

  public function test_an_event_on_its_hook_wakes_the_run_through_action_scheduler(): void {
    $this->installed();
    $id = WaitingWorkflow::begin();
    self::assertSame(['invite'], WaitingWorkflow::$did);
    self::assertSame(['due' => 'pending', 'look' => 'pending'], array_map(static fn (array $w) => $w['status'], $this->wakes()));
    self::assertSame(1, $this->fire_due(), 'the look; the limit is an hour away');
    self::assertSame('done', $this->wakes()['look']['status']);

    $this->arrives(8, 'aaaaaaaa-0000-4000-8000-000000000008');
    self::assertCount(2, $this->wakes(), 'an event it does not wait for');
    WaitingWorkflow::$answered = true;
    $this->arrives(7, 'aaaaaaaa-0000-4000-8000-000000000001');
    $this->arrives(7, 'aaaaaaaa-0000-4000-8000-000000000001');
    self::assertSame(1, $this->fire_due());

    self::assertSame(['invite', 'send'], WaitingWorkflow::$did);
    self::assertTrue(WaitingWorkflow::stored($id)->is_complete());
    self::assertSame(['due' => 'cancelled', 'look' => 'done', 'event:aaaaaaaa-0000-4000-8000-000000000001' => 'done'], array_map(static fn (array $w) => $w['status'], $this->wakes()));
    self::assertSame([[], 0], [$this->pendingActions(self::HOOK), $this->waits()], 'the cancelled limit has no action left either');
    self::assertSame(0, (int) $this->wpdb->get_var("SELECT COUNT(*) FROM `{$this->table('behaviour_workflow_wait_routes')}`"));
  }

  public function test_the_limit_fires_as_its_own_action(): void {
    $this->installed();
    WaitingWorkflow::begin();
    $this->fire_due();
    [$limit] = $this->pendingActions(self::HOOK);
    self::assertEqualsWithDelta(time() + 3600, $limit->due, 5);

    \ActionScheduler::runner()->process_action($limit->id, 'ddd-v12-test');

    self::assertSame(['invite', 'send'], WaitingWorkflow::$did);
  }

  public function test_a_wake_that_fails_while_waiting_is_projected_again_by_the_relay_tick(): void {
    $this->installed();
    $id = WaitingWorkflow::begin();
    WaitingWorkflow::$answered = true;
    WaitingWorkflow::$asking_breaks = new \RuntimeException('profile service away');

    $this->fire_due();

    $look = $this->wakes()['look'];
    self::assertSame(['pending', 1], [$look['status'], $look['attempts']]);
    self::assertStringContainsString('profile service away', (string) $look['last_error']);
    self::assertSame(1, $this->waits());
    $this->wpdb->query("UPDATE `{$this->table('ddd_wakeups')}` SET due_at = '2020-01-01 00:00:00' WHERE idempotency_key LIKE '%:look'");
    // This consumer has no process repository in its container: its wakes are projected all the same.
    self::assertSame(1, WpRelayTick::for($this->config, $this->container_with_a_relay())->run()->reprojected);

    $this->fire_due();
    self::assertTrue(WaitingWorkflow::stored($id)->is_complete());
  }

  public function test_a_run_that_stops_behind_its_wait_goes_to_the_operator_at_once_and_on_from_there_when_re_armed(): void {
    $this->installed();
    $id = WaitingWorkflow::begin();
    WaitingWorkflow::$answered = true;
    WaitingWorkflow::$breaks = [new \RuntimeException('timed out after sending')];

    $this->fire_due();

    $look = $this->wakes()['look'];
    self::assertSame('exhausted', $look['status'], 'no second try by itself');
    self::assertStringContainsString('timed out after sending', (string) $look['last_error']);
    self::assertSame(['invite', 'send'], WaitingWorkflow::$did);
    self::assertTrue(WaitingWorkflow::stored($id)->is_active());

    $scheduler = HostDefaults::for(IWakeupScheduler::class, $this->config);
    self::assertInstanceOf(WpdbWakeupScheduler::class, $scheduler);
    $key = (string) $this->wpdb->get_var("SELECT idempotency_key FROM `{$this->table('ddd_wakeups')}` WHERE idempotency_key LIKE '%:look'");
    self::assertTrue($scheduler->rearm($key));
    $this->fire_due();

    self::assertSame(['invite', 'send', 'send'], WaitingWorkflow::$did);
    self::assertTrue(WaitingWorkflow::stored($id)->is_complete());
    self::assertSame(0, $this->waits());
  }

  /** Run $work with the statements that match $broken failing, as MySQL would fail them. */
  private function while_failing(string $broken, \Closure $work, int $times = 1): void {
    $break = static function (string $sql) use ($broken, &$times): string {
      return str_contains($sql, $broken) && $times-- > 0 ? 'UPDATE no_such_table SET x = 1' : $sql;
    };
    add_filter('query', $break);
    $quiet = $this->wpdb->suppress_errors(true);
    try {
      $work();
    } finally {
      remove_filter('query', $break);
      $this->wpdb->suppress_errors($quiet);
    }
  }

  /** The interruption is stored, the wake is not taken off its schedule. The sweep of a later tick must not run the phase again. */
  public function test_an_interrupted_run_stays_put_when_its_wake_comes_back_by_itself(): void {
    $this->installed();
    WaitingWorkflow::begin();
    WaitingWorkflow::$answered = true;
    WaitingWorkflow::$breaks = [new \RuntimeException('timed out after sending')];
    $this->while_failing("status = 'exhausted', attempts = attempts + 1", fn () => $this->fire_due());
    self::assertSame('firing', $this->wakes()['look']['status']);
    $scheduler = HostDefaults::for(IWakeupScheduler::class, $this->config);
    self::assertInstanceOf(WpdbWakeupScheduler::class, $scheduler);

    $scheduler->reproject(new \DateTimeImmutable('+901 seconds'));
    $scheduler->reproject(new \DateTimeImmutable('+1000 seconds'));
    $look = array_values(array_filter($this->pendingActions(self::HOOK), static fn (object $a) => str_ends_with((string) $a->args['key'], ':look')));
    \ActionScheduler::runner()->process_action($look[0]->id, 'ddd-v12-test');

    self::assertSame(['invite', 'send'], WaitingWorkflow::$did);
    self::assertSame('exhausted', $this->wakes()['look']['status'], 'and this time it is on the operator list');
  }

  /** Noticing an event is a delivery like a process resume: one failed query does not lose it. */
  public function test_an_event_that_could_not_be_noticed_is_delivered_again(): void {
    $this->installed();
    $id = WaitingWorkflow::begin();
    $this->fire_due();
    WaitingWorkflow::$answered = true;

    $this->while_failing("INSERT INTO `{$this->table('ddd_wakeups')}`", fn () => $this->arrives(7, 'aaaaaaaa-0000-4000-8000-000000000001'));

    [$redelivery] = $this->pendingActions('ddd8it_ddd_redeliver');
    \ActionScheduler::runner()->process_action($redelivery->id, 'ddd-v12-test');
    $this->fire_due();
    self::assertTrue(WaitingWorkflow::stored($id)->is_complete());
  }

  /** At-least-once delivery: the event was already the reason to ask once, and asking again must not leave a broken wake behind. */
  public function test_an_event_delivered_again_after_its_wake_is_done_adds_nothing(): void {
    $this->installed();
    WaitingWorkflow::begin();
    $this->fire_due();
    $waits = WorkflowWaits::of_host($this->config);
    $waits?->notice(new V8Fact(7), 'aaaaaaaa-0000-4000-8000-000000000001');
    $this->fire_due();
    $before = $this->wakes();

    $waits?->notice(new V8Fact(7), 'aaaaaaaa-0000-4000-8000-000000000001');

    self::assertSame($before, $this->wakes());
    self::assertSame(0, $this->fire_due());
  }

  /** A deploy removed a class that one parked run also waits for. */
  public function test_a_wait_that_cannot_be_read_keeps_no_other_run_waiting(): void {
    $this->installed();
    $broken = WaitingWorkflow::begin();
    $other = WaitingWorkflow::begin();
    $this->fire_due();
    $this->wpdb->query("UPDATE `{$this->table('behaviour_workflow_waits')}` SET awaited = REPLACE(awaited, 'V8Fact', 'Removed') WHERE workflow_id = $broken");
    WaitingWorkflow::$answered = true;

    $this->arrives(7, 'aaaaaaaa-0000-4000-8000-000000000001');
    $this->fire_due();

    self::assertTrue(WaitingWorkflow::stored($other)->is_complete());
    self::assertTrue(WaitingWorkflow::stored($broken)->is_active());
  }

  /**
   * MySQL locks the gap around a key that a locking read does not find. Two
   * runs that park at once would then deadlock, each inserting its wakes into
   * the gap the other one holds.
   */
  public function test_runs_that_park_at_the_same_time_do_not_block_each_other(): void {
    $this->installed();
    $scheduler = HostDefaults::for(IWakeupScheduler::class, $this->config);
    self::assertNotNull($scheduler);
    $wake = static fn (string $id): WakeupIntent => new WakeupIntent(WakeKind::Continue, 'ddd8it', null, null, null, new \DateTimeImmutable('+1 hour'), "wait:$id:due");
    $other = $this->another_session();

    (new WpdbTransactionBoundary())->run(function () use ($scheduler, $wake, $other): void {
      $scheduler->schedule($wake(str_repeat('a', 32)));
      $this->committed_by($other, static fn () => $scheduler->schedule($wake(str_repeat('b', 32))));
    });

    self::assertCount(2, $this->rows("SELECT id FROM `{$this->table('ddd_wakeups')}`"));
    $other->close();
  }

  /** The other session stored it after this transaction took its snapshot, so this one sees it only when it inserts. */
  public function test_a_wake_that_another_session_stored_meanwhile_is_a_duplicate_not_an_error(): void {
    $this->installed();
    $scheduler = HostDefaults::for(IWakeupScheduler::class, $this->config);
    self::assertNotNull($scheduler);
    $wake = new WakeupIntent(WakeKind::Continue, 'ddd8it', null, null, null, new \DateTimeImmutable('+1 hour'), 'wait:' . str_repeat('a', 32) . ':due');
    $other = $this->another_session();

    (new WpdbTransactionBoundary())->run(function () use ($scheduler, $wake, $other): void {
      $this->wpdb->get_var("SELECT COUNT(*) FROM `{$this->table('ddd_wakeups')}`"); // the snapshot
      $this->committed_by($other, static fn () => $scheduler->schedule($wake));
      $scheduler->schedule($wake);
    });

    self::assertCount(1, $this->rows("SELECT id FROM `{$this->table('ddd_wakeups')}`"));
    $other->close();
  }

  /** Its tag is missing from the container, so no event would ever wake its runs. */
  public function test_a_handler_that_is_not_tagged_is_refused_before_it_invites_anyone(): void {
    $this->installCurrent();
    register_hooks($this->config, static fn () => new ContainerBuilder());

    try {
      WaitingWorkflow::begin();
      self::fail('expected IncorrectUsage');
    } catch (IncorrectUsage $e) {
      self::assertStringContainsString(WaitingWorkflowCatalog::TAG, $e->getMessage());
    }
    self::assertSame([], WaitingWorkflow::$did);
  }

  /** Its process wakes were never projected again by a tick, and an upgrade must not start with the oldest of them. */
  public function test_a_consumer_with_its_own_process_repository_gets_only_its_workflow_wakes_projected(): void {
    $this->installed();
    $old = gmdate('Y-m-d H:i:s', time() - 90 * 86400);
    foreach (['continue:9:1' => 9, 'wait:' . str_repeat('a', 32) . ':due' => null] as $key => $process) {
      $this->wpdb->insert($this->table('ddd_wakeups'), [
        'idempotency_key' => $key, 'kind' => 'continue', 'process_id' => $process, 'due_at' => $old, 'status' => 'pending', 'attempts' => 1,
        'hook' => $process === null ? self::HOOK : 'ddd8it_process_continue', 'args' => (string) wp_json_encode(['key' => $key]), 'created_at' => $old, 'updated_at' => $old,
      ]);
    }

    self::assertSame(1, WpRelayTick::for($this->config, $this->container_with_a_relay())->run()->reprojected);

    self::assertSame([], $this->pendingActions('ddd8it_process_continue'));
    self::assertCount(1, $this->pendingActions(self::HOOK));
  }

  public function test_the_workflow_page_names_the_event_a_run_waits_for_until_it_goes_on(): void {
    $this->installed();
    WaitingWorkflow::begin();
    $page = new WorkflowQuery($this->config, new WpDatabase($this->wpdb));

    $wait = $page->list([])['rows'][0]['wait'];

    self::assertSame(['open', [V8Fact::class]], [$wait['state'], $wait['events']]);
    self::assertEqualsWithDelta(3600, strtotime("{$wait['due_at']} UTC") - strtotime("{$wait['opened_at']} UTC"), 1);
    WaitingWorkflow::$answered = true;
    $this->fire_due();
    self::assertNull($page->list([])['rows'][0]['wait']);
  }

  public function test_the_workflow_page_shows_which_command_did_what_to_a_run_that_waited(): void {
    $this->installed();
    $id = WaitingWorkflow::begin();
    $this->fire_due();
    WaitingWorkflow::$answered = true;
    $this->arrives(7, 'aaaaaaaa-0000-4000-8000-000000000001');
    $this->fire_due();

    $passes = (new WorkflowQuery($this->config, new WpDatabase($this->wpdb)))->list([])['rows'][0]['loom']['brackets'];

    self::assertCount(3, $passes, 'it started, looked once, and went on with the event');
    self::assertSame(
      array_column($this->rows("SELECT command_id FROM `{$this->table('command_audit')}` ORDER BY id"), 'command_id'),
      array_column($passes, 'command_id'),
    );
    self::assertSame([[0, 1], [1, 1], [1, 2]], array_map(static fn (array $p) => [$p['from']['cell'], $p['to']['cell']], $passes), 'the phases each one worked on');
    self::assertSame([true, true, false], array_column($passes, 'waiting'));
    $stored = json_decode((string) $this->wpdb->get_var("SELECT behaviour_results FROM `{$this->table('behaviour_workflows')}` WHERE id = $id"), true);
    self::assertSame([3, []], [$stored[0]['phase'], $stored[0]['history']]);
  }

  /** Audit only: a consumer that has not migrated yet runs as before, with its passes unrecorded. */
  public function test_a_run_does_not_need_the_table_its_passes_go_to(): void {
    $this->installed();
    $this->wpdb->query("DROP TABLE `{$this->table('behaviour_workflow_passes')}`");
    update_option(ddd_schema_version_key($this->config), 12, false);
    $id = WaitingWorkflow::begin();
    self::assertSame('', $this->wpdb->last_error);

    ddd_maybe_migrate($this->config);
    WaitingWorkflow::$answered = true;
    $this->fire_due();

    self::assertTrue(WaitingWorkflow::stored($id)->is_complete());
    self::assertCount(1, $this->rows("SELECT id FROM `{$this->table('behaviour_workflow_passes')}`"), 'from here on');
  }

  /** wpdb reports a failed write only by its return value, which the workflow repositories ignore. */
  public function test_a_run_that_mysql_did_not_store_takes_its_wait_back_with_it(): void {
    $this->installed();
    $workflows = $this->table('behaviour_workflows');
    $break = static fn (string $sql): string => str_starts_with($sql, "UPDATE `$workflows`") ? 'UPDATE no_such_table SET x = 1' : $sql;
    add_filter('query', $break);
    $quiet = $this->wpdb->suppress_errors(true);
    try {
      WaitingWorkflow::begin();
      self::fail('expected the lost write to be noticed');
    } catch (\RuntimeException $e) {
      self::assertStringContainsString('not stored as saved', $e->getMessage());
    } finally {
      remove_filter('query', $break);
      $this->wpdb->suppress_errors($quiet);
    }
    self::assertSame([0, []], [$this->waits(), $this->wakes()]);
  }

  /** Two MySQL sessions end the same wait; the second is held by the first one's row lock. */
  public function test_of_two_connections_one_ends_the_wait(): void {
    $this->installed();
    WaitingWorkflow::begin();
    $store = new WpdbWorkflowWaitStore($this->config);
    $wait = $store->open_wait_of(1);
    self::assertNotNull($wait);
    $other = $this->another_session();
    $as_other = fn (callable $work): mixed => $this->as_session($other, $work);
    $first = (new WpdbTransactionBoundary())->run(function () use ($store, $wait, $as_other): bool {
      $won = $store->settle($wait->id, 'mine');
      try {
        $as_other(static fn () => $store->settle($wait->id, 'theirs'));
        self::fail('the other session should wait for the row');
      } catch (\RuntimeException $e) {
        self::assertStringContainsString('Lock wait timeout', $e->getMessage(), 'a lock that is not granted is an error, not a lost race');
      }
      return $won;
    });

    self::assertTrue($first);
    self::assertFalse($as_other(static fn () => $store->settle($wait->id, 'theirs')));
    self::assertSame('mine', $store->find($wait->id)?->settled_by);
    $other->close();
  }

  public function test_the_waits_of_a_consumer_are_reachable_for_its_own_code(): void {
    $this->installed();
    WaitingWorkflow::begin();
    $waits = WorkflowWaits::of_host($this->config);

    self::assertTrue($waits?->is_awaited(V8Fact::class, null));
    self::assertFalse($waits?->is_awaited('Some\Other\Fact', null));
  }

  /** A MySQL session of its own, which waits a second for a lock and then fails. */
  private function another_session(): \wpdb {
    $other = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $other->set_prefix($this->wpdb->prefix);
    foreach (preg_grep('/^actionscheduler_/', $this->wpdb->tables) ?: [] as $table) {
      $other->tables[] = $table; // Action Scheduler registers them on the global $wpdb only
      $other->$table = $this->wpdb->$table;
    }
    $other->suppress_errors(true);
    $other->query('SET SESSION innodb_lock_wait_timeout = 1');
    return $other;
  }

  private function as_session(\wpdb $other, callable $work): mixed {
    [$mine, $GLOBALS['wpdb']] = [$GLOBALS['wpdb'], $other];
    try {
      return $work();
    } finally {
      $GLOBALS['wpdb'] = $mine;
    }
  }

  /** In a transaction of the other session. Boundaries count per request, so it is opened by hand. */
  private function committed_by(\wpdb $other, callable $work): void {
    $this->as_session($other, static function () use ($other, $work): void {
      $other->query('START TRANSACTION');
      try {
        $work();
        $other->query('COMMIT');
      } finally {
        $other->query('ROLLBACK'); // nothing after a commit; after a failure, the locks the clean-up would wait for
      }
    });
  }

  private function container_with_a_relay(): object {
    $config = $this->config;
    return new class($config) {
      public function __construct(private \TangibleDDD\Infra\IDDDConfig $config) {}
      public function has(string $id): bool { return $id === \TangibleDDD\Infra\IOutboxRepository::class; }
      public function get(string $id): object {
        return new \TangibleDDD\Infra\Persistence\OutboxRepository($this->config, \TangibleDDD\Application\Outbox\OutboxConfig::from_options($this->config));
      }
    };
  }
}
