<?php

declare(strict_types=1);

namespace TangibleDDD\Symfony\Tests\Kernel;

use TangibleDDD\Runtime\FrozenClock;
use TangibleDDD\Runtime\Ops\Layer;
use TangibleDDD\Symfony\Tests\Kernel\App\CommandHandlers\ContinueWaitingHandler;
use TangibleDDD\Symfony\Tests\Kernel\App\Commands\AnnounceCommand;
use TangibleDDD\Symfony\Tests\Kernel\App\Commands\ContinueWaitingCommand;
use TangibleDDD\Symfony\Tests\Kernel\App\Events\AnswerArrived;

/**
 * Saga::wait() on the bundle wiring: the app only declares its handler. The
 * answer travels the outbox, the facts transport and the compiled
 * subscription map; its wake travels ddd_wakeups and runs the app's command.
 */
final class WorkflowWaitTest extends KernelTestBase {

  protected static string $variant = 'frozen_clock';

  protected function setUp(): void {
    parent::setUp();
    ContinueWaitingHandler::$answered = ContinueWaitingHandler::$breaks = ContinueWaitingHandler::$asking_breaks = [];
  }

  public function test_an_announced_answer_wakes_the_run_that_waits_for_it(): void {
    (new ContinueWaitingCommand(who: 'ann'))->send();
    (new ContinueWaitingCommand(who: 'bob'))->send();
    self::assertSame(['waiting-invite:ann', 'waiting-invite:bob'], $this->did());
    self::assertSame(2, $this->countRows("SELECT count(*) FROM ddd_behaviour_workflow_waits WHERE state = 'open'"));
    $this->drain();
    self::assertSame(2, $this->countRows('SELECT count(*) FROM ddd_wakeups'), 'both looks are done; the limits stay');

    $this->announce(new AnswerArrived('ann'), answered: false);
    self::assertSame(['waiting-invite:ann', 'waiting-invite:bob'], $this->did(), 'an event is only a reason to ask');

    $this->announce(new AnswerArrived('ann'));

    self::assertSame(['waiting-invite:ann', 'waiting-invite:bob', 'waiting-send:ann'], $this->did());
    self::assertSame([['bob', false], ['ann', true]], $this->runs());
    self::assertSame(1, $this->countRows('SELECT count(*) FROM ddd_behaviour_workflow_waits'));
    self::assertSame(1, $this->countRows('SELECT count(*) FROM ddd_wakeups'), 'ann\'s limit went with her wait');
    self::assertSame(0, $this->countRows('SELECT count(*) FROM ddd_delivery_ledger WHERE attempts > 0 AND delivered_at IS NULL'));

    $this->clock()->advance('+3601 seconds');
    $this->drain();
    self::assertSame([['ann', true], ['bob', true]], $this->runs(), 'bob\'s limit ended his saga');
    self::assertNotContains('waiting-send:bob', $this->did());
  }

  /** Any other error is final for a process wake. Here nothing has happened yet, so it is tried again. */
  public function test_a_wake_that_fails_while_waiting_is_retried_whatever_the_error(): void {
    ContinueWaitingHandler::$answered['ann'] = true;
    ContinueWaitingHandler::$asking_breaks = [];
    (new ContinueWaitingCommand(who: 'cat'))->send();
    ContinueWaitingHandler::$answered['cat'] = true;
    ContinueWaitingHandler::$asking_breaks = [new \DomainException('profile service away')];

    $this->drain();

    $look = $this->look();
    self::assertSame([1, null], [(int) $look['attempts'], $look['exhausted_at']]);
    self::assertStringContainsString('profile service away', (string) $look['last_error']);
    $this->clock()->advance('+3 seconds');
    $this->drain();
    self::assertSame(['waiting-invite:cat', 'waiting-send:cat'], $this->did());
  }

  /** And behind the wait not even an error that is normally retried is. */
  public function test_a_run_that_stops_behind_its_wait_waits_for_the_operator(): void {
    (new ContinueWaitingCommand(who: 'dan'))->send();
    ContinueWaitingHandler::$answered['dan'] = true;
    ContinueWaitingHandler::$breaks = [new \TangibleDDD\Infra\Exceptions\LockingException('locked after sending')];

    $this->drain();
    $this->clock()->advance('+1000 seconds');
    $this->drain();

    self::assertSame(['waiting-invite:dan', 'waiting-send:dan'], $this->did(), 'sent once');
    $look = $this->look();
    self::assertNotNull($look['exhausted_at']);
    self::assertNull($look['next_attempt_at']);
    $listed = self::getContainer()->get('test.operator_view')->list(Layer::Wakeup);
    self::assertSame([$look['idempotency_key']], array_column($listed, 'key'));

    $this->console('ddd:ops:stranded', ['--rearm' => [$look['idempotency_key']]]);
    $this->drain();

    self::assertSame(['waiting-invite:dan', 'waiting-send:dan', 'waiting-send:dan'], $this->did());
    self::assertSame([['dan', true]], $this->runs());
    self::assertSame(0, $this->countRows('SELECT count(*) FROM ddd_behaviour_workflow_waits'));
    self::assertSame([], self::getContainer()->get('test.operator_view')->list(Layer::Wakeup));
  }

  /** The workers are more than a lease behind, so the relay sends the same wake again. The run stops behind its wait once. */
  public function test_a_queue_that_is_behind_runs_a_wake_once(): void {
    (new ContinueWaitingCommand(who: 'eve'))->send();
    ContinueWaitingHandler::$answered['eve'] = true;
    ContinueWaitingHandler::$breaks = [new \RuntimeException('timed out after sending')];
    $this->console('ddd:relay', ['--once' => true]);
    $this->clock()->advance('+301 seconds');
    $this->console('ddd:relay', ['--once' => true]);
    self::assertSame(2, $this->countRows("SELECT count(*) FROM messenger_messages WHERE body LIKE '%:look%'"));

    $this->drain();

    self::assertSame(['waiting-invite:eve', 'waiting-send:eve'], $this->did());
    self::assertSame([$this->look()['idempotency_key']], array_column(self::getContainer()->get('test.operator_view')->list(Layer::Wakeup), 'key'));
    self::assertSame('interrupted', $this->db->fetchOne('SELECT state FROM ddd_behaviour_workflow_waits'));
  }

  /** A deploy removed a class that one parked run also waits for. */
  public function test_a_wait_that_cannot_be_read_keeps_no_other_run_waiting(): void {
    (new ContinueWaitingCommand(who: 'ann'))->send();
    $this->drain();
    $this->db->executeStatement("UPDATE ddd_behaviour_workflow_waits SET awaited = replace(awaited, 'AnswerArrived', 'Removed')");
    (new ContinueWaitingCommand(who: 'ann'))->send();
    $this->drain();

    $this->announce(new AnswerArrived('ann'));

    self::assertSame([['ann', false], ['ann', true]], $this->runs());
  }

  // ── helpers ─────────────────────────────────────────────────────────────

  private function announce(AnswerArrived $answer, bool $answered = true): void {
    if ($answered) {
      ContinueWaitingHandler::$answered[$answer->who] = true;
    }
    (new AnnounceCommand($answer))->send();
    $this->drain();
  }

  /** @return array<string, mixed> */
  private function look(): array {
    $row = $this->db->fetchAssociative("SELECT * FROM ddd_wakeups WHERE idempotency_key LIKE '%:look'");
    self::assertIsArray($row);
    return $row;
  }

  /** @return list<string> */
  private function did(): array {
    return array_map('strval', $this->db->fetchFirstColumn("SELECT listener || ':' || widget_id FROM app_listener_runs WHERE listener LIKE 'waiting-%' ORDER BY id"));
  }

  /** @return list<array{string, bool}> who, and whether their run is complete; the open ones first */
  private function runs(): array {
    return array_map(
      static fn (array $row) => [(string) json_decode((string) $row['behaviour_configs'], true)[0]['who'], (bool) $row['is_complete']],
      $this->db->fetchAllAssociative("SELECT * FROM ddd_behaviour_workflows WHERE ref_type = 'waiting' ORDER BY is_complete, id")
    );
  }

  private function clock(): FrozenClock {
    $clock = self::getContainer()->get('tangible_ddd.clock');
    self::assertInstanceOf(FrozenClock::class, $clock);
    return $clock;
  }

  /** ddd:relay --once, then one message from whichever queue has a due one, until nothing moves. */
  private function drain(): void {
    for ($i = 0; $i < 30; $i++) {
      $this->console('ddd:relay', ['--once' => true]);
      $queue = $this->db->fetchOne(
        'SELECT queue_name FROM messenger_messages WHERE delivered_at IS NULL AND available_at <= now() ORDER BY id LIMIT 1'
      );
      if ($queue === false) {
        return;
      }
      $consume = $this->console('messenger:consume', ['receivers' => [$queue], '--limit' => 1, '--time-limit' => 20]);
      self::assertSame(0, $consume->getStatusCode(), $consume->getDisplay() . $consume->getErrorOutput());
    }
    self::fail('the workers did not go idle');
  }
}
