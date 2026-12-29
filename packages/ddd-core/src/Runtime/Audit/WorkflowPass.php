<?php

declare(strict_types=1);

namespace TangibleDDD\Runtime\Audit;

/**
 * What one command did to one workflow run: the steps it worked on, in order,
 * and how each item it ran came out. Part of the command's audit record, so
 * it is only as complete as the audit is, and no run may depend on it.
 *
 * It holds item keys and statuses; no message, payload or result.
 */
final class WorkflowPass {

  /**
   * @param list<array{behaviour_idx: int, phase: int, status: string, items: array<array-key, string>}> $steps
   *   status: how the step came out (a BehaviourExecutionStatus value); items:
   *   item key => how that item came out (a WorkItemStatus value), empty for a
   *   step that found nothing to run
   */
  public function __construct(
    public readonly int $workflow_id,
    public readonly array $steps,
  ) {}
}
