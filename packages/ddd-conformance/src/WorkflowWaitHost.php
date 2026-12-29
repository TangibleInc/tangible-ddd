<?php

declare(strict_types=1);

namespace TangibleDDD\Conformance;

use TangibleDDD\Application\BehaviourWorkflows\IWorkflowWaitStore;

/**
 * Optional seam for WorkflowWaitScenarios: a host that can keep what a parked
 * workflow run waits for (Saga::wait()).
 *
 * wait_store() is on the connection of workflows(), work_items(), wakeups()
 * and boundary(), so a wait commits with its run and its wakes. The fixture's
 * wakeups() carries events (ICarriesFacts).
 */
interface WorkflowWaitHost extends WorkItemHost {

  public function wait_store(): IWorkflowWaitStore;
}
