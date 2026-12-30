<?php

declare(strict_types=1);

namespace TangibleDDD\Runtime\Effects;

/**
 * One worker at a time per idempotency key (D1). EffectMiddleware holds it
 * from the journal lookup until record()'s transaction has ended, so two
 * workers cannot both miss the journal and both perform, nor both record.
 *
 * Optional: a host without one leaves concurrent performs to the external
 * system's own idempotency.
 *
 * It is held across a remote call, so it must not be a database transaction
 * or a row lock, and it must end with the worker that holds it. It cannot
 * answer whether a worker that died had reached the external system.
 */
interface IEffectLock {

  /**
   * Run $work while holding the key; release it however $work ends.
   *
   * @template T
   * @param callable(): T $work
   * @return T
   * @throws EffectInProgress when another worker holds the key; $work did not run
   */
  public function hold(string $key, callable $work): mixed;
}
