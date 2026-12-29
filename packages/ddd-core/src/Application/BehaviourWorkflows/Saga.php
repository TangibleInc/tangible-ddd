<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

use TangibleDDD\Domain\Events\IIntegrationEvent;
use TangibleDDD\Domain\Exceptions\InvariantException;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult;
use TangibleDDD\Domain\ValueObjects\Behaviours\IPlannedSagaBehaviour;
use TangibleDDD\Domain\ValueObjects\Behaviours\ISagaBehaviour;
use TangibleDDD\IncorrectUsage;

/**
 * The phases of a multi-phase behaviour, in order, as closures that call
 * named handler methods. It is built again on every invocation and never
 * stored: the run keeps the one-based phase number, so the order here is
 * part of the persisted contract. Reordering phases, even at equal length,
 * changes what a waiting run does next.
 *
 * Building a sequence must have no side effects; exactly one phase runs per
 * invocation. The runner advances, waits and reschedules as for any handler.
 */
final readonly class Saga {

  /** @param array<int|string, \Closure(): (Result|BehaviourExecutionResult)|WaitingPhase> $phases */
  private function __construct(private array $phases) {}

  /** @param \Closure(): (Result|BehaviourExecutionResult)|WaitingPhase ...$phases */
  public static function sequence(\Closure|WaitingPhase ...$phases): self {
    if( $phases === [] || !array_is_list($phases) ) {
      throw new IncorrectUsage('Saga::sequence() takes one or more phases, in order and without names');
    }
    return new self($phases);
  }

  /** @param \Closure(): (Result|BehaviourExecutionResult)|WaitingPhase ...$phases Bind stable identifiers to the current implementation. */
  public static function named(\Closure|WaitingPhase ...$phases): self {
    if( !$phases || array_filter(array_keys($phases), 'is_int') ) {
      throw new IncorrectUsage('Saga::named() requires named phases');
    }
    return new self($phases);
  }

  /**
   * A phase that waits for an event or a time: see WaitingPhase. It is asked
   * again on every wake, so it must have no effects. A phase that does not
   * look at the event may leave the parameter out.
   *
   * @param \Closure(?IIntegrationEvent): Result|\Closure(): Result $phase
   */
  public static function wait(\Closure $phase): WaitingPhase {
    return new WaitingPhase($phase);
  }

  public function has_waiting_phase(): bool {
    return array_filter($this->phases, static fn(\Closure|WaitingPhase $phase) => $phase instanceof WaitingPhase) !== [];
  }

  /**
   * The phase the cursor names, not run.
   *
   * @throws IncorrectUsage when the sequence and no_phases() disagree; only
   *   seen here, when the run has reached this behaviour
   * @throws InvariantException when the stored phase is outside the sequence
   */
  public function phase(ISagaBehaviour $config, int $phase): \Closure|WaitingPhase {
    $steps = $this->phases;
    if( $config instanceof IPlannedSagaBehaviour ) {
      $steps = [];
      foreach( $config->saga_plan()->names as $name ) {
        $steps[] = $this->phases[$name] ?? throw new IncorrectUsage("Missing implementation for Saga phase $name");
      }
    } elseif( !array_is_list($steps) ) {
      throw new IncorrectUsage('Saga::named() requires a planned config');
    }
    $count = count($steps);
    if( $count !== $config->no_phases() ) {
      throw new IncorrectUsage(sprintf('The saga for %s has %d phases, no_phases() says %d', $config::class, $count, $config->no_phases()));
    }
    if( $phase < 1 || $phase > $count ) {
      throw new InvariantException(sprintf('%s has no phase %d', $config::class, $phase));
    }
    return $steps[$phase - 1];
  }

  /** Run the phase the cursor names. A waiting phase is the runner's to ask, not run here. */
  public function current(ISagaBehaviour $config, int $phase): BehaviourExecutionResult {
    $body = $this->phase($config, $phase);
    if( $body instanceof WaitingPhase ) {
      throw new IncorrectUsage(sprintf('Phase %d of %s waits; only the workflow runner can ask it', $phase, $config::class));
    }
    return Result::stored($body(), $config, $phase);
  }
}
