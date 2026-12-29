<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

use TangibleDDD\Application\Correlation\Correlation;
use TangibleDDD\Application\Correlation\Kind;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionStatus;
use TangibleDDD\Runtime\Audit\WorkflowPass;

/**
 * The passes of the command that is running, until its audit record takes them.
 * WorkflowHandler adds each step as it comes out; CorrelationMiddleware reads
 * them when the command ends and then forgets them. Outside a command nothing
 * is kept.
 *
 * @internal
 */
final class WorkflowPasses {

  /** @var array<string, array<int, list<array{behaviour_idx: int, phase: int, status: string, items: array<array-key, string>}>>> command id => workflow id => steps */
  private static array $steps = [];

  /** @param array<array-key, string> $items item key => how it came out */
  public static function add(int $workflow_id, int $behaviour_idx, int $phase, BehaviourExecutionStatus $status, array $items): void {
    $cause = Correlation::peek()?->cause;
    if( $cause?->kind === Kind::Act ) {
      self::$steps[$cause->id][$workflow_id][] = [
        'behaviour_idx' => $behaviour_idx, 'phase' => $phase, 'status' => $status->value, 'items' => $items,
      ];
    }
  }

  /** @return list<WorkflowPass> */
  public static function of(string $command_id): array {
    $steps = self::$steps[$command_id] ?? [];
    return array_map(static fn(int $id) => new WorkflowPass($id, $steps[$id]), array_keys($steps));
  }

  public static function forget(string $command_id): void {
    unset(self::$steps[$command_id]);
  }

  public static function reset(): void {
    self::$steps = [];
  }
}
