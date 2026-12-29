<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Unit\WordPress\Adapter;

use PHPUnit\Framework\TestCase;
use TangibleDDD\Application\Outbox\OutboxConfig;
use TangibleDDD\Domain\Events\IntegrationEvent;
use TangibleDDD\Infra\Persistence\OutboxRepository;
use TangibleDDD\Runtime\NestedTransactionRejected;
use TangibleDDD\Runtime\Outbox\OutboxRecord;
use TangibleDDD\Runtime\Outbox\OutboxWriteFailed;
use TangibleDDD\Tests\Fakes\FakeDDDConfig;
use TangibleDDD\Tests\Fakes\FakeHostConnectionConfig;
use TangibleDDD\Tests\Fakes\RecordingHostConnection;
use TangibleDDD\Tests\Fakes\SqlRecordingWpdb;
use TangibleDDD\WordPress\Adapter\ActionSchedulerTransport;
use TangibleDDD\WordPress\Adapter\UncheckedWpdbTransactionBoundary;
use TangibleDDD\WordPress\Adapter\WpdbOutboxStore;
use TangibleDDD\WordPress\Adapter\WpdbTransactionDepth;

/**
 * A consumer whose config supplies its connection (IProvidesHostConnection)
 * gets the framework outbox on that connection: nothing reaches $wpdb, the
 * claim's transaction and its refusal follow that connection, and the relay
 * no longer assumes Action Scheduler shares it.
 */
final class SuppliedHostConnectionOutboxTest extends TestCase {

  private SqlRecordingWpdb $wpdb;
  private RecordingHostConnection $supplied;
  private FakeHostConnectionConfig $config;

  protected function setUp(): void {
    WpdbTransactionDepth::reset_for_tests();
    $GLOBALS['wpdb'] = $this->wpdb = new SqlRecordingWpdb();
    $this->supplied = new RecordingHostConnection();
    $this->config = new FakeHostConnectionConfig($this->supplied);
  }

  private function store(): WpdbOutboxStore {
    return new WpdbOutboxStore(new OutboxRepository($this->config, new OutboxConfig()), $this->config);
  }

  private static function fact(): IntegrationEvent {
    return new class('u-1') extends IntegrationEvent {
      public function __construct(public readonly string $user_id) {}
      protected static function prefix(): string { return 'test'; }
      public static function name(): string { return 'user_earned'; }
    };
  }

  public function test_the_repository_writes_on_the_supplied_connection(): void {
    $repository = new OutboxRepository($this->config, new OutboxConfig());

    $repository->write(self::fact(), 'corr-1', 'act-1');

    self::assertSame($this->supplied, $repository->connection());
    self::assertCount(1, $this->supplied->sql_starting_with('INSERT INTO `wp_test_integration_outbox`'));
    self::assertSame([], $this->wpdb->queries, 'nothing reaches $wpdb');
  }

  public function test_the_store_appends_on_the_repositorys_connection(): void {
    $this->store()->append(new OutboxRecord(
      'evt-1', 'user_earned', 'test_integration_user_earned', 'corr', 1, null, ['user_id' => 'u-1'],
      new \DateTimeImmutable('2026-12-08 10:00:00', new \DateTimeZone('UTC')), is_unique: true,
    ));

    self::assertCount(1, $this->supplied->sql_starting_with("UPDATE `wp_test_integration_outbox` SET status = 'cancelled'"));
    self::assertCount(1, $this->supplied->sql_starting_with('INSERT INTO `wp_test_integration_outbox`'));
    self::assertSame([], $this->wpdb->queries);
  }

  public function test_claim_runs_its_own_transaction_on_the_supplied_connection(): void {
    $this->store()->claim(10, new \DateTimeImmutable('2026-12-08 10:00:00'), 300);

    self::assertSame(['begin', 'commit'], $this->supplied->transactions);
    self::assertCount(1, $this->supplied->sql_starting_with('SELECT * FROM `wp_test_integration_outbox`'));
  }

  public function test_claim_is_refused_inside_a_transaction_on_the_supplied_connection(): void {
    $this->supplied->begin();

    $this->expectException(NestedTransactionRejected::class);
    $this->store()->claim(10, new \DateTimeImmutable(), 300);
  }

  public function test_a_wpdb_transaction_does_not_block_a_claim_on_another_connection(): void {
    $store = $this->store();

    (new UncheckedWpdbTransactionBoundary($this->wpdb))->run(static fn () => $store->claim(10, new \DateTimeImmutable(), 300));

    self::assertSame(['begin', 'commit'], $this->supplied->transactions);
  }

  public function test_a_failed_write_on_the_supplied_connection_throws(): void {
    $this->supplied->fail_with = new \RuntimeException('deadlock');

    $this->expectException(OutboxWriteFailed::class);
    (new OutboxRepository($this->config, new OutboxConfig()))->write(self::fact(), 'corr-1');
  }

  public function test_the_relay_shares_a_transaction_with_action_scheduler_only_on_wpdb(): void {
    $transport = new ActionSchedulerTransport('test-outbox');
    $config = new FakeDDDConfig();
    $default = new WpdbOutboxStore(new OutboxRepository($config, new OutboxConfig()), $config);

    self::assertTrue($transport->shares_connection($default));
    self::assertFalse($transport->shares_connection($this->store()));
  }

  public function test_a_failed_write_on_wpdb_throws_instead_of_losing_the_event(): void {
    $GLOBALS['wpdb'] = new SqlRecordingWpdb('/^\s*INSERT/');
    $config = new FakeDDDConfig();

    $this->expectException(OutboxWriteFailed::class);
    (new OutboxRepository($config, new OutboxConfig()))->write(self::fact(), 'corr-1');
  }
}
