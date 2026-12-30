<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Compat\Rollback\Fixtures;

/**
 * The fixture consumer, wired the same way by N (RollbackTestCase) and by
 * a 0.6.x copy (bin/legacy.php): one ignition, two awaited facts and one
 * listener, all through calls whose 0.6.2 shape N keeps (R2).
 */
final class RbConsumer {

  public const PREFIX = 'ddd_rb';

  public const NAMESPACE_ROOT = 'TangibleDDD\\Tests\\Compat\\Rollback\\Fixtures';

  /** register_start / register_event on a ProcessRunner of either runtime. */
  public static function wire(object $runner): void {
    $runner->register_start(RbOrderSaga::class, RbOrderPlaced::class);
    $runner->register_event(RbPaymentReceived::class);
    $runner->register_event(RbPartShipped::class);
  }

  /** @param callable(string, callable): void $integrationAction the runtime's integration_action() */
  public static function listen(callable $integrationAction): void {
    $integrationAction(RbNote::class, static function (array $payload): void {
      RbJournal::mark('note:' . (string) ($payload['text'] ?? '?'));
    });
  }
}
