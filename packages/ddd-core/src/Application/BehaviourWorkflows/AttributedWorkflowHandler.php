<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\Exceptions\InvariantException;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult;
use TangibleDDD\Domain\ValueObjects\Behaviours\ISagaBehaviour;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItem;

/**
 * A WorkflowHandler that #[Honours] a vocabulary and executes each config
 * class in its own #[Behaviour] method instead of a switch in execute_one().
 * A multi-phase behaviour returns a Saga and names a method per phase.
 *
 * Only the dispatch differs. Runs, work items, phases, waits, retries and
 * forks are WorkflowHandler's, and stored rows are the same, so a handler can
 * move here (or back) while runs are waiting, as long as types and phase
 * order stay the same.
 *
 * A run is checked in full before its first save, schedule or effect. One
 * this handler cannot honour throws and stays as it was stored, for repair.
 */
abstract class AttributedWorkflowHandler extends WorkflowHandler {

  /** @var array<class-string, BehaviourContract> declarations only; the registry is read on every run */
  private static array $contracts = [];

  private function contract(): BehaviourContract {
    return self::$contracts[static::class] ??= BehaviourContract::compile(static::class);
  }

  /**
   * @throws \TangibleDDD\IncorrectUsage when the declaration or the type registry is wrong
   * @throws InvariantException when the run holds a behaviour or a phase this handler does not have
   */
  final protected function validate_workflow(BehaviourWorkflow $workflow): void {
    $contract = $this->contract();
    $contract->assert_registered();

    foreach( $workflow->get_behaviour_configs() as $config ) {
      $type = $config->get_behaviour_type();
      if( ($contract->types[$type] ?? null) !== $config::class ) {
        throw new InvariantException(sprintf(
          '%s does not execute behaviour "%s" (%s), found in workflow %s',
          static::class, $type, $config::class, $workflow->get_id() ?? '(new)'
        ));
      }
    }

    if( $workflow->is_complete() || $workflow->get_behaviour_configs() === [] ) {
      return;
    }
    $current = $workflow->get_current();
    $phase = $workflow->get_current_phase();
    if( $current instanceof ISagaBehaviour && ($phase < 1 || $phase > $current->no_phases()) ) {
      throw new InvariantException(sprintf(
        '%s has no phase %d of "%s", where workflow %s stands',
        static::class, $phase, $current->get_behaviour_type(), $workflow->get_id() ?? '(new)'
      ));
    }
  }

  final protected function execute_one(
    BaseBehaviourConfig $config,
    WorkItem $item,
    ?BehaviourExecutionResult $previous
  ): BehaviourExecutionResult {
    [$method, $count] = $this->contract()->methods[$config::class]
      ?? throw new InvariantException(sprintf('%s does not execute %s', static::class, $config::class));

    $answer = $this->$method(...array_slice([$config, $item, $previous], 0, $count));

    // The contract pairs a Saga return with an ISagaBehaviour config.
    return $answer instanceof Saga ? $answer->current($config, $item->phase) : $answer;
  }
}
