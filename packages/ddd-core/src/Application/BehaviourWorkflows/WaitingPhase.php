<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

use TangibleDDD\Domain\Events\IIntegrationEvent;
use TangibleDDD\IncorrectUsage;

/**
 * A saga phase that waits, made with Saga::wait().
 *
 * It is asked when the run reaches it and again on every wake, and answers
 * with a Result: completed or cancelled when the wait is over, await() while
 * it is not. So it runs any number of times and must have no effects; what
 * has to happen once goes in the phase before it.
 *
 * It is given the event that caused the wake, or null when there is none. The
 * event is a reason to look, not proof: it can be late, or have arrived before.
 */
final readonly class WaitingPhase {

  /** @param \Closure(?IIntegrationEvent): Result|\Closure(): Result $phase */
  public function __construct(private \Closure $phase) {}

  public function ask(?IIntegrationEvent $event = null): Result {
    $answer = ($this->phase)($event);
    if( !$answer instanceof Result ) {
      throw new IncorrectUsage(sprintf('A phase in Saga::wait() answers with a %s, not %s', Result::class, get_debug_type($answer)));
    }
    return $answer;
  }
}
