<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Unit\Documentation;

use PDO;
use TangibleDDD\Application\CQRS\CommandBusAware;
use PHPUnit\Framework\TestCase;
use TangibleDDD\Application\Commands\{ICommand, ITransactionalCommand};
use TangibleDDD\Application\Events\{DomainEventsPublishMiddleware, EventRouter, EventsUnitOfWork, IDomainEventDispatcher, IIntegrationEventBus};
use TangibleDDD\Application\Persistence\TransactionalCommandMiddleware;
use TangibleDDD\Defaults\Pdo\{PdoConnection, PdoTransactionBoundary};
use TangibleDDD\Domain\Events\{DomainEvent, IAnnouncesIntegration, IIntegrationEvent, IntegrationBehaviour};
use TangibleDDD\Domain\Shared\{AggregateRoot, IRecordsDomainEvents};
use TangibleDDD\Infra\Persistence\Shared\AggregateRootRepository;

final class MembershipChanged extends DomainEvent implements IIntegrationEvent, IAnnouncesIntegration {
  use IntegrationBehaviour;

  public function __construct(public readonly int $team) {}
  protected static function prefix(): string { return 'example'; }
  public function payload(): array { return $this->integration_payload(); }
}

final class Team extends AggregateRoot {
  public function __construct(public readonly int $id, public bool $member = false) {}

  public function join(): void {
    if( $this->member ) {
      throw new \DomainException('Already a member');
    }
    $this->member = true;
    $this->event(new MembershipChanged($this->id));
  }
}

final class JoinTeamCommand implements ICommand, ITransactionalCommand {
  use CommandBusAware;

  public function __construct(public readonly int $team) {}
}

/**
 * One member and one key per team for clarity. SQLite tables stand in for
 * the host outbox and placement store. The middleware and harvesting are real.
 */
final class MembershipDeliveryTest extends TestCase {

  private PDO $db;

  protected function setUp(): void {
    if( !extension_loaded('pdo_sqlite') ) {
      $this->markTestSkipped('Requires pdo_sqlite');
    }
    $this->db = new PDO('sqlite::memory:');
    $this->db->exec('CREATE TABLE members(team INTEGER PRIMARY KEY)');
    $this->db->exec('CREATE TABLE outbox(payload TEXT)');
    $this->db->exec('CREATE TABLE placements(team INTEGER PRIMARY KEY)');
  }

  private function join(bool $fail_after_enqueue = false): void {
    $events = new EventsUnitOfWork();
    $teams = new class($events, $this->db) extends AggregateRootRepository {
      public function __construct(EventsUnitOfWork $events, private PDO $db) {
        parent::__construct($events);
      }
      protected function aggregate_class(): string { return Team::class; }
      public function load(int $id): Team {
        $read = $this->db->prepare('SELECT team FROM members WHERE team = ?');
        $read->execute([$id]);
        return new Team($id, $read->fetchColumn() !== false);
      }
      protected function persist(IRecordsDomainEvents $aggregate): void {
        assert($aggregate instanceof Team);
        $this->db->prepare('INSERT INTO members VALUES (?)')->execute([$aggregate->id]);
      }
    };
    $outbox = new class($this->db, $fail_after_enqueue) implements IIntegrationEventBus {
      public function __construct(private PDO $db, private bool $fail) {}
      public function publish(IIntegrationEvent $event): void {
        $this->db->prepare('INSERT INTO outbox VALUES (?)')->execute([
          json_encode($event->integration_payload(), JSON_THROW_ON_ERROR),
        ]);
        if( $this->fail ) {
          throw new \RuntimeException('Failed before commit');
        }
      }
    };

    $router = new EventRouter($this->createStub(IDomainEventDispatcher::class), $outbox);
    $publish = new DomainEventsPublishMiddleware($events, $router);
    $transaction = new TransactionalCommandMiddleware(new PdoTransactionBoundary(new PdoConnection($this->db)));
    $handle = static function(JoinTeamCommand $command) use ($teams): void {
      $team = $teams->load($command->team);
      $team->join();
      $teams->save($team);
    };
    $transaction->execute(new JoinTeamCommand(42), static fn($command) => $publish->execute($command, $handle));
  }

  public function test_both_rows_roll_back_on_publication_failure(): void {
    try {
      $this->join(true);
      $this->fail('Expected publication failure');
    } catch( \RuntimeException $error ) {
      $this->assertSame('Failed before commit', $error->getMessage());
    }
    $this->assertSame(0, $this->db->query('SELECT COUNT(*) FROM members')->fetchColumn());
    $this->assertSame(0, $this->db->query('SELECT COUNT(*) FROM outbox')->fetchColumn());
  }

  public function test_repeated_delivery_reconciles_against_current_membership(): void {
    $this->join();
    $payloads = $this->db->query('SELECT payload FROM outbox')->fetchAll(PDO::FETCH_COLUMN);
    $this->assertCount(1, $payloads);
    $change = MembershipChanged::from_payload(json_decode($payloads[0], true, 512, JSON_THROW_ON_ERROR));
    $this->assertSame(42, $change->team);

    // Connections' command receives a team ID. The event grants no access itself.
    $reconcile = function(int $team): void {
      $this->db->prepare('DELETE FROM placements WHERE team = ? AND NOT EXISTS
        (SELECT 1 FROM members WHERE team = ?)')->execute([$team, $team]);
      $this->db->prepare('INSERT INTO placements SELECT team FROM members
        WHERE team = ? ON CONFLICT DO NOTHING')->execute([$team]);
    };
    $reconcile($change->team);
    $reconcile($change->team);
    $this->assertSame([42], $this->db->query('SELECT team FROM placements')->fetchAll(PDO::FETCH_COLUMN));

    // Simulate a revocation before the old delivery is retried.
    $this->db->exec('DELETE FROM members');
    $reconcile($change->team);
    $this->assertSame(0, $this->db->query('SELECT COUNT(*) FROM placements')->fetchColumn());
    $this->assertSame(1, $this->db->query('SELECT COUNT(*) FROM outbox')->fetchColumn());
  }
}
