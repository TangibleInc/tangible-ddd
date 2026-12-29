<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\V8;

use TangibleDDD\Application\Outbox\OutboxConfig;
use TangibleDDD\Infra\Persistence\OutboxRepository;
use TangibleDDD\Runtime\FrozenClock;
use TangibleDDD\Runtime\NestedTransactionRejected;
use TangibleDDD\Tests\Integration\V8\Fakes\V8Fact;
use TangibleDDD\Tests\Integration\V8\Fakes\V8SuppliedConnectionConfig;
use TangibleDDD\WordPress\Adapter\WpdbHostConnection;
use TangibleDDD\WordPress\Adapter\WpdbOutboxStore;

/**
 * A consumer whose repositories use their own connection (the LMS and Quiz
 * on Doctrine) supplies it through IProvidesHostConnection, and the
 * framework outbox writes on it: an integration event commits and rolls
 * back with the command's transaction, is invisible to the relay ($wpdb, a
 * separate session) until that commit, and is claimed on the same
 * connection. The consumer's connection here is a second database session
 * on the WordPress database, as Doctrine's would be: a separate wpdb (the
 * official WordPress image has mysqli, not pdo_mysql).
 */
final class WpSuppliedConnectionOutboxV8Test extends V8TestCase {

  private ?\wpdb $session = null;

  private WpdbHostConnection $consumer;

  private V8SuppliedConnectionConfig $supplied;

  protected function setUp(): void {
    parent::setUp();
    $this->installV10();
    $this->session = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $this->session->suppress_errors(true);
    $this->consumer = new WpdbHostConnection($this->session);
    $this->supplied = new V8SuppliedConnectionConfig($this->config, $this->consumer);
  }

  protected function tearDown(): void {
    // Close the consumer's session first: an open transaction or metadata
    // lock would block the base class dropping the tables.
    if ($this->consumer->in_transaction()) {
      $this->consumer->rollback();
    }
    $this->session?->close();
    $this->session = null;
    parent::tearDown();
  }

  private function repository(): OutboxRepository {
    return new OutboxRepository($this->supplied, new OutboxConfig());
  }

  public function test_the_consumer_session_is_not_the_relays(): void {
    $this->consumer->begin();

    self::assertFalse((new WpdbHostConnection())->in_transaction(), 'the global $wpdb session has no open transaction');
    self::assertFalse($this->consumer->is_global());
  }

  /** Rows of the outbox as $wpdb (the relay's session) sees them. */
  private function seenByWpdb(): int {
    return (int) $this->wpdb->get_var("SELECT COUNT(*) FROM `{$this->table('integration_outbox')}`");
  }

  public function test_an_event_written_in_a_rolled_back_transaction_is_gone(): void {
    $this->consumer->begin();
    $this->repository()->write(new V8Fact(), '22222222-2222-4222-8222-222222222222');
    $this->consumer->rollback();

    self::assertSame(0, $this->seenByWpdb());
  }

  public function test_an_event_is_invisible_to_the_relay_until_the_command_commits(): void {
    $this->consumer->begin();
    $eventId = $this->repository()->write(new V8Fact(), '22222222-2222-4222-8222-222222222222');

    self::assertSame(0, $this->seenByWpdb(), 'not visible to the relay before the commit');

    $this->consumer->commit();

    self::assertSame(1, $this->seenByWpdb());
    self::assertSame($eventId, (string) $this->wpdb->get_var("SELECT event_id FROM `{$this->table('integration_outbox')}`"));
  }

  public function test_a_committed_event_is_claimed_on_the_supplied_connection(): void {
    $clock = new FrozenClock(new \DateTimeImmutable('@' . (time() + 60)));
    $this->consumer->begin();
    $eventId = $this->repository()->write(new V8Fact(), '22222222-2222-4222-8222-222222222222');
    $this->consumer->commit();

    $store = new WpdbOutboxStore($this->repository(), $this->supplied, $clock);
    $claims = $store->claim(10, $clock->now(), 120);

    self::assertCount(1, $claims);
    self::assertSame($eventId, $claims[0]->event_id);
    self::assertFalse($store->shares_wpdb());
    self::assertTrue($store->accept($claims[0], 'ref-1'));
    self::assertSame('completed', (string) $this->wpdb->get_var("SELECT status FROM `{$this->table('integration_outbox')}`"));
  }

  public function test_claim_is_refused_inside_a_transaction_on_the_supplied_connection(): void {
    $store = new WpdbOutboxStore($this->repository(), $this->supplied);
    $this->consumer->begin();

    $this->expectException(NestedTransactionRejected::class);
    $store->claim(10, new \DateTimeImmutable(), 120);
  }
}
