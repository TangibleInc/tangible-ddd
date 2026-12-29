<?php

declare(strict_types=1);

namespace TangibleDDD\Core\Tests\Unit\BehaviourWorkflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TangibleDDD\Application\BehaviourWorkflows\Behaviour;
use TangibleDDD\Application\BehaviourWorkflows\Honours;
use TangibleDDD\Application\BehaviourWorkflows\ICarriesWorkflowWake;
use TangibleDDD\Application\BehaviourWorkflows\IWorkflowWaitStore;
use TangibleDDD\Application\BehaviourWorkflows\Result;
use TangibleDDD\Application\BehaviourWorkflows\RunInterrupted;
use TangibleDDD\Application\BehaviourWorkflows\Saga;
use TangibleDDD\Application\BehaviourWorkflows\WaitLimit;
use TangibleDDD\Application\BehaviourWorkflows\WaitState;
use TangibleDDD\Application\BehaviourWorkflows\WakeNotAnswered;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowWait;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowWaits;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowWake;
use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Application\Correlation\Correlation;
use TangibleDDD\Application\Process\AwaitAlarm;
use TangibleDDD\Application\Process\AwaitEvent;
use TangibleDDD\Application\Process\Awaits;
use TangibleDDD\Core\Tests\Unit\Fixtures\OrderPlaced;
use TangibleDDD\Core\Tests\Unit\Fixtures\RecordingLogger;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ContinueReport;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\CorrectionConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\FieldChanged;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\NoticeConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ReportingVocabulary;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ReportSent;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ResendConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\WaitBench;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\WaitingReporting;
use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\Events\IIntegrationEvent;
use TangibleDDD\Domain\Events\IntegrationEvent;
use TangibleDDD\Domain\Exceptions\InvariantException;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionStatus;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItem;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemList;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemStatus;
use TangibleDDD\IncorrectUsage;
use TangibleDDD\Runtime\Delivery\ISubscriptionRegistry;
use TangibleDDD\Runtime\Delivery\Subscriber;
use TangibleDDD\Runtime\Delivery\SubscriptionRegistry;
use TangibleDDD\Runtime\HostDefaults;
use TangibleDDD\Runtime\Scheduling\IWakeupScheduler;
use TangibleDDD\Testing\InMemoryWakeupScheduler;

require_once dirname(__DIR__) . '/Fixtures/Workflow/WorkflowFixtures.php';
require_once dirname(__DIR__) . '/Fixtures/Workflow/ReportingFixtures.php';
require_once dirname(__DIR__) . '/Fixtures/Workflow/WaitFixtures.php';

/** A handler that waits for an event it never declared. */
#[Honours(ReportingVocabulary::class)]
final class ForgetfulReporting extends WaitingReporting {
  #[Behaviour]
  protected function correct(CorrectionConfig $config, WorkItem $item): Saga {
    return self::four_phases(static fn () => Result::await(new AwaitEvent(OrderPlaced::class), WaitLimit::none()), $this->journal);
  }

  public static function four_phases(\Closure $wait, \TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\Journal $journal): Saga {
    $done = static function (string $what) use ($journal): \Closure {
      return static function () use ($what, $journal): Result {
        $journal->add($what);
        return Result::completed();
      };
    };
    return Saga::sequence($done('ask'), Saga::wait($wait), $done('send'), $done('tell'));
  }
}

/** The same behaviour after a deploy that turned the waiting phase into an ordinary one. */
#[Honours(ReportingVocabulary::class)]
final class ReworkedReporting extends WaitingReporting {
  #[Behaviour]
  protected function correct(CorrectionConfig $config, WorkItem $item): Saga {
    $ordinary = static fn () => Result::completed();
    return Saga::sequence($ordinary, $ordinary, $ordinary, $ordinary);
  }
}

/** Two learners at a phase that waits. */
#[Honours(ReportingVocabulary::class)]
final class CrowdedReporting extends WaitingReporting {
  protected function generate_work_items(BehaviourWorkflow $workflow, BaseBehaviourConfig $config): WorkItemList {
    return new WorkItemList([new WorkItem(null, 0, 0, 1, 'a'), new WorkItem(null, 0, 0, 1, 'b')]);
  }
}

/** Its command loses the wake. */
#[Honours(ReportingVocabulary::class)]
final class CarelessReporting extends WaitingReporting {
  public static function wake_command(WorkflowWake $wake): ICommand&ICarriesWorkflowWake {
    return new ContinueReport($wake->workflow_id);
  }
}

final class SagaWaitTest extends TestCase {

  private WaitBench $bench;

  protected function setUp(): void {
    HostDefaults::reset_for_tests();
    BaseBehaviourConfig::reset_types_for_tests();
    foreach (ReportingVocabulary::TYPES as [$type, $class]) {
      BaseBehaviourConfig::register_type($type, $class);
    }
    HostDefaults::provide(LoggerInterface::class, new RecordingLogger());
    $this->bench = new WaitBench();
  }

  protected function tearDown(): void {
    WaitBench::$current = null;
    Correlation::reset();
    BaseBehaviourConfig::reset_types_for_tests();
    HostDefaults::reset_for_tests();
  }

  /** @param list<string> $effects */
  private function assert_did(array $effects, string $message = ''): void {
    self::assertSame($effects, $this->bench->effects(), $message);
  }

  private function assert_waits(int $id, int $idx, int $phase): void {
    $run = $this->bench->run($id);
    self::assertTrue($run->is_active());
    self::assertSame([$idx, $phase], [$run->get_current_idx(), $run->get_current_phase()]);
    self::assertTrue($this->bench->waits->open_wait_of($id)?->stands_at($idx, $phase));
  }

  private function assert_over(int $id): void {
    self::assertTrue($this->bench->run($id)->is_complete());
    self::assertSame([], $this->bench->waits->all(), 'no wait is left behind');
  }

  private static function thrown(\Closure $what): ?\Throwable {
    try {
      $what();
      return null;
    } catch (\Throwable $e) {
      return $e;
    }
  }

  // ── Parking ──────────────────────────────────────────────────────────────

  public function test_a_run_parks_at_a_phase_that_waits(): void {
    $id = $this->bench->start(new CorrectionConfig(), new NoticeConfig());

    $this->assert_did(['ask']);
    $this->assert_waits($id, 0, 2);
    $wait = $this->bench->waits->open_wait_of($id);
    self::assertSame([WaitingReporting::class, "story-$id", null], [$wait->handler, $wait->correlation_id, $wait->due_at]);
    self::assertSame(WorkItemStatus::waiting, $this->bench->items->get_for_step($id, 0, 2)[0]->status);
    self::assertSame(BehaviourExecutionStatus::waiting, $this->bench->run($id)->get_current_result()->status);
    self::assertSame(['look'], $this->bench->scheduled(), 'no limit, so nothing is due later');
  }

  public function test_a_timer_goes_on_when_it_is_due_and_not_before(): void {
    $id = $this->bench->start(new ResendConfig(120));
    self::assertSame(['due'], $this->bench->scheduled(), 'nothing to look for');

    $this->bench->later(119);
    $this->bench->work();
    $this->assert_did([]);

    $this->bench->later(1);
    self::assertSame([], $this->bench->work());
    $this->assert_did(['send(wrong)']);
    $this->assert_over($id);
  }

  /** @return iterable<string, array{\Closure(WaitBench, int): void}> */
  public static function other_dispatches(): iterable {
    yield 'by the bare run id' => [static fn (WaitBench $b, int $id) => (new ContinueReport($id))->send()];
    yield 'by a consumer that releases the item itself' => [static fn (WaitBench $b, int $id) => $b->fresh()->wake($id)];
    yield 'by a redelivered start' => [static fn (WaitBench $b, int $id) => $b->fresh()->start_ignited($b->run($id))];
  }

  #[DataProvider('other_dispatches')]
  public function test_a_dispatch_that_is_no_wake_leaves_a_waiting_run_alone(\Closure $dispatch): void {
    foreach ([new ResendConfig(), new CorrectionConfig()] as $config) {
      $id = $this->bench->start($config);
      $before = [$this->bench->runs->rows, $this->bench->waits->snapshot(), $this->bench->effects()];

      $dispatch($this->bench, $id);

      self::assertSame($before[0], $this->bench->runs->rows);
      self::assertEquals($before[1], $this->bench->waits->snapshot());
      self::assertSame($before[2], $this->bench->effects());
    }
    $this->bench->email = 'right';
    $this->bench->later(120);
    $this->bench->work();
    self::assertCount(2, $this->bench->journal->only('send'), 'and their own wakes still work');
  }

  // ── What releases a run ──────────────────────────────────────────────────

  public function test_an_event_is_only_a_reason_to_ask(): void {
    $id = $this->bench->start(new CorrectionConfig());
    $this->bench->work();
    $before = [$this->bench->runs->rows, $this->bench->items->rows];

    self::assertSame(1, $this->bench->arrives(new FieldChanged(5)), 'an edit the report already had, delivered late');
    $this->bench->work();

    self::assertCount(3, $this->bench->asked, 'on arrival, by the look, by the event');
    self::assertSame($before, [$this->bench->runs->rows, $this->bench->items->rows], 'still waiting stores nothing');
    $this->assert_waits($id, 0, 2);
  }

  public function test_a_real_change_releases_it_once(): void {
    $id = $this->bench->start(new CorrectionConfig(), new NoticeConfig());
    $this->bench->work();

    $this->bench->email = 'right';
    $this->bench->arrives(new FieldChanged(5), 'e1');
    $this->bench->arrives(new FieldChanged(5), 'e1');
    $this->bench->arrives(new FieldChanged(5), 'e2');
    self::assertSame([], $this->bench->work());
    $this->bench->arrives(new FieldChanged(5), 'e1');
    $this->bench->work();

    $this->assert_did(['ask', 'send(right)', 'tell', 'notice:42:42']);
    $this->assert_over($id);
    $results = $this->bench->run($id)->get_behaviour_results()[0];
    self::assertContains('corrected', array_map(static fn (BehaviourExecutionResult $r) => $r->context['message'], $results->history), 'with the reason the phase gave');
  }

  public function test_a_change_made_before_the_wait_opened_is_found(): void {
    $this->bench->sent[1] = 'wrong';
    $this->bench->email = 'fixed meanwhile';
    $id = $this->bench->start(new CorrectionConfig());

    $this->bench->work();

    $this->assert_did(['ask', 'send(fixed meanwhile)', 'tell']);
    $this->assert_over($id);
  }

  /** The invitation has gone out; the edit lands before the transaction that parks the run. */
  public function test_a_change_made_while_the_wait_opens_is_found(): void {
    $this->bench->hooks['asking'] = function (): void {
      $this->bench->hooks['asking'] = null;
      self::assertSame(0, $this->bench->arrives(new FieldChanged(5)), 'nobody is waiting yet');
    };
    $id = $this->bench->start(new CorrectionConfig());
    $this->bench->email = 'right';

    $this->bench->work();

    $this->assert_over($id);
  }

  public function test_the_phase_is_handed_the_event(): void {
    $this->bench->sent[1] = null; // the report was sent before values were kept
    $id = $this->bench->start(new CorrectionConfig());
    $this->bench->work();
    $this->assert_waits($id, 0, 2);

    $this->bench->arrives(new FieldChanged(5, 'state'));
    $this->bench->work();

    self::assertEquals(new FieldChanged(5, 'state'), end($this->bench->asked));
    $this->assert_over($id);
  }

  /** The event that started the run is also one it waits for. */
  public function test_the_event_that_started_the_run_does_not_end_its_wait(): void {
    $id = $this->bench->start(new CorrectionConfig(), new NoticeConfig());
    $this->bench->arrives(new ReportSent(1));
    $this->bench->work();
    $this->assert_waits($id, 0, 2);

    $this->bench->newer[1] = true;
    $this->bench->arrives(new ReportSent(1), 'e2');
    $this->bench->work();

    $this->assert_did(['ask', 'notice:42:42'], 'the saga ends, the run goes on');
    $this->assert_over($id);
    self::assertSame('superseded', $this->bench->run($id)->get_behaviour_results()[0]->context['message']);
  }

  public function test_an_event_about_someone_else_wakes_nobody(): void {
    $this->bench->start(new CorrectionConfig());

    self::assertSame(0, $this->bench->arrives(new FieldChanged(6)));
    self::assertSame(0, $this->bench->arrives(new ReportSent(99)));
    self::assertSame(0, $this->bench->arrives(new OrderPlaced()));
    self::assertTrue($this->bench->service()->is_awaited(FieldChanged::class, FieldChanged::key(5)));
    self::assertFalse($this->bench->service()->is_awaited(FieldChanged::class, FieldChanged::key(6)));
  }

  public function test_a_timer_delivered_twice_does_not_release_the_wait_behind_it(): void {
    $id = $this->bench->start(new ResendConfig(120), new CorrectionConfig());
    [$timer] = $this->bench->wakeups->pending();
    $this->bench->later(120);
    $this->bench->work();
    $this->assert_waits($id, 1, 2);
    $before = $this->bench->state();

    $this->bench->service()->wake($timer);

    self::assertEquals($before, $this->bench->state());
    $this->assert_did(['send(wrong)', 'ask']);
  }

  public function test_one_event_wakes_every_run_it_concerns_and_one_failure_stops_no_other(): void {
    $a = $this->bench->start(new CorrectionConfig());
    $b = $this->bench->start(new CorrectionConfig());
    $this->bench->learners[3] = 6;
    $other = $this->bench->start(new CorrectionConfig());
    $this->bench->work();
    $this->bench->email = 'right';

    self::assertSame(2, $this->bench->arrives(new FieldChanged(5)));
    $this->bench->hooks['dispatching'] = static fn () => throw new \RuntimeException('database away');
    self::assertCount(1, $this->bench->work());

    self::assertFalse($this->bench->run($a)->is_complete());
    self::assertTrue($this->bench->run($b)->is_complete());
    $this->assert_waits($other, 0, 2);
    $this->bench->later(2);
    $this->bench->work();
    self::assertTrue($this->bench->run($a)->is_complete(), 'on its next try');
  }

  // ── The limit ────────────────────────────────────────────────────────────

  public function test_at_the_limit_it_goes_on_or_leaves_as_the_author_said(): void {
    $this->bench->limit = WaitLimit::go_on_after(3600);
    $on = $this->bench->start(new CorrectionConfig());
    $this->bench->limit = WaitLimit::leave_after(3600);
    $leave = $this->bench->start(new CorrectionConfig(), new NoticeConfig());
    $this->bench->work();
    $this->bench->later(3599);
    $this->bench->work();
    $this->assert_did(['ask', 'ask']);

    $this->bench->later(1);
    $this->bench->work();

    $this->assert_did(['ask', 'ask', 'send(wrong)', 'tell', 'notice:42:42']);
    self::assertTrue($this->bench->run($on)->is_complete());
    $this->assert_over($leave);
  }

  public function test_at_the_limit_a_change_whose_event_is_late_still_counts(): void {
    $this->bench->limit = WaitLimit::leave_after(3600);
    $id = $this->bench->start(new CorrectionConfig());
    $this->bench->work();
    $this->bench->email = 'right';

    $this->bench->later(3600);
    $this->bench->work();

    $this->assert_did(['ask', 'send(right)', 'tell']);
    $this->assert_over($id);
  }

  public function test_a_released_run_takes_its_limit_with_it(): void {
    $this->bench->limit = WaitLimit::leave_after(3600);
    $this->bench->start(new CorrectionConfig());
    self::assertSame(['due', 'look'], $this->bench->scheduled());
    $this->bench->email = 'right';

    $this->bench->work();

    self::assertSame([], $this->bench->scheduled());
  }

  // ── Runs parked before waits were stored ─────────────────────────────────

  public function test_a_run_parked_by_an_older_release_goes_on_when_its_consumer_releases_it(): void {
    foreach ([[new ResendConfig(), 1], [new CorrectionConfig(), 2]] as [$config, $phase]) {
      $waiting = BehaviourExecutionResult::builder($config, $phase)(true, 'waiting', BehaviourExecutionStatus::waiting);
      $id = $this->bench->runs->seed(new BehaviourWorkflow(null, 90 + $phase, 'request', [$config], [$waiting], 0, $phase));
      $this->bench->items->save(new WorkItem(null, $id, 0, $phase, '42', WorkItemStatus::waiting, 1));

      (new ContinueReport($id))->send();
      self::assertFalse($this->bench->run($id)->is_complete(), 'a dispatch that releases nothing, as before');
      $this->bench->fresh()->wake($id);

      $this->assert_over($id);
    }
    self::assertSame([], $this->bench->asked, 'the old release was the answer');
    $this->assert_did(['send(wrong)', 'send(wrong)', 'tell'], 'no second interval, no second invitation');
  }

  // ── Trace ────────────────────────────────────────────────────────────────

  public function test_a_wake_stays_in_the_runs_story_and_is_caused_by_the_event(): void {
    $id = $this->bench->start(new CorrectionConfig());
    $this->bench->work();
    $this->bench->arrives(new FieldChanged(5), 'event-7');
    $this->bench->work();

    self::assertSame([["story-$id", null], ["story-$id", null], ["story-$id", 'event-7']], $this->bench->traces);
  }

  // ── Failing while the wait is open ───────────────────────────────────────

  /** @return iterable<string, array{\Closure(WaitBench): void, string}> */
  public static function failures_while_open(): iterable {
    yield 'the command throws' => [static function (WaitBench $b): void {
      $b->hooks['dispatching'] = static fn () => throw new \RuntimeException('no connection');
    }, 'no connection'];
    yield 'the phase throws' => [static function (WaitBench $b): void {
      $b->hooks['asking'] = static fn () => throw new \RuntimeException('profile service away');
    }, 'profile service away'];
    yield 'the consumer returns no run' => [static function (WaitBench $b): void {
      $b->returns_no_run = true;
    }, 'get_workflows()'];
    yield 'the run is not stored' => [static function (WaitBench $b): void {
      $b->runs->next_save = 'throw';
    }, 'disk full'];
    yield 'the item is not stored' => [static function (WaitBench $b): void {
      $b->items->next_save = 'throw';
    }, 'disk full'];
    yield 'the run is lost without a word' => [static function (WaitBench $b): void {
      $b->runs->next_save = 'ignore';
    }, 'not stored as saved'];
    yield 'the item is lost without a word' => [static function (WaitBench $b): void {
      $b->items->next_save = 'ignore';
    }, 'not stored as saved'];
    yield 'the commit fails' => [static function (WaitBench $b): void {
      $b->hooks['asking'] = static fn () => $b->boundary->fail_next_commit('gone away');
    }, 'gone away'];
  }

  #[DataProvider('failures_while_open')]
  public function test_a_wake_that_fails_leaves_the_wait_open_and_works_later(\Closure $break, string $mention): void {
    $id = $this->bench->start(new CorrectionConfig());
    $this->bench->work();
    $this->bench->email = 'right';
    $this->bench->arrives(new FieldChanged(5));
    $before = [$this->bench->runs->rows, $this->bench->items->rows, $this->bench->waits->snapshot()];
    $break($this->bench);

    [$error] = $this->bench->work();

    self::assertInstanceOf(WakeNotAnswered::class, $error);
    self::assertStringContainsString($mention, $error->getMessage());
    self::assertEquals($before, [$this->bench->runs->rows, $this->bench->items->rows, $this->bench->waits->snapshot()]);
    $this->assert_did(['ask']);

    $this->bench->returns_no_run = false;
    $this->bench->later(2);
    self::assertSame([], $this->bench->work());
    $this->assert_did(['ask', 'send(right)', 'tell']);
    $this->assert_over($id);
  }

  /** `failed` from a waiting phase is "cannot tell yet", not a failed item. */
  public function test_a_phase_that_cannot_tell_is_asked_again_and_keeps_its_limit(): void {
    $this->bench->handler = UnsureReporting::class;
    $id = $this->bench->start(new CorrectionConfig());
    $due = $this->bench->waits->open_wait_of($id)->due_at;
    UnsureReporting::$answers = [Result::failed('profile service away'), Result::completed()];

    [$error] = $this->bench->work();
    self::assertStringContainsString('profile service away', $error->getMessage());
    self::assertEquals($due, $this->bench->waits->open_wait_of($id)->due_at);
    self::assertSame(1, $this->bench->items->get_for_step($id, 0, 2)[0]->attempts, 'being asked is not an attempt');

    $this->bench->later(2);
    $this->bench->work();
    $this->assert_over($id);
  }

  public function test_a_broken_rule_in_a_waiting_phase_fails_the_run_and_ends_its_wait(): void {
    $this->bench->limit = WaitLimit::leave_after(3600);
    $id = $this->bench->start(new CorrectionConfig(), new NoticeConfig());
    $this->bench->hooks['asking'] = static fn () => throw new InvariantException('the learner is gone');

    self::assertSame([], $this->bench->work());

    self::assertTrue($this->bench->run($id)->is_failed());
    self::assertSame([[], []], [$this->bench->waits->all(), $this->bench->scheduled()]);
  }

  /** @return iterable<string, array{\Closure(WaitBench, int): void}> */
  public static function runs_that_are_elsewhere(): iterable {
    yield 'failed by an operator' => [static function (WaitBench $b, int $id): void {
      $run = $b->run($id);
      $run->fail();
      $b->runs->save($run);
    }];
    yield 'moved on by a repair' => [static function (WaitBench $b, int $id): void {
      $b->runs->rows[$id] = serialize(new BehaviourWorkflow($id, 1, 'request', $b->run($id)->get_behaviour_configs(), [], 0, 4));
    }];
  }

  #[DataProvider('runs_that_are_elsewhere')]
  public function test_the_wait_of_a_run_that_ended_or_moved_is_dropped(\Closure $move): void {
    $id = $this->bench->start(new CorrectionConfig());
    $move($this->bench, $id);
    $rows = $this->bench->runs->rows;

    self::assertSame([], $this->bench->work());

    self::assertSame([], $this->bench->waits->all());
    self::assertSame($rows, $this->bench->runs->rows);
    $this->assert_did(['ask']);
  }

  // ── Parking is all or nothing ────────────────────────────────────────────

  /** @return iterable<string, array{\Closure(WaitBench): void}> */
  public static function failures_while_parking(): iterable {
    foreach (['throw', 'ignore'] as $fate) {
      yield "the run: $fate" => [static fn (WaitBench $b) => $b->runs->next_save = $fate];
      yield "the item: $fate" => [static fn (WaitBench $b) => $b->items->next_save = $fate];
    }
    yield 'the commit' => [static fn (WaitBench $b) => $b->boundary->fail_next_commit('gone away')];
  }

  #[DataProvider('failures_while_parking')]
  public function test_a_run_that_cannot_be_parked_is_as_it_was(\Closure $break): void {
    $this->bench->hooks['asking'] = fn () => $break($this->bench);
    try {
      $this->bench->start(new CorrectionConfig());
      self::fail('expected the failure to reach the caller');
    } catch (\RuntimeException) {
    }

    self::assertSame([[], []], [$this->bench->waits->all(), $this->bench->scheduled()]);
    self::assertSame(WorkItemStatus::pending, $this->bench->items->get_for_step(1, 0, 2)[0]->status);
    (new ContinueReport(1))->send();
    $this->assert_waits(1, 0, 2);
  }

  // ── Failing behind the wait ──────────────────────────────────────────────

  private function release(): int {
    $id = $this->bench->start(new CorrectionConfig());
    $this->bench->work();
    $this->bench->email = 'right';
    $this->bench->arrives(new FieldChanged(5));
    return $id;
  }

  public function test_what_fails_behind_the_wait_is_not_repeated_until_an_operator_says_so(): void {
    $id = $this->release();
    $this->bench->hooks['sending'] = static fn () => throw new \RuntimeException('timed out after sending');

    [$error] = $this->bench->work();

    self::assertInstanceOf(RunInterrupted::class, $error);
    self::assertStringContainsString('timed out after sending', $error->getMessage());
    $this->bench->later(3600);
    $this->bench->work();
    $this->assert_did(['ask', 'send(right)'], 'nothing repeats it');
    self::assertTrue($this->bench->run($id)->is_active());

    $this->bench->rearm();
    self::assertSame([], $this->bench->work());
    $this->assert_did(['ask', 'send(right)', 'send(right)', 'tell']);
    $this->assert_over($id);
  }

  /** A queue can deliver the wake again without any operator: a second message, or a host that could not take it off its schedule. */
  public function test_an_interrupted_run_goes_on_once_for_every_time_it_is_re_armed(): void {
    $id = $this->release();
    $fail = static fn () => throw new \RuntimeException('timed out after sending');
    $this->bench->hooks['sending'] = $fail;
    $this->bench->work();
    [$wake] = array_values($this->bench->for_operator);

    self::assertInstanceOf(RunInterrupted::class, self::thrown(fn () => $this->bench->service()->wake($wake)));
    $this->assert_did(['ask', 'send(right)'], 'nobody re-armed it');

    $this->bench->hooks['sending'] = $fail;
    $this->bench->rearm();
    self::assertInstanceOf(RunInterrupted::class, $this->bench->work()[0]);
    self::assertInstanceOf(RunInterrupted::class, self::thrown(fn () => $this->bench->service()->wake($wake)));
    $this->assert_did(['ask', 'send(right)', 'send(right)'], 'the decision was used up');

    $this->bench->rearm();
    $this->bench->work();
    $this->assert_did(['ask', 'send(right)', 'send(right)', 'send(right)', 'tell']);
    $this->assert_over($id);
  }

  /** It stopped before the next phase had a work item. That is still the operator's to judge: making the items is the consumer's code too. */
  public function test_a_run_interrupted_before_its_next_phase_began_stays_put_too(): void {
    $id = $this->release();
    $this->bench->hooks['generating'] = static fn () => throw new \RuntimeException('list service away');
    $this->bench->work();
    [$wake] = array_values($this->bench->for_operator);

    self::assertInstanceOf(RunInterrupted::class, self::thrown(fn () => $this->bench->service()->wake($wake)));
    $this->assert_did(['ask']);

    $this->bench->rearm();
    $this->bench->work();
    $this->assert_over($id);
  }

  /** Both copies have read that the wake was re-armed. The first to say so runs the run on. */
  public function test_a_decision_that_two_copies_have_read_counts_once(): void {
    $id = $this->release();
    $this->bench->hooks['sending'] = static fn () => throw new \RuntimeException('timed out after sending');
    $this->bench->work();
    [$wake] = array_values($this->bench->for_operator);
    $this->bench->rearm();
    $slow = new class($this->bench->waits) implements IWorkflowWaitStore {
      public function __construct(private IWorkflowWaitStore $store) {}
      public function open(WorkflowWait $wait): void { $this->store->open($wait); }
      public function find(string $id): ?WorkflowWait { return $this->store->find($id); }
      public function open_wait_of(int $workflow_id): ?WorkflowWait { return $this->store->open_wait_of($workflow_id); }
      public function awaiting(array $event_classes, ?string $await_key): array { return $this->store->awaiting($event_classes, $await_key); }
      public function settle(string $id, string $wake_key): bool { return $this->store->settle($id, $wake_key); }
      public function move(string $id, WaitState $from, WaitState $to): bool {
        \Fiber::suspend();
        return $this->store->move($id, $from, $to);
      }
      public function delete(string $id): void { $this->store->delete($id); }
      public function forget_finished(int $workflow_id): void { $this->store->forget_finished($workflow_id); }
    };
    HostDefaults::provide(IWorkflowWaitStore::class, $slow);
    $first = new \Fiber(fn () => $this->bench->service()->wake($wake));
    $first->start();
    HostDefaults::provide(IWorkflowWaitStore::class, $this->bench->waits);
    $second = $this->worker('e1', 'sending');

    $first->resume();
    self::assertTrue($first->isTerminated());
    $this->assert_did(['ask', 'send(right)', 'send(right)']);
    $second->resume();

    $this->assert_did(['ask', 'send(right)', 'send(right)', 'tell']);
    $this->assert_over($id);
  }

  /** Another wake of the same wait can be on the list too, from when it was still open. Re-arming that one decides nothing about the run. */
  public function test_only_the_wake_that_stopped_can_be_re_armed(): void {
    $id = $this->release();
    $this->bench->hooks['sending'] = static fn () => throw new \RuntimeException('timed out after sending');
    $this->bench->work();
    $wait = $this->bench->waits->all()[0];

    WorkflowWaits::rearm($this->bench->waits, "wait:{$wait->id}:look");
    WorkflowWaits::rearm($this->bench->waits, 'continue:7:1');
    self::assertSame(WaitState::Interrupted, $this->bench->waits->all()[0]->state);

    WorkflowWaits::rearm($this->bench->waits, (string) $wait->settled_by);
    self::assertSame(WaitState::Rearmed, $this->bench->waits->all()[0]->state);
    self::assertTrue($this->bench->run($id)->is_active());
  }

  /** The operator's decision is not used up by a try that never got to the run. */
  public function test_a_re_armed_wake_that_does_not_reach_the_run_is_tried_again(): void {
    $id = $this->release();
    $this->bench->hooks['sending'] = static fn () => throw new \RuntimeException('timed out after sending');
    $this->bench->work();
    $this->bench->rearm();
    $this->bench->hooks['dispatching'] = static fn () => throw new \RuntimeException('no connection');

    self::assertInstanceOf(WakeNotAnswered::class, $this->bench->work()[0]);

    $this->bench->later(2);
    self::assertSame([], $this->bench->work());
    $this->assert_did(['ask', 'send(right)', 'send(right)', 'tell']);
    $this->assert_over($id);
  }

  public function test_of_two_copies_of_a_re_armed_wake_one_goes_on(): void {
    $id = $this->release();
    $this->bench->hooks['sending'] = static fn () => throw new \RuntimeException('timed out after sending');
    $this->bench->work();
    $this->bench->rearm();
    $first = $this->worker('e1', 'dispatching');
    $second = $this->worker('e1', 'sending');

    self::assertInstanceOf(RunInterrupted::class, self::thrown(static fn () => $first->resume()), 'it cannot know that the other one lives');
    $second->resume();

    $this->assert_did(['ask', 'send(right)', 'send(right)', 'tell']);
    $this->assert_over($id);
  }

  /**
   * A process that dies leaves the wait settled. Whether the next phase had
   * begun decides if the retry of that wake may go on by itself.
   */
  #[TestWith([false])]
  #[TestWith([true])]
  public function test_a_process_that_died_behind_the_wait(bool $in_the_next_phase): void {
    $id = $this->release();
    $this->bench->handler = MortalReporting::class;
    MortalReporting::$dies_in = $in_the_next_phase ? 'phase' : 'between';
    [$wake] = array_values(array_filter($this->bench->wakeups->pending(), static fn ($i) => str_contains($i->key, 'event:')));
    try {
      $this->bench->service()->wake($wake);
      self::fail('expected it to die');
    } catch (RunInterrupted) {
    }
    // A dead process marks nothing.
    $wait = $this->bench->waits->all()[0];
    $this->bench->waits->restore([$wait->id => [$wait->in_state(WaitState::Settled), $wait->encode_on()]]);
    $this->bench->handler = WaitingReporting::class;

    $errors = $this->bench->work();

    if (!$in_the_next_phase) {
      self::assertSame([], $errors);
      $this->assert_did(['ask', 'send(right)', 'tell']);
      $this->assert_over($id);
      return;
    }
    self::assertInstanceOf(RunInterrupted::class, $errors[0]);
    self::assertStringContainsString('Re-arm', $errors[0]->getMessage());
    $this->assert_did(['ask']);
    $this->bench->rearm();
    $this->bench->work();
    $this->assert_did(['ask', 'send(right)', 'tell'], 'the operator re-armed it');
    $this->assert_over($id);
  }

  /** A pass stores the run only when it ends, so a dead one still stands at the step behind the wait, however far it got. */
  public function test_a_process_that_died_further_on_is_noticed_too(): void {
    $this->bench->handler = NobodyToSendTo::class;
    $id = $this->release();
    [$wake] = array_values(array_filter($this->bench->wakeups->pending(), static fn ($i) => str_contains($i->key, 'event:')));
    $this->bench->hooks['told'] = static fn () => throw new \RuntimeException('killed');
    self::assertInstanceOf(RunInterrupted::class, self::thrown(fn () => $this->bench->service()->wake($wake)));
    $wait = $this->bench->waits->all()[0];
    $this->bench->waits->restore([$wait->id => [$wait->in_state(WaitState::Settled), $wait->encode_on()]]);

    [$error] = $this->bench->work();

    self::assertInstanceOf(RunInterrupted::class, $error);
    $this->assert_did(['ask', 'tell'], 'told once');
    self::assertTrue($this->bench->run($id)->is_active());
  }

  /** A worker of its own that runs the wake of event $event_id and stops when the bench reaches $at. */
  private function worker(string $event_id, string $at): \Fiber {
    [$intent] = array_values(array_filter($this->bench->wakeups->pending(), static fn ($i) => str_ends_with($i->key, ":event:$event_id")));
    $worker = new \Fiber(function () use ($intent): void {
      $this->bench->service()->wake($intent);
    });
    $this->bench->hooks[$at] = static fn () => \Fiber::suspend();
    $worker->start();
    self::assertTrue($worker->isSuspended(), "$event_id did not get to '$at'");
    return $worker;
  }

  /**
   * The first wake is held where it asks, or before it reaches the handler.
   * The second ends the wait and is held before the next phase has a work
   * item, or while it sends. Then the first goes on.
   */
  #[TestWith(['asking', 'sending'])]
  #[TestWith(['dispatching', 'sending'])]
  #[TestWith(['asking', 'generating'])]
  #[TestWith(['dispatching', 'generating'])]
  public function test_of_two_wakes_at_once_one_goes_on(string $first_held_at, string $second_held_at): void {
    $id = $this->release();
    $this->bench->arrives(new FieldChanged(5), 'e2');
    $this->bench->arrives(new FieldChanged(5), 'e3');
    $first = $this->worker('e1', $first_held_at);
    $second = $this->worker('e2', $second_held_at);
    $so_far = $this->bench->effects();

    $first->resume();
    self::assertTrue($first->isTerminated());
    $commands = count($this->bench->traces);
    [$third] = array_values(array_filter($this->bench->wakeups->pending(), static fn ($i) => str_ends_with($i->key, ':event:e3')));
    $this->bench->service()->wake($third);
    $this->assert_did($so_far, 'neither a wake that was under way nor a later one goes on');
    self::assertCount($commands, $this->bench->traces, 'the later one does not even send its command');

    $second->resume();
    $this->assert_did(['ask', 'send(right)', 'tell']);
    $this->assert_over($id);
  }

  /** The queue handed one wake to two workers. The one that loses must leave the wait to the one that runs the run on. */
  public function test_the_same_wake_twice_at_once_loses_nothing(): void {
    $id = $this->release();
    $first = $this->worker('e1', 'asking');
    $second = $this->worker('e1', 'sending');

    $first->resume();
    self::assertTrue($first->isTerminated());
    self::assertCount(1, $this->bench->waits->all(), 'the other one is still behind this wait');
    $error = self::thrown(static fn () => $second->throw(new \RuntimeException('timed out after sending')));

    self::assertInstanceOf(RunInterrupted::class, $error, 'so its failure still reaches the operator');
    self::assertTrue($this->bench->run($id)->is_active());
    self::assertSame(WaitState::Interrupted, $this->bench->waits->all()[0]->state);
  }

  /** Both asked while the wait was open. By the time the first one's question fails, the run is the other's. */
  #[TestWith([true])]
  #[TestWith([false])]
  public function test_a_broken_rule_in_the_wake_that_loses_changes_nothing(bool $winner_is_done): void {
    $id = $this->release();
    $this->bench->arrives(new FieldChanged(5), 'e2');
    $loser = $this->worker('e1', 'asking');
    $winner = $this->worker('e2', 'sending');
    if ($winner_is_done) {
      $winner->resume();
    }

    $loser->throw(new InvariantException('the report was already corrected'));

    self::assertFalse($this->bench->run($id)->is_failed());
    if (!$winner_is_done) {
      $winner->resume();
    }
    $this->assert_did(['ask', 'send(right)', 'tell']);
    $this->assert_over($id);
  }

  /**
   * The consumer's command is one transaction, so what fails behind the wait
   * undoes the end of the wait too. The run waits again, but what the phase
   * did outside the database is done: no try by itself.
   */
  public function test_a_failure_that_rolls_the_whole_wake_back_is_not_repeated_either(): void {
    $this->bench->handler = TransactionalReporting::class;
    $id = $this->release();
    $this->bench->hooks['sending'] = static fn () => throw new \RuntimeException('timed out after sending');

    [$error] = $this->bench->work();

    self::assertInstanceOf(RunInterrupted::class, $error);
    $this->bench->later(3600);
    $this->bench->work();
    $this->assert_did(['ask', 'send(right)']);
    $this->assert_waits($id, 0, 2);

    $this->bench->rearm();
    self::assertSame([], $this->bench->work());
    $this->assert_did(['ask', 'send(right)', 'send(right)', 'tell']);
    $this->assert_over($id);
  }

  /** The process died after the run had parked at its second wait and before the first was cleared away. */
  public function test_a_run_that_waits_again_is_not_run_on_by_the_wake_of_its_first_wait(): void {
    $this->bench->handler = TwiceWaitingReporting::class;
    $id = $this->release();
    $first = $this->bench->waits->open_wait_of($id);
    [$wake] = array_values(array_filter($this->bench->wakeups->pending(), static fn ($i) => str_ends_with($i->key, ':event:e1')));
    $this->bench->service()->wake($wake);
    $second = $this->bench->waits->open_wait_of($id);
    $this->bench->waits->restore([
      $second->id => [$second, $second->encode_on()],
      $first->id => [$first->in_state(WaitState::Settled, $wake->key), $first->encode_on()],
    ]);

    $this->bench->service()->wake($wake);

    self::assertEquals([$second], $this->bench->waits->all());
    $this->assert_did(['ask', 'send(right)']);
  }

  /** The process died after the run had ended and before its wait was cleared away. */
  public function test_a_run_that_ended_behind_its_wait_is_not_run_again(): void {
    $id = $this->release();
    [$wake] = array_values(array_filter($this->bench->wakeups->pending(), static fn ($i) => str_ends_with($i->key, ':event:e1')));
    $wait = $this->bench->waits->open_wait_of($id);
    $this->bench->waits->restore([$wait->id => [$wait->in_state(WaitState::Settled, $wake->key), $wait->encode_on()]]);
    $run = new BehaviourWorkflow($id, 1, 'request', [new CorrectionConfig()], [], 0, 3, is_failed: true);
    $this->bench->runs->rows[$id] = serialize($run);

    $this->bench->service()->wake($wake);

    $this->assert_did(['ask']);
    self::assertSame([], $this->bench->waits->all());
  }

  public function test_an_ordinary_dispatch_takes_over_an_interrupted_run(): void {
    $id = $this->release();
    $this->bench->hooks['sending'] = static fn () => throw new \RuntimeException('timed out');
    $this->bench->work();

    (new ContinueReport($id))->send();
    $this->assert_over($id);

    $this->bench->service()->wake(array_values($this->bench->for_operator)[0]);
    $this->assert_did(['ask', 'send(right)', 'send(right)', 'tell'], 'the old wake has nothing left to do');
  }

  // ── Refusals ─────────────────────────────────────────────────────────────

  /** @return iterable<string, array{\Closure(WaitBench): void, string}> */
  public static function hosts_that_cannot_wait(): iterable {
    yield 'nowhere to keep a wait' => [static function (WaitBench $b): void {
      HostDefaults::reset_for_tests();
    }, 'nowhere to keep it'];
    yield 'a scheduler that forgets events' => [static function (WaitBench $b): void {
      HostDefaults::provide(IWakeupScheduler::class, new InMemoryWakeupScheduler($b->boundary));
    }, 'does not store events'];
    yield 'a handler nobody subscribed' => [static function (WaitBench $b): void {
      $registry = new SubscriptionRegistry();
      $registry->add(new Subscriber('someone-else', 10, FieldChanged::class, static fn () => null));
      HostDefaults::provide(ISubscriptionRegistry::class, $registry);
    }, 'ddd.waiting_workflow'];
  }

  /** Before the invitation goes out, not after it. Behaviours that do not wait are not affected. */
  #[DataProvider('hosts_that_cannot_wait')]
  public function test_a_saga_that_waits_is_refused_before_its_first_phase(\Closure $cripple, string $mention): void {
    $cripple($this->bench);

    $id = $this->bench->start(new NoticeConfig());
    self::assertTrue($this->bench->run($id)->is_complete());
    try {
      $this->bench->start(new CorrectionConfig());
      self::fail('expected IncorrectUsage');
    } catch (IncorrectUsage $e) {
      self::assertStringContainsString($mention, $e->getMessage());
    }
    $this->assert_did(['notice:42:42']);
  }

  /** @return iterable<string, array{class-string<WaitingReporting>, string}> */
  public static function handlers_that_cannot_wait(): iterable {
    yield 'an event it does not declare' => [ForgetfulReporting::class, OrderPlaced::class];
    yield 'two items at one waiting phase' => [CrowdedReporting::class, 'one work item'];
  }

  #[DataProvider('handlers_that_cannot_wait')]
  public function test_a_wait_that_nothing_could_end_is_refused(string $handler, string $mention): void {
    $this->bench->handler = $handler;
    try {
      $this->bench->start(new CorrectionConfig());
      self::fail('expected IncorrectUsage');
    } catch (IncorrectUsage $e) {
      self::assertStringContainsString($mention, $e->getMessage());
    }
    self::assertSame([[], []], [$this->bench->waits->all(), $this->bench->scheduled()]);
    self::assertTrue($this->bench->run(1)->is_active());
  }

  /** A registry as a host fills it: an event whose plugin is not active gets no subscriber. */
  private function subscribed_to(string ...$events): void {
    $registry = new SubscriptionRegistry();
    foreach ($events as $event) {
      $registry->add(new Subscriber("acme/workflow-wait@$event", Subscriber::RESUME, $event, static fn () => null));
    }
    HostDefaults::provide(ISubscriptionRegistry::class, $registry);
  }

  /** The plugin that publishes the event is switched off. Without a time limit the run would wait forever, with one it ends. */
  public function test_a_wait_that_nothing_would_ever_end_is_refused(): void {
    $this->subscribed_to(FieldChanged::class, ReportSent::class);
    $this->bench->handler = ReportingOnAnotherPlugin::class;

    $error = self::thrown(fn () => $this->bench->start(new CorrectionConfig()));

    self::assertInstanceOf(IncorrectUsage::class, $error);
    self::assertStringContainsString(OtherPluginsEvent::class, $error->getMessage());
    self::assertSame([], $this->bench->waits->all());

    $this->bench->limit = WaitLimit::leave_after(3600);
    $id = $this->bench->start(new CorrectionConfig());
    $this->assert_waits($id, 0, 2);
  }

  /** What the handler also waits for elsewhere is not this saga's concern. */
  public function test_a_timer_needs_no_event_to_be_heard(): void {
    $this->subscribed_to(FieldChanged::class, ReportSent::class);
    $this->bench->handler = ReportingOnAnotherPlugin::class;

    $id = $this->bench->start(new ResendConfig(120));
    $this->bench->later(120);

    self::assertSame([], $this->bench->work());
    $this->assert_over($id);
  }

  /** A host cannot subscribe to an interface everywhere, and that does not depend on who is active. */
  public function test_an_event_named_by_its_interface_is_refused_where_that_is_not_heard(): void {
    $this->subscribed_to(FieldChanged::class, ReportSent::class);
    $this->bench->handler = ReportingOnAnInterface::class;

    self::assertInstanceOf(IncorrectUsage::class, self::thrown(fn () => $this->bench->start(new CorrectionConfig())));
    $this->assert_did([]);
  }

  /** The tag got lost in a deploy, or a plugin was switched off, while runs were waiting. Their time still comes. */
  public function test_a_run_that_waits_already_does_not_need_its_events_to_be_heard(): void {
    $this->bench->limit = WaitLimit::go_on_after(3600);
    $corrected = $this->bench->start(new CorrectionConfig());
    $timed = $this->bench->start(new ResendConfig(120));
    $this->subscribed_to();

    $this->bench->later(3600);

    self::assertSame([], $this->bench->work());
    $this->assert_over($corrected);
    $this->assert_over($timed);
  }

  /** An upgrade that cannot keep waits yet, or no longer hears the events, still finishes what the old release parked. */
  public function test_a_run_parked_by_an_older_release_needs_nothing_from_the_host(): void {
    $config = new ResendConfig();
    $waiting = BehaviourExecutionResult::builder($config, 1)(true, 'waiting', BehaviourExecutionStatus::waiting);
    $id = $this->bench->runs->seed(new BehaviourWorkflow(null, 91, 'request', [$config], [$waiting], 0, 1));
    $this->bench->items->save(new WorkItem(null, $id, 0, 1, '42', WorkItemStatus::waiting, 1));
    HostDefaults::reset_for_tests();

    $this->bench->fresh()->wake($id);

    self::assertTrue($this->bench->run($id)->is_complete());
  }

  /** @return iterable<string, array{class-string<WaitingReporting>, string}> */
  public static function deploys_that_strand_a_wait(): iterable {
    yield 'the phase no longer waits' => [ReworkedReporting::class, 'no longer a phase that waits'];
    yield 'the command drops the wake' => [CarelessReporting::class, 'must return a command that carries the wake'];
  }

  /** A bad deploy loses nothing: the wait is there for the next one. */
  #[DataProvider('deploys_that_strand_a_wait')]
  public function test_a_deploy_that_breaks_a_waiting_run_can_be_repaired(string $handler, string $mention): void {
    $id = $this->bench->start(new CorrectionConfig());
    $this->bench->email = 'right';
    $this->bench->handler = $handler;
    $wait = $this->bench->waits->all()[0];
    $stored = [$wait->id => [new ($wait::class)($wait->id, $id, $handler, 0, 2, $wait->on, false, null, $wait->opened_at), $wait->encode_on()]];
    $this->bench->waits->restore($stored);

    [$error] = $this->bench->work();
    self::assertInstanceOf(WakeNotAnswered::class, $error);
    self::assertStringContainsString($mention, $error->getMessage());

    $this->bench->waits->restore([$wait->id => [$wait, $wait->encode_on()]]);
    $this->bench->handler = WaitingReporting::class;
    $this->bench->later(2);
    $this->bench->work();
    $this->assert_over($id);
  }

  public function test_a_handler_that_is_gone_keeps_its_runs_waiting(): void {
    $id = $this->bench->start(new CorrectionConfig());
    $wait = $this->bench->waits->all()[0];
    $gone = new ($wait::class)($wait->id, $id, 'App\Removed', 0, 2, $wait->on, false, null, $wait->opened_at);
    $this->bench->waits->restore([$wait->id => [$gone, $wait->encode_on()]]);

    [$error] = $this->bench->work();

    self::assertInstanceOf(WakeNotAnswered::class, $error);
    self::assertStringContainsString('App\Removed', $error->getMessage());
  }

  // ── Subscriptions ────────────────────────────────────────────────────────

  public function test_handlers_share_one_subscriber_per_event(): void {
    $registry = new SubscriptionRegistry();
    HostDefaults::provide(ISubscriptionRegistry::class, $registry);
    $this->bench->service()->register($registry, WaitingReporting::class, ReworkedReporting::class);

    $subscribers = $registry->for(FieldChanged::class);
    self::assertSame(['acme/workflow-wait@' . FieldChanged::class], array_column($subscribers, 'id'));
    self::assertCount(1, $registry->for(ReportSent::class));

    $this->bench->start(new CorrectionConfig());
    ($subscribers[0]->handle)(new FieldChanged(5), 'e1');
    self::assertSame(['look', 'event:e1'], $this->bench->scheduled());
  }
}

/** Its waiting phase gives the answers it was told to, then waits. */
#[Honours(ReportingVocabulary::class)]
final class UnsureReporting extends WaitingReporting {
  /** @var list<Result> */
  public static array $answers = [];

  #[Behaviour]
  protected function correct(CorrectionConfig $config, WorkItem $item): Saga {
    return ForgetfulReporting::four_phases(
      static fn () => array_shift(self::$answers) ?? Result::await(new AwaitEvent(FieldChanged::class, ['learner_id' => 5]), WaitLimit::leave_after(3600)),
      $this->journal
    );
  }
}

/** Published by a plugin that is not active: no consumer owns it. */
final class OtherPluginsEvent extends IntegrationEvent {
  public function __construct(public readonly int $id = 1) {}
}

interface ChangesAProfile extends IIntegrationEvent {}

#[Awaits(OtherPluginsEvent::class)]
#[Honours(ReportingVocabulary::class)]
final class ReportingOnAnotherPlugin extends WaitingReporting {
  #[Behaviour]
  protected function correct(CorrectionConfig $config, WorkItem $item): Saga {
    return ForgetfulReporting::four_phases(fn () => Result::await(new AwaitEvent(OtherPluginsEvent::class), $this->bench->limit), $this->journal);
  }
}

#[Awaits(ChangesAProfile::class)]
#[Honours(ReportingVocabulary::class)]
final class ReportingOnAnInterface extends WaitingReporting {}

/** Its command is one transaction. */
#[Honours(ReportingVocabulary::class)]
final class TransactionalReporting extends WaitingReporting {
  public function handle(ICommand $command): mixed {
    return $this->bench->boundary->run(fn () => parent::handle($command));
  }
}

/** ask, wait, send, wait for the next correction. */
#[Honours(ReportingVocabulary::class)]
final class TwiceWaitingReporting extends WaitingReporting {
  #[Behaviour]
  protected function correct(CorrectionConfig $config, WorkItem $item): Saga {
    $done = function (string $what): \Closure {
      return function () use ($what): Result {
        $this->journal->add($what);
        return Result::completed();
      };
    };
    $still = static fn () => Result::await(new AwaitEvent(FieldChanged::class, ['learner_id' => 5]), WaitLimit::none());
    return Saga::sequence(
      $done('ask'),
      Saga::wait(fn () => $this->bench->email === 'right' ? Result::completed() : $still()),
      $done('send(right)'),
      Saga::wait($still),
    );
  }
}

/** Nobody to send to, so the step behind the wait has no work items at all. */
#[Honours(ReportingVocabulary::class)]
final class NobodyToSendTo extends WaitingReporting {
  protected function generate_work_items(BehaviourWorkflow $workflow, BaseBehaviourConfig $config): WorkItemList {
    return $workflow->get_current_phase() === 3 ? new WorkItemList([]) : parent::generate_work_items($workflow, $config);
  }

  protected function execute_with_ledger(BehaviourWorkflow $workflow, BaseBehaviourConfig $config, ?BehaviourExecutionResult $previous, WorkItemList $items): BehaviourExecutionResult {
    $result = parent::execute_with_ledger($workflow, $config, $previous, $items);
    if ($workflow->get_current_phase() === 4) {
      $this->bench->run_hook('told');
    }
    return $result;
  }
}

/** Dies behind the wait: before the next phase has a work item, or inside it. */
#[Honours(ReportingVocabulary::class)]
final class MortalReporting extends WaitingReporting {
  public static string $dies_in = 'phase';

  protected function generate_work_items(BehaviourWorkflow $workflow, BaseBehaviourConfig $config): WorkItemList {
    if ($workflow->get_current_phase() === 3 && self::$dies_in === 'between') {
      throw new \RuntimeException('killed');
    }
    return parent::generate_work_items($workflow, $config);
  }

  protected function execute_with_ledger(BehaviourWorkflow $workflow, BaseBehaviourConfig $config, ?BehaviourExecutionResult $previous, WorkItemList $items): BehaviourExecutionResult {
    if ($workflow->get_current_phase() === 3) {
      throw new \RuntimeException('killed');
    }
    return parent::execute_with_ledger($workflow, $config, $previous, $items);
  }
}
