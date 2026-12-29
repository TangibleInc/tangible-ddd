<?php

declare(strict_types=1);

namespace TangibleDDD\Conformance\Fixtures\Workflow;

use TangibleDDD\Application\BehaviourWorkflows\ICarriesWorkflowWake;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowWake;
use TangibleDDD\Application\Commands\ICommand;

/** Runs a WaitingReport run on, through the host's bus. It is not transactional: its handler may talk to the outside. */
final class ContinueReport implements ICommand, ICarriesWorkflowWake {

  public function __construct(
    public readonly int $workflow_id,
    public readonly ?WorkflowWake $wake = null,
  ) {}

  public function workflow_wake(): ?WorkflowWake {
    return $this->wake;
  }

  public function send(): mixed {
    return (WaitingReport::$bus ?? throw new \LogicException('The scenario has not set WaitingReport::$bus'))->handle($this);
  }
}
