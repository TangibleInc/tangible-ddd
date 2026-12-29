<?php

declare(strict_types=1);

namespace TangibleDDD\Symfony\Tests\Kernel\Billing\CommandHandlers;

use Doctrine\DBAL\Connection;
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
use TangibleDDD\Symfony\Tests\Kernel\App\Events\WidgetRegistered;
use TangibleDDD\Symfony\Tests\Kernel\Billing\Commands\ShipWhenBilledCommand;
use TangibleDDD\Symfony\Tests\Kernel\Billing\Workflows\ShipWhenBilledConfig;

/** Consumer `bil` waits for a fact of the app consumer; the answer is in bil's own table. */
#[Awaits(WidgetRegistered::class)]
#[Honours(ShipWhenBilledConfig::class)]
final class ShipWhenBilledHandler extends AttributedWorkflowHandler implements IWakesByCommand {

  public function __construct(
    IBehaviourWorkflowRepository $workflows,
    IWorkItemRepository $items,
    private readonly Connection $connection,
  ) {
    parent::__construct($workflows, $items);
  }

  public static function wake_command(WorkflowWake $wake): ICommand&ICarriesWorkflowWake {
    return new ShipWhenBilledCommand($wake->workflow_id, wake: $wake);
  }

  #[Behaviour]
  protected function ship(ShipWhenBilledConfig $config, WorkItem $item): Saga {
    return Saga::sequence(
      Saga::wait(fn (): Result => $this->is_billed($config->widget_id)
        ? Result::completed()
        : Result::await(new AwaitEvent(WidgetRegistered::class, ['widget_id' => $config->widget_id]), WaitLimit::none())),
      function () use ($config): Result {
        $this->connection->executeStatement('INSERT INTO billing.bills (widget_id) VALUES (?)', ["shipped:$config->widget_id"]);
        return Result::completed();
      },
    );
  }

  private function is_billed(string $widget_id): bool {
    return (bool) $this->connection->fetchOne('SELECT 1 FROM billing.bills WHERE widget_id = ?', [$widget_id]);
  }

  protected function get_workflows(ICommand $command): array {
    assert($command instanceof ShipWhenBilledCommand);
    return $command->workflow_id === null
      ? [new BehaviourWorkflow(null, 1, 'shipping', [new ShipWhenBilledConfig((string) $command->widget_id)])]
      : [$this->workflow_repo->get_by_id($command->workflow_id)];
  }

  protected function generate_work_items(BehaviourWorkflow $workflow, BaseBehaviourConfig $config): WorkItemList {
    return new WorkItemList([new WorkItem(null, 0, 0, 1, 'x')]);
  }

  protected function reschedule(BehaviourWorkflow $workflow, int $delay_seconds): void {}
}
