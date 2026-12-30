<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Adapter;

use TangibleDDD\Runtime\TransactionFailed;
use wpdb;

/**
 * Fails a transaction whose database connection is lost, instead of letting
 * half of it be saved.
 *
 * When MySQL has dropped the connection, wpdb::query() connects again and
 * repeats the statement, without an error. The new connection knows nothing
 * of the transaction: MySQL has rolled back what came before, and each later
 * statement would be saved by itself.
 *
 * Every DDD transaction over a wpdb is watched from START TRANSACTION to its
 * end:
 *
 * - `incompatible_sql_modes` is the one filter wpdb applies while it
 *   connects, before it repeats the statement. There the new session is taken
 *   out of autocommit, so that nothing in it is saved, and the loss is noted.
 * - `query` runs before each statement and throws TransactionFailed once the
 *   connection was lost, so the work stops. Work that catches it does not
 *   succeed either: commit() throws.
 * - stop() rolls the new session back and returns it to autocommit, so wpdb
 *   is usable again.
 *
 * wpdb skips the first filter on a server whose sql_mode is empty. There the
 * connection is tested before each statement instead, at the cost of a round
 * trip.
 *
 * A wpdb with a db_connect() of its own (a db.php drop-in such as HyperDB) is
 * not watched: it may change its handle from one statement to the next.
 *
 * @internal
 */
final class WpdbConnectionWatch {

  /** Server has gone away, connection lost during the query, disconnected for inactivity (MySQL 8.0.24). */
  private const GONE = [2006, 2013, 4031];

  /** @var \WeakMap<wpdb, self>|null the connections with an open transaction */
  private static ?\WeakMap $watched = null;

  /** @var array<string, bool> server => whether wpdb applies `incompatible_sql_modes` when it connects to it */
  private static array $announces = [];

  private int $depth = 1;

  private bool $lost = false;

  private function __construct(private readonly \mysqli $handle, private readonly bool $announced) {}

  /** START TRANSACTION has succeeded on $db. A nested start is counted. */
  public static function start(wpdb $db): void {
    self::$watched ??= new \WeakMap();
    if (isset(self::$watched[$db])) {
      self::$watched[$db]->depth++;
      return;
    }
    $handle = $db->dbh ?? null; // protected, read through wpdb::__get
    if (!$handle instanceof \mysqli || !function_exists('add_filter')
      || (new \ReflectionMethod($db, 'db_connect'))->class !== wpdb::class) {
      return;
    }
    self::$watched[$db] = new self($handle, self::$announces[mysqli_get_host_info($handle)] ??= self::has_sql_mode($handle));
    add_filter('incompatible_sql_modes', [self::class, 'on_connect']);
    add_filter('query', [self::class, 'before_query'], PHP_INT_MIN);
  }

  /**
   * COMMIT and end the watch.
   *
   * @return bool false when wpdb reports that COMMIT failed; its last_error says why
   * @throws TransactionFailed when the connection was lost since the transaction started
   */
  public static function commit(wpdb $db): bool {
    try {
      $committed = $db->query('COMMIT') !== false;
    } finally {
      $lost = self::stop($db);
    }
    return $lost ? throw self::failure() : $committed;
  }

  /**
   * End the watch without a COMMIT.
   *
   * @return bool whether the connection was lost; the transaction is then gone, and there is nothing to roll back
   */
  public static function stop(wpdb $db): bool {
    $watch = self::$watched[$db] ?? null;
    if ($watch === null) {
      return false;
    }
    $lost = $watch->is_lost($db);
    if (--$watch->depth > 0) {
      return $lost;
    }
    unset(self::$watched[$db]);
    if (count(self::$watched) === 0) {
      remove_filter('incompatible_sql_modes', [self::class, 'on_connect']);
      remove_filter('query', [self::class, 'before_query'], PHP_INT_MIN);
    }
    if ($db->dbh instanceof \mysqli && $db->dbh !== $watch->handle) {
      @mysqli_query($db->dbh, 'ROLLBACK');
      @mysqli_query($db->dbh, 'SET autocommit = 1');
    }
    return $lost;
  }

  /** @internal the `incompatible_sql_modes` filter: some wpdb has just connected */
  public static function on_connect(mixed $modes): mixed {
    foreach (self::$watched ?? [] as $db => $watch) {
      if ($db->dbh instanceof \mysqli && $db->dbh !== $watch->handle) {
        $watch->lost = true;
        mysqli_query($db->dbh, 'SET autocommit = 0');
      }
    }
    return $modes;
  }

  /** @internal the `query` filter: a statement is about to run */
  public static function before_query(mixed $sql): mixed {
    foreach (self::$watched ?? [] as $db => $watch) {
      // mysqli_stat() asks the server without a statement, so ROW_COUNT() and the like stay as they are.
      if ($watch->is_lost($db) || (!$watch->announced && @mysqli_stat($watch->handle) === false)) {
        $watch->lost = true;
        throw self::failure();
      }
    }
    return $sql;
  }

  /** @internal test seam */
  public static function reset_for_tests(): void {
    foreach (self::$watched ?? [] as $db => $watch) {
      $watch->depth = 1;
      self::stop($db);
    }
  }

  private function is_lost(wpdb $db): bool {
    return $this->lost = $this->lost || $db->dbh !== $this->handle || in_array(mysqli_errno($this->handle), self::GONE, true);
  }

  /** What a new session of this server starts with. */
  private static function has_sql_mode(\mysqli $handle): bool {
    $result = mysqli_query($handle, 'SELECT @@GLOBAL.sql_mode');
    return $result instanceof \mysqli_result && (string) (mysqli_fetch_row($result)[0] ?? '') !== '';
  }

  private static function failure(): TransactionFailed {
    return new TransactionFailed('The database connection was lost while a transaction was open, so the transaction failed.');
  }
}
