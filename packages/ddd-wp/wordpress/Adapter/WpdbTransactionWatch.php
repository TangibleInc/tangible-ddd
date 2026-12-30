<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Adapter;

use TangibleDDD\Runtime\TransactionFailed;
use wpdb;

/**
 * Fails a transaction that MySQL has ended by itself, instead of letting half
 * of it be saved. wpdb hides both ways in which that happens:
 *
 * - The connection is lost. wpdb::query() connects again and repeats the
 *   statement, without an error, on a session that knows nothing of the
 *   transaction.
 * - A deadlock, or on newer MariaDB a row that has changed since it was read.
 *   The whole transaction is rolled back; wpdb::query() returns false, and a
 *   caller that does not look goes on.
 *
 * In both cases what came before is gone, and each later statement would be
 * saved by itself. So every DDD transaction over a wpdb is watched from
 * begin() to commit() or stop():
 *
 * - `query` runs before each statement. It throws TransactionFailed when the
 *   last one ended the transaction; the mysqli handle that the transaction
 *   was opened on still has the error. Work that catches the exception does
 *   not succeed either: commit() throws.
 * - `incompatible_sql_modes` is the one filter wpdb applies while it connects,
 *   before it repeats the statement. There the new session is taken out of
 *   autocommit, so that the repeated statement is not saved.
 * - stop() rolls back what is left and returns the session to autocommit, so
 *   wpdb is usable again.
 *
 * wpdb skips `incompatible_sql_modes` on a server whose sql_mode is empty.
 * There the connection is tested before each statement instead, at the cost of
 * a round trip. A db.php drop-in that does not connect through
 * wpdb::db_connect(), such as HyperDB, has neither: its transaction fails, but
 * the repeated statement is saved.
 *
 * Not seen: a lock wait timeout on a server with innodb_rollback_on_timeout,
 * because the error is the same as without it, and an error that
 * wpdb::check_connection() has cleared before the next statement.
 *
 * @internal
 */
final class WpdbTransactionWatch {

  /** Errors with which the server has rolled back the whole transaction; the session goes on. */
  private const ROLLED_BACK = [
    1213 => 'a deadlock',
    1020 => 'a row has changed since it was read', // MariaDB with innodb_snapshot_isolation, the default since 11.6
  ];

  /** Server has gone away, connection lost during the query, session ended for inactivity (MySQL 8.0.24). */
  private const LOST = [2006, 2013, 4031];

  /** @var \WeakMap<wpdb, self>|null the connections with an open transaction */
  private static ?\WeakMap $watched = null;

  /** @var array<string, bool> database host => whether wpdb applies `incompatible_sql_modes` when it connects to it */
  private static array $announces = [];

  private int $depth = 1;

  /** The error that ended the transaction. */
  private ?int $ended_by = null;

  private function __construct(private readonly \mysqli $handle, private readonly bool $announced) {}

  /**
   * START TRANSACTION, watched from here on. A session that MySQL had ended
   * before is replaced: nothing is lost yet, and wpdb itself reconnects for
   * error 2006 only.
   *
   * @return bool false when wpdb reports a failure
   */
  public static function begin(wpdb $db): bool {
    $started = $db->query('START TRANSACTION') !== false;
    if (!$started && in_array(self::error_of($db->dbh ?? null), self::LOST, true) && $db->check_connection(false)) {
      $started = $db->query('START TRANSACTION') !== false;
    }
    if ($started) {
      self::watch($db);
    }
    return $started;
  }

  /**
   * COMMIT and end the watch.
   *
   * @return bool false when wpdb reports that COMMIT failed; its last_error says why
   * @throws TransactionFailed when MySQL has ended the transaction before
   */
  public static function commit(wpdb $db): bool {
    $watch = self::$watched[$db] ?? null;
    try {
      $committed = $db->query('COMMIT') !== false;
    } finally {
      $ended = self::stop($db);
    }
    return $ended && $watch !== null ? throw $watch->failure() : $committed;
  }

  /**
   * End the watch without a COMMIT.
   *
   * @return bool whether MySQL has ended the transaction; there is nothing to roll back then
   */
  public static function stop(wpdb $db): bool {
    $watch = self::$watched[$db] ?? null;
    if ($watch === null) {
      return false;
    }
    $ended = $watch->has_ended();
    if (--$watch->depth > 0) {
      return $ended;
    }
    unset(self::$watched[$db]);
    if (count(self::$watched) === 0) {
      remove_filter('incompatible_sql_modes', [self::class, 'on_connect']);
      remove_filter('query', [self::class, 'before_query'], PHP_INT_MIN);
    }
    if ($ended) {
      self::run($db->dbh, 'ROLLBACK');
      self::run($db->dbh, 'SET autocommit = 1');
    }
    return $ended;
  }

  /** @internal the `incompatible_sql_modes` filter: some wpdb has just connected */
  public static function on_connect(mixed $modes): mixed {
    foreach (self::$watched ?? [] as $db => $watch) {
      if (self::applied_by($db, 'db_connect')) {
        $watch->ended_by ??= self::LOST[0];
        self::run($db->dbh, 'SET autocommit = 0');
      }
    }
    return $modes;
  }

  /** @internal the `query` filter: a statement of some wpdb is about to run */
  public static function before_query(mixed $sql): mixed {
    foreach (self::$watched ?? [] as $db => $watch) {
      if (!$watch->has_ended() && !$watch->announced && @mysqli_stat($watch->handle) === false) {
        $watch->ended_by = self::LOST[0];
      }
      if ($watch->has_ended() && self::applied_by($db, 'query')) {
        // apply_filters() does not get to remove its entry when a filter throws.
        array_pop($GLOBALS['wp_current_filter']);
        throw $watch->failure();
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

  private static function watch(wpdb $db): void {
    self::$watched ??= new \WeakMap();
    if (isset(self::$watched[$db])) {
      self::$watched[$db]->depth++;
      return;
    }
    $handle = $db->dbh ?? null; // protected, read through wpdb::__get
    if (!$handle instanceof \mysqli || !function_exists('add_filter')) {
      return;
    }
    self::$watched[$db] = new self($handle, self::$announces[(string) $db->dbhost] ??= self::has_sql_mode($handle));
    add_filter('incompatible_sql_modes', [self::class, 'on_connect']);
    add_filter('query', [self::class, 'before_query'], PHP_INT_MIN);
  }

  /** A handle keeps the error of its last statement, also after wpdb has replaced it. */
  private function has_ended(): bool {
    if ($this->ended_by === null) {
      $error = self::error_of($this->handle);
      $this->ended_by = isset(self::ROLLED_BACK[$error]) || in_array($error, self::LOST, true) ? $error : null;
    }
    return $this->ended_by !== null;
  }

  private function failure(): TransactionFailed {
    $reason = self::ROLLED_BACK[$this->ended_by] ?? null;
    return new TransactionFailed($reason !== null
      ? "The database rolled the transaction back: $reason."
      : 'The database connection was lost while a transaction was open, so the transaction failed.', (int) $this->ended_by);
  }

  private static function error_of(mixed $handle): int {
    try {
      return $handle instanceof \mysqli ? mysqli_errno($handle) : 0;
    } catch (\Error) {
      return self::LOST[0]; // the handle was closed
    }
  }

  private static function run(mixed $handle, string $sql): void {
    try {
      $handle instanceof \mysqli && @mysqli_query($handle, $sql);
    } catch (\Error) {
      // The handle was closed: the session is gone, and so is what it had open.
    }
  }

  /**
   * Whether $method, running on $db, applied the current filter. The filters
   * do not say. A query() of a drop-in counts. Its db_connect() does not: it
   * may open one more connection, to a replica for instance.
   */
  private static function applied_by(wpdb $db, string $method): bool {
    foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 8) as $frame) {
      $caller = $frame['object'] ?? null;
      if ($frame['function'] === $method && $caller instanceof wpdb && ($method === 'query' || ($frame['class'] ?? null) === wpdb::class)) {
        return $caller === $db;
      }
    }
    return false;
  }

  /** What a new session of this server starts with. */
  private static function has_sql_mode(\mysqli $handle): bool {
    $result = mysqli_query($handle, 'SELECT @@GLOBAL.sql_mode');
    return $result instanceof \mysqli_result && (string) (mysqli_fetch_row($result)[0] ?? '') !== '';
  }
}
