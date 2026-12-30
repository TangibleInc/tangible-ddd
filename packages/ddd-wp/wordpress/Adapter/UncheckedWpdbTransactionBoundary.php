<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Adapter;

use TangibleDDD\Runtime\ITransactionBoundary;
use Throwable;
use wpdb;

/**
 * The 0.6 transaction behaviour of TransactionMiddleware, as an
 * ITransactionBoundary, so the legacy class can be the R2 subclass of the core
 * TransactionalCommandMiddleware without changing what it does (register 1.4):
 *
 * - START TRANSACTION / COMMIT results are NOT checked (0.6
 *   TransactionMiddleware.php:39,43), with one exception since 0.9.8: a
 *   connection lost on the way throws TransactionFailed, where 0.6 saved
 *   half of the command and reported success (WpdbConnectionWatch);
 * - on a throw it issues ROLLBACK, ignores any rollback error, and rethrows
 *   the original;
 * - no nesting policy: a nested run issues its own START/COMMIT, which MySQL
 *   treats as an implicit commit, exactly as 0.6 did.
 *
 * @internal Only TransactionMiddleware uses it. The checked WordPress
 *   boundary for new wiring is WpdbTransactionBoundary; both count their
 *   open transactions in WpdbTransactionDepth.
 */
final class UncheckedWpdbTransactionBoundary implements ITransactionBoundary {

  private int $depth = 0;

  public function __construct(private readonly wpdb $wpdb) {}

  public function run(callable $work): mixed {
    $this->depth++;
    // Shared per-request count: the checked boundary (process saves) sees a
    // legacy command transaction as open and joins it (WpdbTransactionDepth).
    WpdbTransactionDepth::enter();
    $watching = false;
    try {
      $this->wpdb->query('START TRANSACTION');
      WpdbConnectionWatch::start($this->wpdb);
      $watching = true;

      $result = $work();

      $watching = false;
      WpdbConnectionWatch::commit($this->wpdb);

      return $result;
    } catch (Throwable $e) {
      if (!$watching || !WpdbConnectionWatch::stop($this->wpdb)) {
        try {
          $this->wpdb->query('ROLLBACK');
        } catch (Throwable) {
          // Ignored, as in 0.6.
        }
      }
      throw $e;
    } finally {
      $this->depth--;
      WpdbTransactionDepth::leave();
    }
  }

  public function is_active(): bool {
    return $this->depth > 0;
  }
}
