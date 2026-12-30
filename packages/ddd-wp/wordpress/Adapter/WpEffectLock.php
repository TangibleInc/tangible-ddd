<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Adapter;

use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\Runtime\Effects\EffectInProgress;
use TangibleDDD\Runtime\Effects\IEffectLock;
use TangibleDDD\Runtime\Lock\LockNotAcquired;

/**
 * The wp IEffectLock: a MySQL GET_LOCK named after the database, the
 * consumer's journal table and the key, on `$wpdb`.
 *
 * It belongs to the session, not to a transaction, so nothing is locked in
 * the database during the remote call, and it ends with the worker. When the
 * server drops the session during a long call, wpdb reconnects and the lock
 * is gone: EffectMiddleware then keeps whichever result was stored first.
 */
final class WpEffectLock implements IEffectLock {

  /** Long enough for most remote calls to finish, so a second worker usually just gets the result. */
  public const WAIT_SECONDS = 10;

  public function __construct(
    private readonly IDDDConfig $config,
    private readonly int $wait_seconds = self::WAIT_SECONDS,
  ) {}

  /** @throws LockNotAcquired when the server cannot lock: a failure like any other, not another worker */
  public function hold(string $key, callable $work): mixed {
    $name = $this->name($key);
    if (!WpNamedLock::acquired($name, $this->wait_seconds)) {
      throw new EffectInProgress("Effect '$key' was not started: another worker still had it after {$this->wait_seconds}s.");
    }
    try {
      return $work();
    } finally {
      WpNamedLock::release($name);
    }
  }

  private function name(string $key): string {
    $db = defined('DB_NAME') ? (string) constant('DB_NAME') : '';
    return 'ddd_effect_' . sha1($db . '|' . $this->config->table('ddd_effect_journal') . '|' . $key);
  }
}
