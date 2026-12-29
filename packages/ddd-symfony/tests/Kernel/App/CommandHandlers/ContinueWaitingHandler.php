<?php

declare(strict_types=1);

namespace TangibleDDD\Symfony\Tests\Kernel\App\CommandHandlers;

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
use TangibleDDD\Application\Process\AwaitEvent;
use TangibleDDD\Application\Process\Awaits;
use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\Repositories\IBehaviourWorkflowRepository;
use TangibleDDD\Domain\Repositories\IWorkItemRepository;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItem;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemList;
use TangibleDDD\Symfony\Tests\Kernel\App\Commands\ContinueWaitingCommand;
use TangibleDDD\Symfony\Tests\Kernel\App\Events\AnswerArrived;
use TangibleDDD\Symfony\Tests\Kernel\App\Persistence\WidgetRepository;
use TangibleDDD\Symfony\Tests\Kernel\App\Workflows\WaitingStepConfig;

/**
 * A handler whose runs wait, found by the app's resource loading and nothing
 * else: the bundle tags it, subscribes to its #[Awaits] events and hands it
 * its waits. Its effects are rows in app_listener_runs.
 */
#[Awaits(AnswerArrived::class)]
#[Honours(WaitingStepConfig::class)]
final class ContinueWaitingHandler extends AttributedWorkflowHandler implements IWakesByCommand {

  /** @var array<string, true> who has answered */
  public static array $answered = [];

  /** @var list<\Throwable> thrown after sending, one per run of that phase */
  public static array $breaks = [];

  /** @var list<\Throwable> thrown when asked, one per question */
  public static array $asking_breaks = [];

  public function __construct(
    IBehaviourWorkflowRepository $workflows,
    IWorkItemRepository $items,
    private readonly WidgetRepository $runs,
  ) {
    parent::__construct($workflows, $items);
  }

  public static function wake_command(WorkflowWake $wake): ICommand&ICarriesWorkflowWake {
    return new ContinueWaitingCommand($wake->workflow_id, wake: $wake);
  }

  #[Behaviour]
  protected function step(WaitingStepConfig $config, WorkItem $item): Saga {
    return Saga::sequence(
      fn () => $this->did('invite', $config),
      Saga::wait(static function () use ($config): Result {
        $breaks = array_shift(self::$asking_breaks);
        return match (true) {
          $breaks !== null => throw $breaks,
          isset(self::$answered[$config->who]) => Result::completed(),
          default => Result::await(AwaitEvent::keyed(AnswerArrived::class, $config->who), WaitLimit::leave_after(3600)),
        };
      }),
      function () use ($config): Result {
        $this->did('send', $config);
        $breaks = array_shift(self::$breaks);
        return $breaks === null ? Result::completed() : throw $breaks;
      },
    );
  }

  private function did(string $what, WaitingStepConfig $config): Result {
    $this->runs->recordListenerRun("waiting-$what", $config->who, '');
    return Result::completed();
  }

  protected function get_workflows(ICommand $command): array {
    assert($command instanceof ContinueWaitingCommand);
    return $command->workflow_id === null
      ? [new BehaviourWorkflow(null, 1, 'waiting', [new WaitingStepConfig((string) $command->who)])]
      : [$this->workflow_repo->get_by_id($command->workflow_id)];
  }

  protected function generate_work_items(BehaviourWorkflow $workflow, BaseBehaviourConfig $config): WorkItemList {
    return new WorkItemList([new WorkItem(null, 0, 0, 1, 'x')]);
  }

  protected function reschedule(BehaviourWorkflow $workflow, int $delay_seconds): void {}
}
