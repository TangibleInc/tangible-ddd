<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\V8;

use TangibleDDD\Application\Events\IntegrationEnvelope;
use TangibleDDD\Tests\Integration\V8\Fakes\V8Fact;
use TangibleDDD\WordPress\Adapter\WpDeliveryLedger;
use TangibleDDD\WordPress\Adapter\WpLedgeredDelivery;
use TangibleDDD\WordPress\CLI\DDD_Command;

use function TangibleDDD\WordPress\integration_action;
use function TangibleDDD\WordPress\register_delivery_hooks;
use function TangibleDDD\WordPress\register_self_consumer;

require_once __DIR__ . '/Fakes/wp-cli.php';

/**
 * `wp ddd ops`: every repair the list names is a flag, and the flag takes the
 * key the list shows.
 */
final class WpOpsCommandTest extends V8TestCase {

  private const EVENT_ID = 'f0000000-0000-4000-8000-0000000000cc';

  protected function setUp(): void {
    parent::setUp();
    $this->installCurrent();
    WpLedgeredDelivery::reset_for_tests();
    \WP_CLI::$lines = \WP_CLI::$rows = [];
    require_once dirname(__DIR__, 3) . '/packages/ddd-wp/wordpress/cli/class-ddd-command.php';
    // The framework's own command bus, as a site has it from plugins_loaded on.
    require_once dirname(__DIR__, 3) . '/packages/ddd-wp/wordpress/self/index.php';
    register_self_consumer();
  }

  protected function tearDown(): void {
    WpLedgeredDelivery::reset_for_tests();
    parent::tearDown();
  }

  /** @return list<array<string, mixed>> the rows it lists */
  private function ops(array $flags = []): array {
    \WP_CLI::$rows = [];
    (new DDD_Command())->ops([], $flags + ['consumer' => $this->config->prefix()]);
    return \WP_CLI::$rows;
  }

  private function refused(array $flags): string {
    try {
      $this->ops($flags);
    } catch (\RuntimeException $e) {
      return $e->getMessage();
    }
    self::fail('expected the command to refuse');
  }

  private function outbox(string $status, int $attempts): void {
    $now = gmdate('Y-m-d H:i:s');
    self::assertSame(1, $this->wpdb->insert($this->table('integration_outbox'), [
      'event_id' => self::EVENT_ID, 'event_type' => 'v8.fact', 'integration_action' => V8Fact::integration_action(),
      'correlation_id' => '44444444-4444-4444-8444-4444444444cc', 'payload' => '{"n":1}', 'status' => $status,
      'attempts' => $attempts, 'max_attempts' => 5, 'last_error' => 'refused', 'scheduled_at' => $now,
      'next_attempt_at' => gmdate('Y-m-d H:i:s', time() + 3600), 'created_at' => $now,
    ]), $this->wpdb->last_error);
  }

  private function dead_letter(): void {
    $this->outbox('dlq', 5);
    self::assertSame(1, $this->wpdb->insert($this->table('integration_dlq'), [
      'event_id' => self::EVENT_ID, 'event_type' => 'v8.fact', 'integration_action' => V8Fact::integration_action(),
      'correlation_id' => '44444444-4444-4444-8444-4444444444cc', 'payload' => '{"n":1}', 'attempts' => 5,
      'final_error' => 'refused', 'moved_at' => gmdate('Y-m-d H:i:s'),
    ]), $this->wpdb->last_error);
  }

  private function listen(bool &$down, int &$runs): void {
    register_delivery_hooks($this->config);
    integration_action(V8Fact::class, static function () use (&$down, &$runs): void {
      $runs++;
      if ($down) {
        throw new \RuntimeException('the mail server is down');
      }
    });
  }

  private function deliver(): void {
    do_action(V8Fact::integration_action(), IntegrationEnvelope::wrap((new V8Fact(1))->integration_payload(), '44444444-4444-4444-8444-4444444444cc', 1, self::EVENT_ID));
  }

  // ── the outbox ───────────────────────────────────────────────────────────

  public function test_a_retrying_fact_is_retried_now(): void {
    $this->outbox('pending', 3);
    [$row] = $this->ops();
    self::assertSame('retry', $row['repair_actions']);

    $this->ops(['retry' => $row['key']]);

    [$fact] = $this->rows("SELECT status, attempts, next_attempt_at FROM `{$this->table('integration_outbox')}`");
    self::assertSame(['pending', '0'], [$fact['status'], $fact['attempts']]);
    self::assertLessThanOrEqual(gmdate('Y-m-d H:i:s'), $fact['next_attempt_at']);
    self::assertSame([], $this->ops());
  }

  public function test_a_dead_letter_is_replayed_under_the_key_the_list_shows(): void {
    $this->dead_letter();
    [$row] = $this->ops();
    self::assertSame('replay,discard', $row['repair_actions']);

    $this->ops(['replay' => $row['key']]);

    self::assertSame([['event_id' => self::EVENT_ID, 'status' => 'pending']], $this->rows("SELECT event_id, status FROM `{$this->table('integration_outbox')}`"));
    self::assertSame([], $this->ops());
  }

  public function test_a_dead_letter_is_discarded_by_its_number(): void {
    $this->dead_letter();
    $id = (string) $this->wpdb->get_var("SELECT id FROM `{$this->table('integration_dlq')}`");

    $this->ops(['discard' => $id]);

    self::assertSame([], $this->ops());
    self::assertSame([['status' => 'dlq']], $this->rows("SELECT status FROM `{$this->table('integration_outbox')}`"), 'nothing is delivered');
  }

  public function test_a_repair_of_something_that_is_not_there_is_refused(): void {
    self::assertStringContainsString('--retry=nope refused', $this->refused(['retry' => 'nope']));
    self::assertStringContainsString('--replay=7 refused', $this->refused(['replay' => '7']));
    self::assertStringContainsString('--discard=7 refused', $this->refused(['discard' => '7']));
    self::assertStringContainsString('dead letter number', $this->refused(['replay' => 'latest']));
    self::assertStringContainsString('No delivery out of attempts', $this->refused(['redeliver' => 'listener:X @ ' . self::EVENT_ID]));
    self::assertStringContainsString('needs --consumer', $this->refused(['redeliver' => 'x', 'consumer' => null]));
  }

  // ── a listener out of attempts ───────────────────────────────────────────

  public function test_a_listener_out_of_attempts_runs_again_with_all_its_attempts(): void {
    $down = true;
    $runs = 0;
    $this->listen($down, $runs);
    $this->deliver();
    [$row] = $this->ops();
    self::assertSame(['delivery', 1, 'redeliver'], [$row['layer'], $row['attempts'], $row['repair_actions']]);

    $down = false;
    $this->ops(['redeliver' => $row['key']]);
    self::assertStringContainsString('may run a second time', implode("\n", \WP_CLI::$lines));

    $pending = $this->pendingActions('ddd8it_ddd_redeliver');
    self::assertCount(1, $pending);
    self::assertLessThanOrEqual(time(), $pending[0]->due);
    \ActionScheduler::runner()->process_action($pending[0]->id, 'ddd-v8-test');

    self::assertSame(2, $runs);
    self::assertSame([], $this->ops());
    self::assertStringContainsString('No delivery out of attempts', $this->refused(['redeliver' => $row['key']]), 'a delivered one is not run again');
  }

  public function test_a_listener_that_fails_again_is_out_of_attempts_again(): void {
    $down = true;
    $runs = 0;
    $this->listen($down, $runs);
    $this->deliver();
    [$row] = $this->ops();

    $this->ops(['redeliver' => $row['key']]);
    \ActionScheduler::runner()->process_action($this->pendingActions('ddd8it_ddd_redeliver')[0]->id, 'ddd-v8-test');

    self::assertSame(2, $runs);
    self::assertTrue((new WpDeliveryLedger($this->config->prefix()))->exhausted(substr($row['key'], 0, -strlen(' @ ' . self::EVENT_ID)), self::EVENT_ID));
    self::assertSame([], $this->pendingActions('ddd8it_ddd_redeliver'));
  }

  // ── workflows ────────────────────────────────────────────────────────────

  public function test_failed_workflows_and_items_are_listed(): void {
    $now = gmdate('Y-m-d H:i:s');
    foreach ([1 => 1, 2 => 0] as $id => $failed) {
      $this->wpdb->insert($this->table('behaviour_workflows'), [
        'id' => $id, 'ref_id' => 70 + $id, 'ref_type' => 'order', 'behaviour_configs' => '[]', 'behaviour_results' => '[]',
        'current_idx' => 2, 'current_phase' => 1, 'is_failed' => $failed, 'created_at' => $now, 'updated_at' => $now,
      ]);
      $this->wpdb->insert($this->table('behaviour_workflow_items'), [
        'workflow_id' => $id, 'behaviour_idx' => 2, 'phase' => 1, 'item_key' => "user:$id", 'status' => $failed ? 'failed' : 'done',
        'attempts' => 3, 'last_error' => $failed ? 'no such user' : null, 'created_at' => $now, 'updated_at' => $now,
      ]);
    }

    $rows = $this->ops(['layer' => 'workflow']);

    self::assertSame(
      [['item:1:2:1:user:1', 3, 0, 'no such user', ''], ['workflow:1', 0, 0, 'workflow failed at step 2 phase 1 (order #71)', '']],
      array_map(static fn (array $r) => [$r['key'], $r['attempts'], $r['budget'], $r['last_error'], $r['repair_actions']], $rows),
    );
  }
}
