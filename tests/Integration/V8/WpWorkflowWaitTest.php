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
    $other = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $other->set_prefix($this->wpdb->prefix);
    $other->suppress_errors(true);
    $other->query('SET SESSION innodb_lock_wait_timeout = 1');

    $as_other = function (callable $work) use ($other): mixed {
      [$mine, $GLOBALS['wpdb']] = [$GLOBALS['wpdb'], $other];
      try {
        return $work();
      } finally {
        $GLOBALS['wpdb'] = $mine;
      }
    };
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
