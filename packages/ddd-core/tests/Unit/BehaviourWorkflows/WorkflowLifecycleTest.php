<?php

declare(strict_types=1);

namespace TangibleDDD\Core\Tests\Unit\BehaviourWorkflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TangibleDDD\Application\BehaviourWorkflows\Honours;
use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\AttributedReporting;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\CorrectionConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ForeignConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ImperativeReporting;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\Journal;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\JournaledItems;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\JournaledRuns;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\NoticeConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ReportingVocabulary;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ResendConfig;
use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionStatus;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItem;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemStatus;
use TangibleDDD\Runtime\HostDefaults;

require_once dirname(__DIR__) . '/Fixtures/Workflow/WorkflowFixtures.php';
require_once dirname(__DIR__) . '/Fixtures/Workflow/ReportingFixtures.php';

/** Overrides the retry rule with what it was in 0.9.5. */
#[Honours(ReportingVocabulary::class)]
final class HistoryCountingReporting extends AttributedReporting {
  protected function needs_rescheduling(BehaviourExecutionResult $result): bool {
    return $result->status === BehaviourExecutionStatus::failed && static::$max_retries > $result->get_count_retries();
  }
}

/** Overrides how an outcome reaches the item, without calling the parent. */
#[Honours(ReportingVocabulary::class)]
final class NotCountingReporting extends AttributedReporting {
  protected function apply_result_to_item(WorkItem $item, BehaviourExecutionResult $result): void {
    $item->status = $this->status_from_result($result);
  }
}

/**
 * The run lifecycle seen from outside: which effects, saves and schedules
 * happen, in what order, and what a fresh process does with the stored row.
 * Every handler in handlers() has the same phase bodies, so a new way of
 * dispatching them has to pass this file unchanged.
 */
final class WorkflowLifecycleTest extends TestCase {

  private Journal $journal;
  private JournaledRuns $runs;
  private JournaledItems $items;

  protected function setUp(): void {
    HostDefaults::reset_for_tests();
    BaseBehaviourConfig::reset_types_for_tests();
    foreach ([NoticeConfig::class, ResendConfig::class, CorrectionConfig::class, ForeignConfig::class] as $class) {
      BaseBehaviourConfig::register_type((new $class())->get_behaviour_type(), $class);
    }
    $this->journal = new Journal();
    $this->runs = new JournaledRuns($this->journal);
    $this->items = new JournaledItems();
  }

  protected function tearDown(): void {
    BaseBehaviourConfig::reset_types_for_tests();
    HostDefaults::reset_for_tests();
  }

  /** @return iterable<string, array{class-string}> */
  public static function handlers(): iterable {
    yield 'imperative' => [ImperativeReporting::class];
    yield 'attributed' => [AttributedReporting::class];
  }

  /** A handler as a new process would build it: only the stores survive. */
  private function fresh(string $handler): object {
    return $handler::on($this->runs, $this->items, $this->journal);
  }

  /** @param list<BaseBehaviourConfig> $configs */
  private static function run_of(array $configs, array $results = [], int $phase = 1): BehaviourWorkflow {
    return new BehaviourWorkflow(null, 7, 'request', $configs, $results, 0, $phase, meta: ['attempt_id' => 3]);
  }

  private static function command(): ICommand {
    return new class implements ICommand {
      public function send(): mixed { throw new \LogicException('handled directly'); }
    };
  }

  #[DataProvider('handlers')]
  public function test_the_first_run_executes_and_its_siblings_are_only_scheduled(string $handler): void {
    $reporting = $this->fresh($handler);
    $second = self::run_of([new NoticeConfig()]);
    $this->runs->save($second);
    $this->journal->lines = [];
    $reporting->answer = [self::run_of([new NoticeConfig()]), $second];

    $reporting->handle(self::command());

    self::assertSame(['save-run#2', 'notice:42:42', 'save-run#2', 'schedule#1+0'], $this->journal->lines);
  }

  #[DataProvider('handlers')]
  public function test_a_fact_start_saves_once_then_runs(string $handler): void {
    $reporting = $this->fresh($handler);
    $run = self::run_of([new NoticeConfig()]);

    $reporting->save_ignited($run);
    self::assertSame(['save-run#1'], $this->journal->lines);
    $reporting->start_ignited($run);

    self::assertSame(['save-run#1', 'notice:42:42', 'save-run#1'], $this->journal->lines);
    self::assertTrue($this->runs->get_by_id(1)->is_complete());
  }

  #[DataProvider('handlers')]
  public function test_a_timer_wait_is_scheduled_once_and_the_wake_resends_once(string $handler): void {
    $reporting = $this->fresh($handler);
    $reporting->answer = [self::run_of([new ResendConfig(120)])];
    $reporting->handle(self::command());

    $waiting = $this->runs->get_by_id(1);
    self::assertSame(['schedule#1+120'], $this->journal->only('schedule', 'resend'));
    self::assertSame([0, 1], [$waiting->get_current_idx(), $waiting->get_current_phase()], 'waiting does not advance');

    $this->fresh($handler)->redeliver(1);
    self::assertSame(['schedule#1+120'], $this->journal->only('schedule', 'resend'), 'a dispatch that is not a wake changes nothing');

    $this->fresh($handler)->wake(1);
    self::assertSame(['schedule#1+120', 'resend:phase2:after-phase1-completed'], $this->journal->only('schedule', 'resend'));
    self::assertTrue($this->runs->get_by_id(1)->is_complete());
  }

  #[DataProvider('handlers')]
  public function test_an_external_wait_primes_once_and_continues_in_the_next_phase(string $handler): void {
    $reporting = $this->fresh($handler);
    $reporting->answer = [self::run_of([new CorrectionConfig(), new NoticeConfig()])];
    $reporting->handle(self::command());

    self::assertSame(['ask', 'prime'], $this->journal->only('ask', 'prime', 'resend', 'tell', 'notice', 'schedule'));
    self::assertSame(2, $this->runs->get_by_id(1)->get_current_phase());

    $this->fresh($handler)->wake(1);

    self::assertSame(
      ['ask', 'prime', 'resend:phase3:after-phase2-completed', 'tell', 'notice:42:42'],
      $this->journal->only('ask', 'prime', 'resend', 'tell', 'notice', 'schedule'),
    );
    $done = $this->runs->get_by_id(1);
    self::assertTrue($done->is_complete());
    $latest = $done->get_behaviour_results()[0];
    self::assertSame([4, BehaviourExecutionStatus::completed], [$latest->phase, $latest->status]);
    self::assertSame([[], [], []], [$latest->history, $latest->batch_success, $latest->batch_error], 'a run keeps the latest result of a behaviour, not how it got there');
  }

  /** A row written by 0.9.6 or older still carries its history; it goes with the next result. */
  #[DataProvider('handlers')]
  public function test_a_stored_history_is_dropped_when_the_run_goes_on(string $handler): void {
    $config = new CorrectionConfig();
    $older = BehaviourExecutionResult::builder_batched($config, 1)(true, 'asked', BehaviourExecutionStatus::completed, ['42']);
    $reporting = $this->fresh($handler);
    $reporting->answer = [self::run_of([$config], [$older->follow_up(self::waiting($config, 2))], 3)];

    $reporting->handle(self::command());

    self::assertSame(['resend:phase3:after-phase2-waiting', 'tell'], $this->journal->only('ask', 'resend', 'tell'));
    self::assertSame([], $this->runs->get_by_id(1)->get_behaviour_results()[0]->history);
  }

  /** An item released again and again, because what it waits for has not happened, has not failed yet. */
  #[DataProvider('handlers')]
  public function test_an_item_that_keeps_waiting_uses_up_no_try(string $handler): void {
    $this->start($handler, [new CorrectionConfig()]);
    for ($i = 0; $i < 4; $i++) {
      $run = $this->runs->get_by_id(1);
      $item = $this->items->get_for_step(1, 0, 2)[0];
      self::assertSame([2, WorkItemStatus::waiting, 0], [$run->get_current_phase(), $item->status, $item->attempts]);
      $this->runs->rows[1] = serialize(new BehaviourWorkflow(1, 7, 'request', [new CorrectionConfig()], [], 0, 2)); // as if it had never been asked
      $this->fresh($handler)->wake(1);
    }
  }

  /** 0.9.5 gave a run up after one real try per item, so its items look as if they had some left. */
  #[DataProvider('handlers')]
  public function test_a_run_that_has_failed_is_not_tried_again_by_a_late_dispatch(string $handler): void {
    $this->start($handler, [new NoticeConfig()], failing: ['42']);
    $run = $this->runs->get_by_id(1);
    $run->fail();
    $this->runs->save($run);
    $item = $this->items->get_for_step(1, 0, 1)[0];
    $item->status = WorkItemStatus::failed;
    $this->items->save($item);
    $this->journal->lines = [];

    $this->deliver($handler, 1);

    self::assertSame([], $this->journal->only('notice', 'schedule'));
    self::assertSame([WorkItemStatus::failed, 1], [$this->items->get_for_step(1, 0, 1)[0]->status, $this->items->get_for_step(1, 0, 1)[0]->attempts]);
  }

  /** @return iterable<string, array{class-string}> */
  public static function handlers_with_retry_rules_of_their_own(): iterable {
    yield 'counts in the history, as 0.9.5 did' => [HistoryCountingReporting::class];
    yield 'marks items itself and counts nothing' => [NotCountingReporting::class];
  }

  /** Whatever a subclass overrides, an item that keeps failing must not be repeated for ever. */
  #[DataProvider('handlers_with_retry_rules_of_their_own')]
  public function test_a_handler_with_retry_rules_of_its_own_still_ends(string $handler): void {
    $this->start($handler, [new NoticeConfig()], failing: ['42']);
    for ($i = 0; $i < 10 && $this->runs->get_by_id(1)->is_active(); $i++) {
      $this->deliver($handler, 1, failing: ['42']);
    }

    self::assertCount(3, $this->journal->only('notice'));
    self::assertCount(2, $this->journal->only('schedule'), 'and nothing is scheduled that has nothing to do');
    self::assertTrue($this->runs->get_by_id(1)->is_failed());
  }

  /** The tries are counted on the item itself, so they hold whatever the run's row says. */
  #[DataProvider('handlers')]
  public function test_the_tries_of_an_item_are_counted_on_the_item(string $handler): void {
    $this->start($handler, [new NoticeConfig(['a', 'b'])], failing: ['a', 'b']);
    $item = $this->items->get_for_step(1, 0, 1)[0];
    $item->attempts = 2;
    $this->items->save($item);

    $this->deliver($handler, 1, failing: ['a', 'b']);
    self::assertTrue($this->runs->get_by_id(1)->is_active(), 'b has a try left');
    $this->deliver($handler, 1, failing: ['a', 'b']);

    self::assertSame(['notice:a:a', 'notice:b:b', 'notice:a:a', 'notice:b:b', 'notice:b:b'], $this->journal->only('notice'));
    self::assertTrue($this->runs->get_by_id(1)->is_failed());
  }

  /**
   * Until 2026 a consumer's own engine advanced the phase on a waiting
   * result and kept no work items, so its waiting rows rest one phase later
   * than ours. They have to resume as they are.
   */
  #[DataProvider('handlers')]
  public function test_a_row_that_rests_one_phase_past_its_wait_resumes_without_waiting_again(string $handler): void {
    $resend = new ResendConfig();
    $correction = new CorrectionConfig();
    $this->runs->seed(self::run_of([$resend], [self::waiting($resend, 1)], 2));
    $this->runs->seed(self::run_of([$correction], [self::waiting($correction, 2)], 3));

    $this->fresh($handler)->wake(1);
    $this->fresh($handler)->wake(2);

    self::assertSame(
      ['resend:phase2:after-phase1-waiting', 'resend:phase3:after-phase2-waiting', 'tell'],
      $this->journal->only('ask', 'prime', 'resend', 'tell', 'schedule'),
    );
    self::assertTrue($this->runs->get_by_id(1)->is_complete());
    self::assertTrue($this->runs->get_by_id(2)->is_complete());
  }

  /** Such a row has no waiting item to hold it back: any dispatch is a wake. */
  #[DataProvider('handlers')]
  public function test_a_row_that_rests_past_its_wait_runs_on_any_dispatch(string $handler): void {
    $resend = new ResendConfig();
    $this->runs->seed(self::run_of([$resend], [self::waiting($resend, 1)], 2));

    $this->fresh($handler)->redeliver(1);

    self::assertSame(['resend:phase2:after-phase1-waiting'], $this->journal->only('resend', 'schedule'));
  }

  #[DataProvider('handlers')]
  public function test_a_partial_failure_forks_only_the_failed_item_from_phase_one_of_index_zero(string $handler): void {
    $reporting = $this->fresh($handler);
    $reporting->failing = ['b'];
    $reporting->answer = [self::run_of([new ResendConfig(), new NoticeConfig(['a', 'b'])])];
    $reporting->handle(self::command());
    $next = $this->fresh($handler);
    $next->failing = ['b'];
    $next->wake(1);

    self::assertSame(['schedule#1+120', 'schedule#2+30'], $this->journal->only('schedule'));
    $child = $this->runs->get_by_id(2);
    self::assertSame(1, $child->get_root_workflow_id());
    self::assertSame(['attempt_id' => 3], $child->get_all_meta());
    self::assertCount(1, $child->get_behaviour_configs());
    self::assertSame([0, 1], [$child->get_current_idx(), $child->get_current_phase()]);
    $moved = $this->items->get_for_step(2, 0, 1);
    self::assertCount(1, $moved);
    self::assertSame(['b', 0, ['seed' => 'b']], [$moved[0]->item_key, $moved[0]->attempts, $moved[0]->payload]);

    $this->fresh($handler)->redeliver(2);
    self::assertSame(['notice:a:a', 'notice:b:b', 'notice:b:b'], $this->journal->only('notice'));
    self::assertTrue($this->runs->get_by_id(2)->is_complete());
  }

  #[DataProvider('handlers')]
  public function test_a_failed_step_is_scheduled_again_and_never_advances(string $handler): void {
    $reporting = $this->fresh($handler);
    $reporting->failing = ['42'];
    $reporting->answer = [self::run_of([new NoticeConfig()])];

    $reporting->handle(self::command());

    $run = $this->runs->get_by_id(1);
    self::assertSame(['save-run#1', 'notice:42:42', 'save-run#1', 'schedule#1+5'], $this->journal->lines);
    self::assertSame([0, 1, true], [$run->get_current_idx(), $run->get_current_phase(), $run->is_active()]);
  }

  #[DataProvider('handlers')]
  public function test_the_scheduled_retry_runs_the_failed_item_again(string $handler): void {
    $this->start($handler, [new NoticeConfig()], failing: ['42']);
    $scheduled = $this->items->get_for_step(1, 0, 1)[0];
    self::assertSame([WorkItemStatus::pending, 1, 'failed'], [$scheduled->status, $scheduled->attempts, $scheduled->last_error], 'due again, with what went wrong');

    $this->deliver($handler, 1);

    self::assertSame(['notice:42:42', 'notice:42:42'], $this->journal->only('notice'), 'same item, same payload');
    $item = $this->items->get_for_step(1, 0, 1)[0];
    self::assertSame([WorkItemStatus::done, 2, null], [$item->status, $item->attempts, $item->last_error]);
    self::assertTrue($this->runs->get_by_id(1)->is_complete());
  }

  #[DataProvider('handlers')]
  public function test_an_item_that_keeps_failing_runs_max_retries_times_and_fails_the_run(string $handler): void {
    $this->start($handler, [new NoticeConfig()], failing: ['42']);
    $this->deliver($handler, 1, failing: ['42']);
    self::assertTrue($this->runs->get_by_id(1)->is_active());
    $this->deliver($handler, 1, failing: ['42']);

    self::assertSame(3, $handler::$max_retries);
    self::assertCount(3, $this->journal->only('notice'));
    self::assertSame(['schedule#1+5', 'schedule#1+5'], $this->journal->only('schedule'));
    $item = $this->items->get_for_step(1, 0, 1)[0];
    self::assertSame([WorkItemStatus::failed, 3, 'failed'], [$item->status, $item->attempts, $item->last_error]);
    self::assertTrue($this->runs->get_by_id(1)->is_failed());
  }

  #[DataProvider('handlers')]
  public function test_a_step_whose_items_all_failed_runs_them_all_again(string $handler): void {
    $this->start($handler, [new NoticeConfig(['a', 'b'])], failing: ['a', 'b']);
    $this->deliver($handler, 1);

    self::assertSame(['notice:a:a', 'notice:b:b', 'notice:a:a', 'notice:b:b'], $this->journal->only('notice'));
    self::assertTrue($this->runs->get_by_id(1)->is_complete());
  }

  /** A child cannot fork again, so it retries with its finished items beside the failed one. */
  #[DataProvider('handlers')]
  public function test_a_retry_leaves_the_items_that_did_not_fail_alone(string $handler): void {
    $this->start($handler, [new NoticeConfig(['a', 'b', 'c'])], failing: ['b', 'c']);
    $this->deliver($handler, 2, failing: ['c']);
    $this->journal->lines = [];

    $this->deliver($handler, 2);

    self::assertSame(['notice:c:c'], $this->journal->only('notice'));
    self::assertTrue($this->runs->get_by_id(2)->is_complete());
  }

  #[DataProvider('handlers')]
  public function test_a_forked_item_gets_every_try_of_its_new_run(string $handler): void {
    $this->start($handler, [new NoticeConfig(['a', 'b'])], failing: ['b']);
    for ($i = 0; $i < 3; $i++) {
      self::assertTrue($this->runs->get_by_id(2)->is_active());
      $this->deliver($handler, 2, failing: ['b']);
    }

    self::assertSame(['notice:b:b', 'notice:b:b', 'notice:b:b', 'notice:b:b'], $this->journal->only('notice:b'), 'one in the parent, three in the child');
    self::assertTrue($this->runs->get_by_id(2)->is_failed());
  }

  #[DataProvider('handlers')]
  public function test_a_later_phase_does_not_pay_for_the_failures_of_an_earlier_one(string $handler): void {
    $this->start($handler, [new CorrectionConfig()], failing: ['ask']);
    $this->deliver($handler, 1, failing: ['ask']);
    $this->deliver($handler, 1);
    $resending = $this->fresh($handler);
    $resending->failing = ['resend'];
    $resending->wake(1);
    self::assertTrue($this->runs->get_by_id(1)->is_active(), 'the first failure of phase 3');

    $this->deliver($handler, 1);

    self::assertCount(3, $this->journal->only('ask'));
    self::assertCount(2, $this->journal->only('resend'));
    self::assertTrue($this->runs->get_by_id(1)->is_complete());
  }

  /** Stopping for the time limit is no failure, and it buys no extra tries. */
  #[DataProvider('handlers')]
  public function test_an_item_that_uses_up_the_time_limit_still_runs_out_of_tries(string $handler): void {
    $this->start($handler, [new NoticeConfig()], failing: ['42'], out_of_time: true);
    for ($i = 0; $i < 12 && $this->runs->get_by_id(1)->is_active(); $i++) {
      $this->deliver($handler, 1, failing: ['42'], out_of_time: true);
    }

    self::assertCount(3, $this->journal->only('notice'));
    self::assertTrue($this->runs->get_by_id(1)->is_failed());
  }

  #[DataProvider('handlers')]
  public function test_a_handler_without_retries_runs_a_failed_item_once(string $handler): void {
    $default = $handler::$max_retries;
    $handler::$max_retries = 0;
    try {
      $this->start($handler, [new NoticeConfig()], failing: ['42']);
    } finally {
      $handler::$max_retries = $default;
    }

    self::assertCount(1, $this->journal->only('notice'));
    self::assertSame([], $this->journal->only('schedule'));
    self::assertSame(WorkItemStatus::failed, $this->items->get_for_step(1, 0, 1)[0]->status);
    self::assertTrue($this->runs->get_by_id(1)->is_failed());
  }

  /** @param list<BaseBehaviourConfig> $configs */
  private function start(string $handler, array $configs, array $failing = [], bool $out_of_time = false): void {
    $reporting = $this->fresh($handler);
    $reporting->failing = $failing;
    $reporting->out_of_time = $out_of_time;
    $reporting->answer = [self::run_of($configs)];
    $reporting->handle(self::command());
  }

  /** What a scheduled retry does: a new process dispatches the run and releases nothing itself. */
  private function deliver(string $handler, int $id, array $failing = [], bool $out_of_time = false): void {
    $reporting = $this->fresh($handler);
    $reporting->failing = $failing;
    $reporting->out_of_time = $out_of_time;
    $reporting->redeliver($id);
  }

  private static function waiting(BaseBehaviourConfig $config, int $phase): BehaviourExecutionResult {
    return BehaviourExecutionResult::builder($config, $phase)(true, 'waiting', BehaviourExecutionStatus::waiting);
  }
}
