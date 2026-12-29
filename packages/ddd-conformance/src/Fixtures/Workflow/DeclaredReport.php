<?php

declare(strict_types=1);

namespace TangibleDDD\Conformance\Fixtures\Workflow;

use TangibleDDD\Application\BehaviourWorkflows\AttributedWorkflowHandler;
use TangibleDDD\Application\BehaviourWorkflows\Behaviour;
use TangibleDDD\Application\BehaviourWorkflows\Honours;
use TangibleDDD\Application\BehaviourWorkflows\Saga;
use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionStatus;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItem;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemList;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemStatus;

/** An attributed handler whose saga waits in phase 2 for a signal from outside. */
#[Honours(ReportVocabulary::class)]
final class DeclaredReport extends AttributedWorkflowHandler {

  /** @var list<string> the phase bodies that did something, with the message they saw */
  public static array $trace = [];

  /** Run (or continue) $workflow in this worker. */
  public function run(BehaviourWorkflow $workflow): void {
    $this->handle_workflow($workflow);
  }

  /** The signal arrived: release the waiting item, then continue. */
  public function answer(BehaviourWorkflow $workflow): void {
    $this->validate_workflow($workflow);
    $items = $this->item_repo->get_for_step((int) $workflow->get_id(), $workflow->get_current_idx(), $workflow->get_current_phase());
    foreach ($items->waiting() as $item) {
      $item->status = WorkItemStatus::pending;
      $this->item_repo->save($item);
    }
    $this->handle_workflow($workflow);
  }

  #[Behaviour(plans: [ReportConfig::PHASES])]
  protected function report(ReportConfig $config, WorkItem $item, ?BehaviourExecutionResult $previous): Saga {
    return Saga::named(
      resend: fn () => $this->resend($config, $item),
      ask: fn () => $this->ask($config, $item),
      await_answer: fn () => $this->await_answer($config, $item, $previous),
    );
  }

  private function ask(ReportConfig $config, WorkItem $item): BehaviourExecutionResult {
    self::$trace[] = "ask:{$config->message}";
    return BehaviourExecutionResult::builder($config, $item->phase)(true, 'asked', BehaviourExecutionStatus::completed);
  }

  private function await_answer(ReportConfig $config, WorkItem $item, ?BehaviourExecutionResult $previous): BehaviourExecutionResult {
    $build = BehaviourExecutionResult::builder($config, $item->phase);
    if ($previous?->status === BehaviourExecutionStatus::waiting) {
      return $build(true, 'answered', BehaviourExecutionStatus::completed);
    }
    self::$trace[] = 'wait:' . implode(',', $config->fields);
    return $build(true, 'waiting', BehaviourExecutionStatus::waiting);
  }

  private function resend(ReportConfig $config, WorkItem $item): BehaviourExecutionResult {
    self::$trace[] = "resend:{$config->message}";
    return BehaviourExecutionResult::builder($config, $item->phase)(true, 'resent', BehaviourExecutionStatus::completed);
  }

  protected function get_workflows(ICommand $command): array {
    return [];
  }

  protected function generate_work_items(BehaviourWorkflow $workflow, BaseBehaviourConfig $config): WorkItemList {
    return new WorkItemList([new WorkItem(null, 0, 0, 1, 'report')]);
  }

  protected function reschedule(BehaviourWorkflow $workflow, int $delay_seconds): void {}
}
