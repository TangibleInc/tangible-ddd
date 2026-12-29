<?php

declare(strict_types=1);

namespace TangibleDDD\Core\Tests\Unit\BehaviourWorkflows;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TangibleDDD\Application\BehaviourWorkflows\AttributedWorkflowHandler;
use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Core\Tests\Unit\Fixtures\RecordingLogger;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\AttributedReporting;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\BriefReporting;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ContractReporting;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\CorrectionConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\DispatchingReporting;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ForeignConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ForeignReporting;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ImpostorConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\Journal;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\JournaledItems;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\JournaledRuns;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\NoticeConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ResendConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ShortenedReporting;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ThrowingReporting;
use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\Exceptions\InvariantException;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionStatus;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItem;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemStatus;
use TangibleDDD\IncorrectUsage;
use TangibleDDD\Runtime\HostDefaults;
use TangibleDDD\Runtime\Ids\DeterministicCommandId;

require_once dirname(__DIR__) . '/Fixtures/Workflow/WorkflowFixtures.php';
require_once dirname(__DIR__) . '/Fixtures/Workflow/ReportingFixtures.php';
require_once dirname(__DIR__) . '/Fixtures/Workflow/WaitFixtures.php';

/**
 * What an attributed handler refuses, and that it refuses before the first
 * save, schedule or effect. What it does with a good run is WorkflowLifecycleTest.
 */
final class AttributedWorkflowHandlerTest extends TestCase {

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

  /**
   * @template T of AttributedWorkflowHandler
   * @param class-string<T> $handler
   * @return T
   */
  private function fresh(string $handler = AttributedReporting::class): AttributedWorkflowHandler {
    return $handler::on($this->runs, $this->items, $this->journal);
  }

  private static function run_of(BaseBehaviourConfig ...$configs): BehaviourWorkflow {
    return new BehaviourWorkflow(null, 7, 'request', $configs);
  }

  private static function command(): ICommand {
    return new class implements ICommand {
      public function send(): mixed { throw new \LogicException('handled directly'); }
    };
  }

  /** @param class-string<\Throwable> $class */
  private static function assert_throws(string $class, callable $work): void {
    try {
      $work();
    } catch (\Throwable $e) {
      self::assertInstanceOf($class, $e, $e->getMessage());
      return;
    }
    self::fail("expected $class");
  }

  public function test_a_foreign_behaviour_behind_a_valid_one_stops_a_new_run_before_anything_happens(): void {
    $reporting = $this->fresh();
    $reporting->answer = [self::run_of(new NoticeConfig(), new ForeignConfig())];

    self::assert_throws(InvariantException::class, static fn () => $reporting->handle(self::command()));

    self::assertSame([], $this->journal->lines);
    self::assertSame([], $this->items->rows);
  }

  public function test_an_invalid_sibling_stops_the_valid_first_run_too(): void {
    $reporting = $this->fresh();
    $reporting->answer = [self::run_of(new NoticeConfig()), self::run_of(new ForeignConfig())];

    self::assert_throws(InvariantException::class, static fn () => $reporting->handle(self::command()));

    self::assertSame([], $this->journal->lines);
  }

  public function test_a_fact_start_refuses_before_it_saves(): void {
    $reporting = $this->fresh();

    self::assert_throws(InvariantException::class, static fn () => $reporting->save_ignited(self::run_of(new NoticeConfig(), new ForeignConfig())));

    self::assertSame([], $this->journal->lines);
  }

  public function test_a_stored_run_it_cannot_honour_is_left_exactly_as_it_was(): void {
    $id = $this->runs->seed(self::run_of(new NoticeConfig(), new ForeignConfig()));
    $this->items->save(new WorkItem(null, $id, 0, 1, '42', WorkItemStatus::waiting));
    $before = [$this->runs->rows, $this->items->rows];

    self::assert_throws(InvariantException::class, fn () => $this->fresh()->redeliver($id));
    self::assert_throws(InvariantException::class, fn () => $this->fresh()->wake($id));
    self::assert_throws(InvariantException::class, fn () => $this->fresh()->start_ignited($this->runs->get_by_id($id)));

    self::assertSame($before, [$this->runs->rows, $this->items->rows], 'kept for repair, not marked failed');
    self::assertSame([], $this->journal->lines);
  }

  /** The registry is read on every run: a plugin that takes over a type later is caught. */
  public function test_a_type_taken_over_after_the_first_run_is_caught(): void {
    $reporting = $this->fresh();
    $reporting->answer = [self::run_of(new NoticeConfig())];
    $reporting->handle(self::command());
    $this->journal->lines = [];
    BaseBehaviourConfig::register_type('resend', ForeignConfig::class);

    $reporting->answer = [self::run_of(new NoticeConfig())];
    self::assert_throws(IncorrectUsage::class, static fn () => $reporting->handle(self::command()));

    self::assertSame([], $this->journal->lines);
  }

  #[TestWith([0])]
  #[TestWith([3])]
  public function test_a_stored_phase_the_saga_does_not_have_leaves_the_run_as_it_was(int $phase): void {
    $id = $this->runs->seed(new BehaviourWorkflow(null, 7, 'request', [new ResendConfig()], current_phase: $phase));
    $before = $this->runs->rows;

    self::assert_throws(InvariantException::class, fn () => $this->fresh()->redeliver($id));

    self::assertSame($before, $this->runs->rows);
    self::assertSame([], $this->items->rows);
    self::assertSame([], $this->journal->lines);
  }

  /** An ordinary behaviour has one phase; any other number would carry over into the saga behind it. */
  #[TestWith([2])]
  #[TestWith([3])]
  public function test_an_ordinary_behaviour_past_phase_one_leaves_the_run_as_it_was(int $phase): void {
    $id = $this->runs->seed(new BehaviourWorkflow(null, 7, 'request', [new NoticeConfig(), new ResendConfig()], current_phase: $phase));
    $before = $this->runs->rows;

    self::assert_throws(InvariantException::class, fn () => $this->fresh()->redeliver($id));

    self::assertSame([$before, [], []], [$this->runs->rows, $this->items->rows, $this->journal->lines]);
  }

  /** Only what is left to do has to be executable, so a behaviour can be retired behind the runs that passed it. */
  public function test_a_behaviour_the_run_is_past_does_not_have_to_be_declared(): void {
    $done = BehaviourExecutionResult::builder(new ForeignConfig())(true, 'done', BehaviourExecutionStatus::completed);
    $id = $this->runs->seed(new BehaviourWorkflow(null, 7, 'request', [new ForeignConfig(), new NoticeConfig()], [$done], current_idx: 1));

    $this->fresh()->redeliver($id);

    self::assertSame(['notice:42:42'], $this->journal->only('notice'));
    self::assertTrue($this->runs->get_by_id($id)->is_complete());
  }

  public function test_a_duplicate_wake_of_a_finished_run_does_nothing(): void {
    $done = BehaviourExecutionResult::builder(new ForeignConfig())(true, 'done', BehaviourExecutionStatus::completed);
    $id = $this->runs->seed(new BehaviourWorkflow(null, 7, 'request', [new ForeignConfig()], [$done], current_idx: 1, is_complete: true));

    $this->fresh()->redeliver($id);

    self::assertSame([], $this->journal->only('notice', 'schedule'));
  }

  public function test_a_run_without_behaviours_is_refused_before_it_is_saved(): void {
    $reporting = $this->fresh();
    $reporting->answer = [self::run_of()];

    self::assert_throws(InvariantException::class, static fn () => $reporting->handle(self::command()));
    self::assertSame([], $this->journal->lines);
  }

  /** The stored type is known, but the config is another class that writes the same type. */
  public function test_another_class_with_a_declared_type_is_refused(): void {
    $reporting = $this->fresh();
    $reporting->answer = [self::run_of(new ImpostorConfig())];

    self::assert_throws(InvariantException::class, static fn () => $reporting->handle(self::command()));
    self::assertSame([], $this->journal->lines);
  }

  /** AttributedWorkflowHandler's own private names are free for a consumer to use. */
  public function test_a_behaviour_method_may_be_called_contract(): void {
    $reporting = $this->fresh(ContractReporting::class);
    $reporting->answer = [self::run_of(new NoticeConfig())];

    $reporting->handle(self::command());

    self::assertSame(['notice:42:42'], $this->journal->only('notice'));
  }

  /** Each handler class has its own contract, also when both run in one process. */
  public function test_two_handlers_with_different_vocabularies_do_not_share_a_contract(): void {
    $this->fresh()->redeliver($this->runs->seed(self::run_of(new NoticeConfig())));

    $id = $this->runs->seed(self::run_of(new ForeignConfig()));
    $this->fresh(ForeignReporting::class)->redeliver($id);
    self::assertTrue($this->runs->get_by_id($id)->is_complete());
    self::assert_throws(InvariantException::class, fn () => $this->fresh(ForeignReporting::class)->redeliver($this->runs->seed(self::run_of(new NoticeConfig()))));
  }

  public function test_an_undeclared_subclass_runs_like_its_parent(): void {
    $double = new class($this->runs, $this->items) extends AttributedReporting {};
    $double->journal = $this->journal;
    $double->answer = [self::run_of(new NoticeConfig())];

    $double->handle(self::command());

    self::assertSame(['notice:42:42'], $this->journal->only('notice'));
  }

  /**
   * A sequence's length shows only when the run reaches it: what came before
   * has happened, and the run stops there without being marked failed.
   */
  public function test_a_saga_of_the_wrong_length_behind_another_behaviour_stops_the_run_there(): void {
    $id = $this->runs->seed(self::run_of(new NoticeConfig(), new ResendConfig()));

    self::assert_throws(IncorrectUsage::class, fn () => $this->fresh(ShortenedReporting::class)->redeliver($id));
    self::assertSame(['notice:42:42'], $this->journal->lines);
    self::assertTrue($this->runs->get_by_id($id)->is_active());

    $this->fresh()->redeliver($id);
    self::assertSame(['notice:42:42'], $this->journal->only('notice'), 'the ledger kept the notice from going out twice');
    self::assertSame(['schedule#1+120'], $this->journal->only('schedule'));
  }

  /** A bad deploy must not end the runs that were waiting for it. */
  public function test_a_saga_of_the_wrong_length_leaves_the_run_resumable(): void {
    $resend = new ResendConfig();
    $waiting = BehaviourExecutionResult::builder($resend, 1)(true, 'waiting', BehaviourExecutionStatus::waiting);
    $id = $this->runs->seed(new BehaviourWorkflow(null, 7, 'request', [$resend], [$waiting], current_phase: 2));
    $before = $this->runs->rows;

    self::assert_throws(IncorrectUsage::class, fn () => $this->fresh(ShortenedReporting::class)->redeliver($id));
    self::assertSame($before, $this->runs->rows);
    self::assertSame([], $this->journal->lines);

    $this->fresh()->redeliver($id);
    self::assertSame(['resend:phase2:after-phase1-waiting'], $this->journal->only('resend'));
    self::assertTrue($this->runs->get_by_id($id)->is_complete());
  }

  /** As in an imperative handler: a broken domain rule fails the run, anything else goes to the caller. */
  public function test_exceptions_from_a_behaviour_keep_their_meaning(): void {
    $log = new RecordingLogger();
    HostDefaults::provide(LoggerInterface::class, $log);
    $reporting = $this->fresh(ThrowingReporting::class);
    $reporting->throws = new InvariantException('one earning only');
    $reporting->answer = [self::run_of(new NoticeConfig())];
    $reporting->handle(self::command());
    self::assertTrue($this->runs->get_by_id(1)->is_failed());

    $reporting->throws = new \RuntimeException('connection lost');
    $reporting->answer = [self::run_of(new NoticeConfig())];
    self::assert_throws(\RuntimeException::class, static fn () => $reporting->handle(self::command()));
    self::assertTrue($this->runs->get_by_id(2)->is_active());
  }

  public function test_a_behaviour_may_answer_with_the_short_result(): void {
    $reporting = $this->fresh(BriefReporting::class);
    $reporting->failing = ['down'];
    $reporting->answer = [self::run_of(new NoticeConfig(['ok', 'skip', 'down']))];

    $reporting->handle(self::command());

    $items = $this->items->get_for_step(1, 0, 1);
    self::assertSame([WorkItemStatus::done, WorkItemStatus::skipped], [$items[0]->status, $items[1]->status]);
    self::assertTrue($this->runs->get_by_id(1)->is_complete());
    self::assertSame(['down'], $this->items->get_for_step(2, 0, 1)->item_keys(), 'the failed one was forked');
  }

  /** Only a phase marked with Saga::wait() can wait; the run stays as it was. */
  public function test_an_ordinary_behaviour_that_tries_to_wait_is_refused(): void {
    $id = $this->runs->seed(self::run_of(new NoticeConfig(['wait'])));
    $before = $this->runs->rows;

    self::assert_throws(IncorrectUsage::class, fn () => $this->fresh(BriefReporting::class)->redeliver($id));

    self::assertSame($before, $this->runs->rows);
    self::assertSame(WorkItemStatus::pending, $this->items->get_for_step($id, 0, 1)[0]->status);
  }

  public function test_a_behaviour_dispatches_under_its_work_items_command_id(): void {
    DeterministicCommandId::take();
    $reporting = $this->fresh(DispatchingReporting::class);
    $reporting->answer = [self::run_of(new NoticeConfig(['a', 'b']))];

    $reporting->handle(self::command());

    self::assertSame([
      DeterministicCommandId::for_item('', 1, 0, 1, 'a'),
      DeterministicCommandId::for_item('', 1, 0, 1, 'b'),
    ], $reporting->ids);
  }
}
