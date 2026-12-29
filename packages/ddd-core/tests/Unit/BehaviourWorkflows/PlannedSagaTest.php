<?php

declare(strict_types=1);

namespace TangibleDDD\Core\Tests\Unit\BehaviourWorkflows;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TangibleDDD\Application\BehaviourWorkflows\AttributedWorkflowHandler;
use TangibleDDD\Application\BehaviourWorkflows\Behaviour;
use TangibleDDD\Application\BehaviourWorkflows\BehaviourContract;
use TangibleDDD\Application\BehaviourWorkflows\Honours;
use TangibleDDD\Application\BehaviourWorkflows\Saga;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\Journal;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\JournaledItems;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\JournaledRuns;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ReportingSteps;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\CorrectionConfig;
use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\Exceptions\InvariantException;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BatchableBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult as Result;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionStatus as Status;
use TangibleDDD\Domain\ValueObjects\Behaviours\IPlannedSagaBehaviour;
use TangibleDDD\Domain\ValueObjects\Behaviours\SagaPlan;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItem;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemList;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemStatus;
use TangibleDDD\IncorrectUsage;
use TangibleDDD\Infra\Persistence\Shared\WorkflowJson;
use TangibleDDD\Runtime\HostDefaults;

require_once dirname(__DIR__) . '/Fixtures/Workflow/ReportingFixtures.php';

final class PlannedCorrection extends BatchableBehaviourConfig implements IPlannedSagaBehaviour {
  public const OLD = ['await', 'send'];
  public const NEW = ['await', 'review', 'send'];

  public function __construct(private readonly SagaPlan $saga_plan, array $batch = []) {
    parent::__construct($batch);
  }

  public function get_default_batch_size(): int { return 10; }
  public function clone_with_batch(array $batch): static { return new static($this->saga_plan, $batch); }
  public function saga_plan(): SagaPlan { return $this->saga_plan; }
  public function no_phases(): int { return count($this->saga_plan->names); }
  public function get_behaviour_type(): string { return 'planned'; }

  protected static function from_json_instance(\stdClass|array $rendered_data, ...$params): static {
    return new static(SagaPlan::restore($rendered_data, self::OLD), ((array) $rendered_data)['batch'] ?? []);
  }
}

final class PlannedVocabulary {
  public const TYPES = [['planned', PlannedCorrection::class]];
}

#[Honours(PlannedVocabulary::class)]
class InitialReporting extends AttributedWorkflowHandler {
  use ReportingSteps;

  public function fork_failed(BehaviourWorkflow $parent, WorkItem $failed): void {
    $this->fork_workflow($parent, $parent->get_current(), new WorkItemList([$failed]));
  }

  #[Behaviour(plans: [PlannedCorrection::OLD])]
  protected function correct(PlannedCorrection $config, WorkItem $item, ?Result $previous): Saga {
    return Saga::named(
      await: fn() => $this->wait($config, $item, $previous),
      send: fn() => $this->record('send-v1', $config, $item),
    );
  }

  protected function wait(PlannedCorrection $config, WorkItem $item, ?Result $previous): Result {
    $status = $previous?->status === Status::waiting ? Status::completed : Status::waiting;
    return $this->done($config, $item, $status);
  }

  protected function record(string $event, PlannedCorrection $config, WorkItem $item): Result {
    $this->journal->add($event);
    return $this->done($config, $item, Status::completed);
  }
}

final class RevisedReporting extends InitialReporting {
  #[Behaviour(plans: [PlannedCorrection::OLD, PlannedCorrection::NEW])]
  protected function correct(PlannedCorrection $config, WorkItem $item, ?Result $previous): Saga {
    // Deliberately different from either stored order.
    return Saga::named(
      send: fn() => $this->record('send-v2', $config, $item),
      await: fn() => $this->wait($config, $item, $previous),
      review: fn() => $this->record('review', $config, $item),
    );
  }
}

final class UndeclaredReporting extends InitialReporting {
  #[Behaviour]
  protected function correct(PlannedCorrection $config, WorkItem $item, ?Result $previous): Saga {
    throw new \RuntimeException();
  }
}

final class PlannedSagaTest extends TestCase {

  private Journal $log;
  private JournaledRuns $runs;
  private JournaledItems $items;

  protected function setUp(): void {
    HostDefaults::reset_for_tests();
    BaseBehaviourConfig::reset_types_for_tests();
    BaseBehaviourConfig::register_type('planned', PlannedCorrection::class);
    $this->log = new Journal();
    $this->runs = new JournaledRuns($this->log);
    $this->items = new JournaledItems();
  }

  protected function tearDown(): void {
    BaseBehaviourConfig::reset_types_for_tests();
    HostDefaults::reset_for_tests();
  }

  private function run_with(array ...$plans): BehaviourWorkflow {
    $configs = array_map(fn($names) => new PlannedCorrection(new SagaPlan($names)), $plans);
    $json = WorkflowJson::encode_configs($configs);
    self::assertSame($plans, array_column(json_decode($json, true), 'saga_plan'));
    return new BehaviourWorkflow(null, 7, 'request', WorkflowJson::configs(1, $json));
  }

  public function test_deploy_preserves_waiting_and_unstarted_orders_but_uses_current_code(): void {
    $run = $this->run_with(PlannedCorrection::OLD, PlannedCorrection::OLD);
    $first = InitialReporting::on($this->runs, $this->items, $this->log);
    $first->save_ignited($run);
    $first->start_ignited($run);
    $next = RevisedReporting::on($this->runs, $this->items, $this->log);
    $next->wake(1);
    self::assertSame(1, $this->runs->get_by_id(1)->get_current_idx());
    $next->wake(1);
    self::assertTrue($this->runs->get_by_id(1)->is_complete());
    self::assertSame(['send-v2', 'send-v2'], $this->log->only('send', 'review'));

    $fresh = $this->run_with(PlannedCorrection::NEW);
    $next->save_ignited($fresh);
    $next->start_ignited($fresh);
    $before = [$this->runs->rows, $this->items->rows, $this->log->lines];
    try {
      $first->wake(2);
      self::fail('An old worker released a new plan');
    } catch(InvariantException $e) {
      self::assertSame($before, [$this->runs->rows, $this->items->rows, $this->log->lines]);
    }
    $next->wake(2);
    self::assertTrue($this->runs->get_by_id(2)->is_complete());
    self::assertSame(['send-v2', 'send-v2', 'review', 'send-v2'], $this->log->only('send', 'review'));
  }

  public function test_missing_phase_refused_before_any_closure(): void {
    $config = new PlannedCorrection(new SagaPlan(PlannedCorrection::NEW));
    $this->expectException(IncorrectUsage::class);
    $this->expectExceptionMessage('review');
    Saga::named(await: fn() => self::fail('Executed'))->current($config, 1);
  }

  public function test_planned_config_cannot_silently_use_position(): void {
    $config = new PlannedCorrection(new SagaPlan(PlannedCorrection::OLD));
    $this->expectException(IncorrectUsage::class);
    Saga::sequence(fn() => self::fail(), fn() => self::fail())->current($config, 1);
  }

  public function test_plans_required_at_compile_time(): void {
    $this->expectException(IncorrectUsage::class);
    BehaviourContract::compile(UndeclaredReporting::class);
  }

  public function test_reordered_tail_refused_before_save(): void {
    $run = $this->run_with(PlannedCorrection::OLD, ['send', 'await']);
    $this->expectException(InvariantException::class);
    try {
      RevisedReporting::on($this->runs, $this->items, $this->log)->save_ignited($run);
    } finally {
      self::assertSame([], $this->log->lines);
    }
  }

  public function test_fork_moves_the_selected_plan_to_index_zero(): void {
    $run = $this->run_with(PlannedCorrection::NEW, PlannedCorrection::OLD);
    $parent = new BehaviourWorkflow(null, 7, 'request', $run->get_behaviour_configs(), current_idx: 1, current_phase: 2);
    $this->runs->seed($parent);
    $failed = new WorkItem(null, 1, 1, 2, '42', status: WorkItemStatus::failed);
    $this->items->save($failed);
    $handler = RevisedReporting::on($this->runs, $this->items, $this->log);
    $handler->fork_failed($parent, $failed);
    $child = $this->runs->get_by_id(2);
    self::assertSame([0, 1], [$child->get_current_idx(), $child->get_current_phase()]);
    self::assertSame(PlannedCorrection::OLD, $child->get_current()->saga_plan()->names);
    $handler->redeliver(2);
    $handler->wake(2);
    self::assertSame(['send-v2'], $this->log->only('send', 'review'));
  }

  public function test_a_positional_reader_cannot_ignore_an_explicit_plan(): void {
    BaseBehaviourConfig::register_type('correction', CorrectionConfig::class);
    $this->expectException(InvariantException::class);
    WorkflowJson::configs(3, '[{"type":"correction","fields":["email"],"saga_plan":["await","send"]}]');
  }

  public function test_unsupported_legacy_data_requires_explicit_fallback(): void {
    $this->expectException(\InvalidArgumentException::class);
    SagaPlan::restore([]);
  }

  public function test_negative_cursor_refused_before_save(): void {
    $run = new BehaviourWorkflow(null, 7, 'request', $this->run_with(PlannedCorrection::OLD)->get_behaviour_configs(), current_idx: -1);
    $this->expectException(InvariantException::class);
    try {
      InitialReporting::on($this->runs, $this->items, $this->log)->start_ignited($run);
    } finally {
      self::assertSame([], $this->log->lines);
    }
  }

  #[TestWith(['{'])]
  #[TestWith(['{}'])]
  #[TestWith(['[null]'])]
  #[TestWith(['[{"type":"planned","saga_plan":null}]'])]
  #[TestWith(['[{"type":"planned","saga_plan":[]}]'])]
  #[TestWith(['[{"type":"planned","saga_plan":["send","send"]}]'])]
  #[TestWith(['[{"type":"planned","saga_plan":["0"]}]'])]
  public function test_invalid_config_json_is_not_an_empty_or_legacy_plan(string $json): void {
    $this->expectException(InvariantException::class);
    WorkflowJson::configs(8, $json);
  }

  #[TestWith([0])]
  #[TestWith([1])]
  #[TestWith([2])]
  public function test_unknown_type_never_shifts_the_cursor(int $index): void {
    $entries = array_fill(0, 3, ['type' => 'planned']);
    $entries[$index]['type'] = 'unknown';
    $this->expectException(InvariantException::class);
    $this->expectExceptionMessage("Workflow 42 cannot read behaviour_configs at index $index");
    WorkflowJson::configs(42, json_encode($entries));
  }

  public function test_consumer_can_explicitly_decode_a_known_legacy_order(): void {
    $configs = WorkflowJson::configs(1, '[{"type":"planned"}]');
    self::assertSame(PlannedCorrection::OLD, json_decode(WorkflowJson::encode_configs($configs), true)[0]['saga_plan']);
  }

  public function test_unreadable_result_is_refused(): void {
    $this->expectException(InvariantException::class);
    WorkflowJson::results(42, '[{"type":"planned","status":"unknown"}]');
  }
}
