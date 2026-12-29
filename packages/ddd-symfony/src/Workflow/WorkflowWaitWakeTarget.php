<?php

declare(strict_types=1);

namespace TangibleDDD\Symfony\Workflow;

use TangibleDDD\Application\BehaviourWorkflows\WorkflowWaits;
use TangibleDDD\Runtime\Scheduling\WakeupIntent;
use TangibleDDD\Symfony\Persistence\DbalWakeupScheduler;
use TangibleDDD\Symfony\Runtime\Wakeup\IProcessWakeTarget;

/**
 * Runs the wakes of parked workflow runs (WorkflowWaits' `wait:` keys);
 * every other intent goes to $next unchanged.
 *
 * The Messenger projection of an intent does not carry its event, so the
 * stored intent is read back first. A wake whose row is gone was completed
 * by a newer message; waking it anyway would only find its wait over.
 */
final class WorkflowWaitWakeTarget implements IProcessWakeTarget {

  public function __construct(
    private readonly WorkflowWaits $waits,
    private readonly DbalWakeupScheduler $scheduler,
    private readonly IProcessWakeTarget $next,
  ) {}

  public function wake(WakeupIntent $intent): void {
    if (!WorkflowWaits::is_wake($intent)) {
      $this->next->wake($intent);
      return;
    }
    $this->waits->wake($this->scheduler->find($intent->key) ?? $intent);
  }
}
