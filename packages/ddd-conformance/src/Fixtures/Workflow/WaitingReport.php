<?php

declare(strict_types=1);

namespace TangibleDDD\Conformance\Fixtures\Workflow;

use League\Tactician\CommandBus;
use TangibleDDD\Application\BehaviourWorkflows\AttributedWorkflowHandler;
use TangibleDDD\Application\BehaviourWorkflows\Behaviour;
use TangibleDDD\Application\BehaviourWorkflows\Honours;
use TangibleDDD\Application\BehaviourWorkflows\ICarriesWorkflowWake;
use TangibleDDD\Application\BehaviourWorkflows\IWakesByCommand;
use TangibleDDD\Application\BehaviourWorkflows\Result;
use TangibleDDD\Application\BehaviourWorkflows\Saga;
use TangibleDDD\Application\BehaviourWorkflows\WaitLimit;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowWake;
use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Application\Process\AwaitAny;
use TangibleDDD\Application\Process\AwaitEvent;
use TangibleDDD\Application\Process\Awaits;
use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\Events\IIntegrationEvent;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItem;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemList;

/**
 * Asks someone, waits for their answer, sends the report again. Whether there
 * is an answer is read from self::$answers, never from the event, so an event
 * that comes late or twice proves nothing.
 *
 * The run's config names who is asked: the first of ReportConfig::$fields.
 */
#[Awaits(AnswerGiven::class)]
#[Honours(ReportVocabulary::class)]
final class WaitingReport extends AttributedWorkflowHandler implements IWakesByCommand {

  public static ?CommandBus $bus = null;

  /** @var list<string> what the phases did */
  public static array $trace = [];

  /** @var array<string, string> who => their answer */
  public static array $answers = [];

  /** @var list<?IIntegrationEvent> what the waiting phase was handed */
  public static array $handed = [];

  public static ?WaitLimit $limit = null;

  /** Thrown once by the phase behind the wait, after it sent. */
  public static ?\Throwable $breaks = null;

  public static function reset(): void {
    self::$bus = self::$limit = self::$breaks = null;
    self::$trace = self::$answers = self::$handed = [];
  }

  public static function wake_command(WorkflowWake $wake): ICommand&ICarriesWorkflowWake {
    return new ContinueReport($wake->workflow_id, $wake);
  }

  #[Behaviour(plans: [ReportConfig::PHASES])]
  protected function report(ReportConfig $config, WorkItem $item): Saga {
    return Saga::named(
      ask: function () use ($config): Result {
        self::$trace[] = "ask:{$config->message}";
        return Result::completed();
      },
      await_answer: Saga::wait(fn (?AnswerGiven $event) => $this->answered_yet($config, $event)),
      resend: function () use ($config): Result {
        self::$trace[] = 'resend:' . (self::$answers[$config->fields[0]] ?? 'as it was');
        [$breaks, self::$breaks] = [self::$breaks, null];
        return $breaks === null ? Result::completed() : throw $breaks;
      },
    );
  }

  private function answered_yet(ReportConfig $config, ?AnswerGiven $event): Result {
    self::$handed[] = $event;
    [$who] = $config->fields;
    return isset(self::$answers[$who])
      ? Result::completed("answered by $who")
      : Result::await(AwaitAny::of(AwaitEvent::keyed(AnswerGiven::class, $who), new AwaitEvent(AnswerGiven::class, ['who' => 'everyone'])), self::$limit ?? WaitLimit::none());
  }

  protected function get_workflows(ICommand $command): array {
    assert($command instanceof ContinueReport);
    return [$this->workflow_repo->get_by_id($command->workflow_id)];
  }

  protected function generate_work_items(BehaviourWorkflow $workflow, BaseBehaviourConfig $config): WorkItemList {
    return new WorkItemList([new WorkItem(null, 0, 0, 1, 'report')]);
  }

  protected function reschedule(BehaviourWorkflow $workflow, int $delay_seconds): void {}
}
