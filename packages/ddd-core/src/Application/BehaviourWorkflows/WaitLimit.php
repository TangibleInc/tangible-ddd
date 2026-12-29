<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

use TangibleDDD\IncorrectUsage;

/**
 * How long a run waits for an event, and what happens then. A wait without a
 * limit is something the author writes down, not something they forgot.
 *
 * At the limit the phase is asked one last time. Only if it is still waiting
 * does the limit decide. The time is wall-clock time (ADR 0006), fixed when
 * the wait opens.
 */
final readonly class WaitLimit {

  /**
   * @param ?int $seconds null: no limit
   * @param bool $goes_on at the limit: true = next phase, false = leave the saga
   */
  private function __construct(
    public ?int $seconds,
    public bool $goes_on,
  ) {}

  /** Wait until the phase says otherwise. */
  public static function none(): self {
    return new self(null, false);
  }

  /** At the limit the phase counts as completed and the saga goes on. */
  public static function go_on_after(int $seconds): self {
    return new self(self::positive($seconds, 'go_on_after'), true);
  }

  /** At the limit the saga ends and the run goes on with its next behaviour. */
  public static function leave_after(int $seconds): self {
    return new self(self::positive($seconds, 'leave_after'), false);
  }

  private static function positive(int $seconds, string $limit): int {
    if( $seconds <= 0 ) {
      throw new IncorrectUsage("WaitLimit::$limit() takes a positive number of seconds; use WaitLimit::none() to wait without a limit");
    }
    return $seconds;
  }
}
