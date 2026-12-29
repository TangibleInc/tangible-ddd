<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\Exceptions\InvariantException;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult;
use TangibleDDD\Domain\ValueObjects\Behaviours\IPlannedSagaBehaviour;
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
 * Everything a run still has to do is checked before its next save, schedule
 * or effect. A run this handler cannot honour throws and stays as it was
 * stored, for repair. The one thing that cannot be checked ahead is whether a
 * Saga has as many phases as its config says: that shows when the run gets
 * there, after the behaviours in front of it.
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
    if( $workflow->is_complete() ) {
      return; // a duplicate wake: nothing left to execute
    }
    $contract = $this->contract();
    $contract->assert_registered();

    if( $workflow->get_current_idx() < 0 ) {
      throw new InvariantException('Negative workflow behaviour index');
    }
    $remaining = array_slice($workflow->get_behaviour_configs(), $workflow->get_current_idx());
    if( $remaining === [] ) {
      throw new InvariantException(sprintf('Workflow %s has no behaviour to execute', $workflow->get_id() ?? '(new)'));
    }
    foreach( $remaining as $config ) {
      $type = $config->get_behaviour_type();
      if( ($contract->types[$type] ?? null) !== $config::class ) {
        throw new InvariantException(sprintf(
          '%s does not execute behaviour "%s" (%s), found in workflow %s',
          static::class, $type, $config::class, $workflow->get_id() ?? '(new)'
        ));
      }
      if( $config instanceof IPlannedSagaBehaviour ) {
        $names = $config->saga_plan()->names;
        if( !in_array($names, $contract->plans[$config::class], true) ) {
          throw new InvariantException(sprintf('Unsupported Saga plan for "%s" in workflow %s', $type, $workflow->get_id() ?? '(new)'));
        }
        if( count($names) !== $config->no_phases() ) {
          throw new \TangibleDDD\IncorrectUsage("Phase count disagrees with the saved plan for $type");
        }
      }
    }

    // An ordinary behaviour never advances the phase, so a stray number would
    // carry over into the saga behind it.
    $current = $remaining[0];
    $phase = $workflow->get_current_phase();
    if( $phase < 1 || $phase > ($current instanceof ISagaBehaviour ? $current->no_phases() : 1) ) {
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
    $answer = $this->answer_of($config, $item, $previous);
    if( !$answer instanceof Saga ) {
      return Result::stored($answer, $config, $item->phase);
    }
    $phase = $answer->phase($config, $item->phase);
    return $phase instanceof WaitingPhase
      ? $this->ask_or_park($phase, $config, $item, $previous)
      : $answer->current($config, $item->phase);
  }

  final protected function waiting_phase_of(BaseBehaviourConfig $config, WorkItem $item, ?BehaviourExecutionResult $previous): ?WaitingPhase {
    if( !$config instanceof ISagaBehaviour ) {
      return null;
    }
    $phase = $this->answer_of($config, $item, $previous)->phase($config, $item->phase);
    return $phase instanceof WaitingPhase ? $phase : null;
  }

  /** What the config's #[Behaviour] method returns: a Saga exactly when the config is an ISagaBehaviour (the contract). */
  private function answer_of(BaseBehaviourConfig $config, WorkItem $item, ?BehaviourExecutionResult $previous): Saga|Result|BehaviourExecutionResult {
    [$method, $count] = $this->contract()->methods[$config::class]
      ?? throw new InvariantException(sprintf('%s does not execute %s', static::class, $config::class));

    // Called from the handler's own scope: from here, a private method of this
    // class would win over a behaviour method with the same name.
    $execute = \Closure::bind(fn(array $arguments) => $this->$method(...$arguments), $this, static::class);
    $answer = $execute(array_slice([$config, $item, $previous], 0, $count));
    if( $previous === null && $answer instanceof Saga && $answer->has_waiting_phase() ) {
      $this->assert_can_park();
    }
    return $answer;
  }
}
