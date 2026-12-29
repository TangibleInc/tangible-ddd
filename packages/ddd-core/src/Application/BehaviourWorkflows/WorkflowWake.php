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

  /** @internal */
  public function is_answered(): bool {
    return $this->answered;
  }
}
