<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

/** A command that may be the wake of a parked run. Null: an ordinary dispatch. */
interface ICarriesWorkflowWake {

  public function workflow_wake(): ?WorkflowWake;
}
