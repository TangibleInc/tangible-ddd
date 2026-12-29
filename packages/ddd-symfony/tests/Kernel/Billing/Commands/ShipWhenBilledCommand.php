<?php

declare(strict_types=1);

namespace TangibleDDD\Symfony\Tests\Kernel\Billing\Commands;

use TangibleDDD\Application\BehaviourWorkflows\ICarriesWorkflowWake;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowWake;
use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Application\CQRS\CommandBusAware;

/** Starts a run for $widget_id or runs one on ($workflow_id). */
final class ShipWhenBilledCommand implements ICommand, ICarriesWorkflowWake {
  use CommandBusAware;

  public function __construct(
    public readonly ?int $workflow_id = null,
    public readonly ?string $widget_id = null,
    public readonly ?WorkflowWake $wake = null,
  ) {}

  public function workflow_wake(): ?WorkflowWake {
    return $this->wake;
  }
}
