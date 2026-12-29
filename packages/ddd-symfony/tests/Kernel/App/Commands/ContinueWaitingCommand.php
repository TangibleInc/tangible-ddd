<?php

declare(strict_types=1);

namespace TangibleDDD\Symfony\Tests\Kernel\App\Commands;

use TangibleDDD\Application\BehaviourWorkflows\ICarriesWorkflowWake;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowWake;
use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Application\CQRS\CommandBusAware;

/** Starts a waiting run ($who) or runs one on ($workflow_id). */
final class ContinueWaitingCommand implements ICommand, ICarriesWorkflowWake {
  use CommandBusAware;

  public function __construct(
    public readonly ?int $workflow_id = null,
    public readonly ?string $who = null,
    public readonly ?WorkflowWake $wake = null,
  ) {}

  public function workflow_wake(): ?WorkflowWake {
    return $this->wake;
  }
}
