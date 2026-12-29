<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

use TangibleDDD\Application\Process\AwaitAlarm;
use TangibleDDD\Application\Process\AwaitAny;
use TangibleDDD\Application\Process\AwaitEvent;
use TangibleDDD\Application\Process\IAwaitMechanism;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionStatus;
use TangibleDDD\IncorrectUsage;

/**
 * What a behaviour, or a phase of one, says about the item it was given.
 *
 * - completed: done.
 * - skipped: does not apply; the run goes on.
 * - failed: worth another try. The item runs again while tries are left.
 * - cancelled: leave this saga; the run goes on with its next behaviour.
 * - await: still waiting. Only for a phase marked with Saga::wait().
 *
 * The runner knows the config, the phase and the time, and stores the outcome
 * as a BehaviourExecutionResult.
 */
final readonly class Result {

  private function __construct(
    public BehaviourExecutionStatus $status,
    public string $message = '',
    public ?IAwaitMechanism $on = null,
    public ?WaitLimit $limit = null,
  ) {}

  public static function completed(string $message = ''): self {
    return new self(BehaviourExecutionStatus::completed, $message);
  }

  public static function skipped(string $reason): self {
    return new self(BehaviourExecutionStatus::skipped, $reason);
  }

  public static function failed(string $reason): self {
    return new self(BehaviourExecutionStatus::failed, $reason);
  }

  public static function cancelled(string $reason): self {
    return new self(BehaviourExecutionStatus::cancelled, $reason);
  }

  /**
   * Still waiting. $on names the events that are a reason to ask this phase
   * again, or the alarm that ends the wait. An event never ends it: the phase
   * does, by answering something else.
   *
   * @param AwaitEvent|AwaitAny|AwaitAlarm $on
   * @param ?WaitLimit $limit required for events; an alarm is its own limit
   */
  public static function await(IAwaitMechanism $on, ?WaitLimit $limit = null): self {
    if( $on instanceof AwaitAlarm ) {
      if( $limit !== null ) {
        throw new IncorrectUsage('Result::await() with an AwaitAlarm takes no WaitLimit: the alarm is the limit');
      }
      return new self(BehaviourExecutionStatus::waiting, 'Waiting for a time', $on);
    }
    if( !$on instanceof AwaitEvent && !$on instanceof AwaitAny ) {
      throw new IncorrectUsage(sprintf('Result::await() takes an AwaitEvent, an AwaitAny or an AwaitAlarm; a saga cannot wait for %s', $on::class));
    }
    if( $on instanceof AwaitAny && $on->cancellations !== [] ) {
      throw new IncorrectUsage('A waiting phase has no cancelling events: list the event with the others and return Result::cancelled() when the phase is asked again');
    }
    $timed = array_filter($on instanceof AwaitAny ? $on->answers : [], static fn(AwaitEvent $branch) => $branch->timeout_seconds > 0);
    if( $timed !== [] || $on->timeout_seconds() > 0 || ($on instanceof AwaitAny && $on->until !== null) ) {
      throw new IncorrectUsage('The time limit of a waiting phase goes in its WaitLimit, not in the awaited event');
    }
    if( $limit === null ) {
      throw new IncorrectUsage('Result::await() needs a WaitLimit; to wait without one, say WaitLimit::none()');
    }
    return new self(BehaviourExecutionStatus::waiting, 'Waiting for an event', $on, $limit);
  }

  /**
   * What an ordinary behaviour or phase returned, in the form the run stores.
   *
   * @throws IncorrectUsage when it says it waits without being marked as a phase that does
   */
  public static function stored(self|BehaviourExecutionResult $answer, BaseBehaviourConfig $config, int $phase): BehaviourExecutionResult {
    if( $answer instanceof BehaviourExecutionResult ) {
      return $answer;
    }
    if( $answer->status === BehaviourExecutionStatus::waiting ) {
      throw new IncorrectUsage(sprintf(
        'Phase %d of "%s" returned Result::await(). Give the wait a phase of its own, marked with Saga::wait(): it is asked again on every wake',
        $phase, $config->get_behaviour_type()
      ));
    }
    return $answer->to_execution_result($config, $phase);
  }

  /** The form the run stores. */
  public function to_execution_result(BaseBehaviourConfig $config, int $phase): BehaviourExecutionResult {
    $success = !in_array($this->status, [BehaviourExecutionStatus::failed, BehaviourExecutionStatus::cancelled], true);
    return BehaviourExecutionResult::builder($config, $phase)($success, $this->message, $this->status);
  }
}
