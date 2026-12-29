<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

use TangibleDDD\Domain\Events\IIntegrationEvent;

/**
 * One reason to ask a waiting phase again. The framework makes it, the
 * consumer's command carries it to the handler unchanged.
 */
final class WorkflowWake {

  private bool $answered = false;

  private bool $went_on = false;

  /**
   * @param string $key the wakeup intent this is; a retry of the same wake has the same key
   * @param bool $at_limit the wait's time is up
   * @param ?IIntegrationEvent $event what happened; null for a look and for the time limit
   */
  public function __construct(
    public readonly int $workflow_id,
    public readonly string $wait_id,
    public readonly string $key,
    public readonly bool $at_limit = false,
    public readonly ?IIntegrationEvent $event = null,
  ) {}

  /**
   * The handler dealt with this wake. A command that returns without it never
   * reached the run, and the wake is tried again.
   *
   * @internal called by the workflow runner
   */
  public function mark_answered(): void {
    $this->answered = true;
  }

  /**
   * This try of the wake is the one that runs the run on, so whatever goes
   * wrong from here may not simply be repeated. Another worker with the same
   * wake has an object of its own.
   *
   * @internal called by the workflow runner
   */
  public function mark_went_on(): void {
    $this->answered = $this->went_on = true;
  }

  /** @internal */
  public function is_answered(): bool {
    return $this->answered;
  }

  /** @internal */
  public function went_on(): bool {
    return $this->went_on;
  }
}
