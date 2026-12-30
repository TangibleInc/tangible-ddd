<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\V8;

use PHPUnit\Framework\Attributes\DataProvider;
use TangibleDDD\Runtime\TransactionFailed;
use TangibleDDD\WordPress\Adapter\UncheckedWpdbTransactionBoundary;
use TangibleDDD\WordPress\Adapter\WpdbTransactionWatch;
use TangibleDDD\WordPress\Adapter\WpdbHostConnection;
use TangibleDDD\WordPress\Adapter\WpdbTransactionBoundary;

/**
 * MySQL drops the connection while a transaction is open. wpdb reconnects by
 * itself, and the new connection knows nothing of the transaction.
 */
final class WpLostConnectionTest extends V8TestCase {

  /** Set by the work of a test; an arrow function would only set its own copy of a variable. */
  private mixed $noted = null;

  protected function setUp(): void {
    parent::setUp();
    $this->wpdb->query("CREATE TABLE `{$this->table('lost')}` (step VARCHAR(20) NOT NULL) ENGINE=InnoDB");
  }

  /** @return iterable<string, array{\Closure(callable): mixed}> the three ways a transaction is opened */
  public static function transactions(): iterable {
    yield 'the checked boundary' => [static fn (callable $work): mixed => (new WpdbTransactionBoundary())->run($work)];
    yield 'the command bus' => [static fn (callable $work): mixed => (new UncheckedWpdbTransactionBoundary($GLOBALS['wpdb']))->run($work)];
    yield 'the host connection' => [static function (callable $work): mixed {
      (new WpdbHostConnection())->begin();
      try {
        $result = $work();
      } catch (\Throwable $e) {
        (new WpdbHostConnection())->rollback();
        throw $e;
      }
      (new WpdbHostConnection())->commit();
      return $result;
    }];
  }

  private function write(string $step): void {
    $this->wpdb->insert($this->table('lost'), ['step' => $step]);
  }

  /** Another connection. A wpdb that could not connect says nothing and answers every query with no rows. */
  private function another(): \wpdb {
    $db = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    return $db->check_connection(false) ? $db : throw new \RuntimeException('could not open a second MySQL connection');
  }

  /** End WordPress' connection from the server's side and wait until it is gone. */
  private function cut(): void {
    $id = (int) mysqli_thread_id($this->wpdb->dbh);
    $admin = $this->another();
    $admin->query("KILL $id");
    for ($i = 0; $i < 100 && $admin->get_var("SELECT ID FROM information_schema.PROCESSLIST WHERE ID = $id") !== null; $i++) {
      usleep(20000);
    }
    $admin->close();
  }

  /** @return list<string> what is committed, as another connection sees it */
  private function saved(): array {
    $other = $this->another();
    $steps = $other->get_col("SELECT step FROM `{$this->table('lost')}`");
    $other->close();
    return $steps;
  }

  private function failure(callable $run): ?\Throwable {
    try {
      $run();
    } catch (\Throwable $e) {
      return $e;
    }
    return null;
  }

  /** @param \Closure(callable): mixed $transaction */
  private function assert_usable(\Closure $transaction): void {
    self::assertFalse(doing_filter('query'), 'the throw left no filter behind on the stack of WordPress');
    self::assertSame('1', $this->wpdb->get_var('SELECT @@SESSION.autocommit'));
    self::assertFalse(has_filter('query', [WpdbTransactionWatch::class, 'before_query']));
    self::assertFalse(has_filter('incompatible_sql_modes', [WpdbTransactionWatch::class, 'on_connect']));
    $transaction(fn () => $this->write('next'));
    self::assertSame(['next'], $this->saved());
  }

  /** @param \Closure(callable): mixed $transaction */
  #[DataProvider('transactions')]
  public function test_nothing_is_saved_and_the_transaction_fails(\Closure $transaction): void {
    $failure = $this->failure(fn () => $transaction(function (): void {
      $this->write('before');
      $this->cut();
      $this->write('after');
      $this->noted = 'one statement more';
      $this->write('later');
      $this->noted = 'went on';
    }));

    self::assertInstanceOf(TransactionFailed::class, $failure);
    self::assertStringContainsString('connection was lost', $failure->getMessage());
    self::assertSame('one statement more', $this->noted, 'the work stops at its next statement');
    self::assertSame([], $this->saved());
    $this->assert_usable($transaction);
  }

  /** @param \Closure(callable): mixed $transaction */
  #[DataProvider('transactions')]
  public function test_a_loss_only_the_commit_meets_is_a_failure_too(\Closure $transaction): void {
    $failure = $this->failure(fn () => $transaction(function (): void {
      $this->write('before');
      $this->cut();
    }));

    self::assertInstanceOf(TransactionFailed::class, $failure);
    self::assertSame([], $this->saved());
    $this->assert_usable($transaction);
  }

  /** @param \Closure(callable): mixed $transaction */
  #[DataProvider('transactions')]
  public function test_work_that_swallows_the_failure_does_not_succeed(\Closure $transaction): void {
    $failure = $this->failure(fn () => $transaction(function (): void {
      $this->write('before');
      $this->cut();
      foreach (['a', 'b', 'c'] as $step) {
        $this->failure(fn () => $this->write($step));
      }
    }));

    self::assertInstanceOf(TransactionFailed::class, $failure);
    self::assertSame([], $this->saved());
    $this->assert_usable($transaction);
  }

  /** @param \Closure(callable): mixed $transaction */
  #[DataProvider('transactions')]
  public function test_an_exception_of_the_work_itself_is_the_one_that_surfaces(\Closure $transaction): void {
    $failure = $this->failure(fn () => $transaction(function (): void {
      $this->write('before');
      $this->cut();
      throw new \DomainException('business');
    }));

    self::assertInstanceOf(\DomainException::class, $failure);
    self::assertSame([], $this->saved());
    $this->assert_usable($transaction);
  }

  /** @param \Closure(callable): mixed $transaction */
  #[DataProvider('transactions')]
  public function test_a_connection_lost_before_the_transaction_costs_nothing(\Closure $transaction): void {
    $this->cut();
    $this->assert_usable($transaction);
  }

  /**
   * wpdb repeats the COMMIT on the new connection, where it succeeds.
   *
   * @param \Closure(callable): mixed $transaction
   */
  #[DataProvider('transactions')]
  public function test_a_connection_that_dies_during_the_commit_is_a_failure(\Closure $transaction): void {
    $id = (int) mysqli_thread_id($this->wpdb->dbh);
    $slow = static fn (string $sql): string => $sql === 'COMMIT' ? "SELECT IF(CONNECTION_ID() = $id, SLEEP(10), 0)" : $sql;
    $killer = 'usleep(500000); [, $host, $user, $password, $id] = $argv; [$host, $port] = explode(":", "$host:3306");'
      . ' mysqli_connect($host, $user, $password, "", (int) $port)->query("KILL $id");';

    $failure = $this->failure(fn () => $transaction(function () use ($slow, $killer): void {
      $this->write('before');
      add_filter('query', $slow);
      $this->noted = proc_open([PHP_BINARY, '-r', $killer, '--', DB_HOST, DB_USER, DB_PASSWORD, (string) mysqli_thread_id($this->wpdb->dbh)], [], $pipes);
    }));
    remove_filter('query', $slow);
    proc_close($this->noted);

    self::assertInstanceOf(TransactionFailed::class, $failure);
    self::assertSame([], $this->saved());
    $this->assert_usable($transaction);
  }

  /**
   * Some losses only make the statement fail: wpdb reconnects for error 2006
   * alone. The command bus has never looked at the result of its COMMIT.
   */
  public function test_a_commit_refused_because_the_session_was_ended_is_a_failure(): void {
    $ended = static fn (string $sql): string => $sql === 'COMMIT' ? "SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = 4031, MESSAGE_TEXT = 'disconnected because of inactivity'" : $sql;
    add_filter('query', $ended);
    $suppressed = $this->wpdb->suppress_errors(true);
    $failure = $this->failure(fn () => (new UncheckedWpdbTransactionBoundary($this->wpdb))->run(fn () => $this->write('before')));
    $this->wpdb->suppress_errors($suppressed);
    remove_filter('query', $ended);
    $this->cut(); // as the server has done by then

    self::assertInstanceOf(TransactionFailed::class, $failure);
    self::assertSame([], $this->saved());
    $this->assert_usable((new UncheckedWpdbTransactionBoundary($this->wpdb))->run(...));
  }

  /** The command bus does not refuse a command inside a command: 0.6 did not. */
  public function test_a_loss_in_a_command_inside_a_command_fails_both(): void {
    $bus = new UncheckedWpdbTransactionBoundary($this->wpdb);
    $outer = $this->failure(fn () => $bus->run(function () use ($bus): void {
      $this->noted = $this->failure(fn () => $bus->run(function (): void {
        $this->write('before');
        $this->cut();
        $this->write('after');
      }));
    }));

    self::assertInstanceOf(TransactionFailed::class, $this->noted);
    self::assertInstanceOf(TransactionFailed::class, $outer);
    self::assertSame([], $this->saved());
    $this->assert_usable($bus->run(...));
  }

  public function test_a_session_that_idles_too_long_during_a_slow_call_is_a_loss(): void {
    $failure = $this->failure(fn () => (new WpdbTransactionBoundary())->run(function (): void {
      $this->wpdb->query('SET SESSION wait_timeout = 1');
      $this->write('before');
      sleep(2);
      $this->write('after');
    }));

    self::assertInstanceOf(TransactionFailed::class, $failure);
    self::assertSame([], $this->saved());
  }

  public function test_a_loss_inside_a_savepoint_fails_the_whole_transaction(): void {
    $boundary = new WpdbTransactionBoundary(\TangibleDDD\Runtime\NestedPolicy::Savepoint);
    $failure = $this->failure(fn () => $boundary->run(function () use ($boundary): void {
      $this->write('outer');
      $inner = $this->failure(fn () => $boundary->run(function (): void {
        $this->cut();
        throw new \DomainException('inner');
      }));
      self::assertInstanceOf(\DomainException::class, $inner);
    }));

    self::assertInstanceOf(TransactionFailed::class, $failure);
    self::assertSame([], $this->saved());
  }

  /** WordPress asks for `incompatible_sql_modes` when any wpdb connects, and not at all when the server's sql_mode is empty. */
  public function test_a_server_without_an_sql_mode_is_asked_before_each_statement(): void {
    $announces = new \ReflectionProperty(WpdbTransactionWatch::class, 'announces');
    $before = $announces->getValue();
    $announces->setValue(null, [DB_HOST => false]);
    try {
      $failure = $this->failure(fn () => (new WpdbTransactionBoundary())->run(function (): void {
        remove_all_filters('incompatible_sql_modes');
        $this->write('before');
        $this->cut();
        $this->write('after');
      }));
    } finally {
      $announces->setValue(null, $before);
    }

    self::assertInstanceOf(TransactionFailed::class, $failure);
    self::assertSame([], $this->saved());
  }

  public function test_other_connections_and_failed_statements_are_not_a_loss(): void {
    $suppressed = $this->wpdb->suppress_errors(true);
    (new WpdbTransactionBoundary())->run(function (): void {
      $this->write('one');
      self::assertSame([], $this->saved());
      self::assertFalse($this->wpdb->query('SELECT no_such_column'));
      $this->write('two');
    });
    $this->wpdb->suppress_errors($suppressed);

    self::assertSame(['one', 'two'], $this->saved());
  }

  /** A db.php can wrap db_connect() without changing it, as W3 Total Cache does. */
  public function test_a_wpdb_that_wraps_db_connect_is_covered(): void {
    $plain = $this->wpdb;
    $this->wpdb = new class(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST) extends \wpdb {
      public function db_connect($allow_bail = true) {
        return parent::db_connect($allow_bail);
      }
    };
    try {
      $failure = $this->failure(fn () => (new WpdbTransactionBoundary(wpdb: $this->wpdb))->run(function (): void {
        $this->write('before');
        $this->cut();
        $this->write('after');
      }));
    } finally {
      $this->wpdb->close();
      $this->wpdb = $plain;
    }

    self::assertInstanceOf(TransactionFailed::class, $failure);
    self::assertSame([], $this->saved());
  }

  /** HyperDB has a query() and a db_connect() of its own. The repeated statement cannot be stopped there, the rest can. */
  public function test_a_wpdb_with_its_own_query_stops_after_the_statement_that_met_the_loss(): void {
    $plain = $this->wpdb;
    $this->wpdb = new class(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST) extends \wpdb {
      public function query($query) {
        $query = apply_filters('query', $query);
        $done = @mysqli_query($this->dbh, $query);
        if (mysqli_errno($this->dbh) === 2006) {
          $this->dbh = (new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST))->dbh;
          $done = mysqli_query($this->dbh, $query);
        }
        return $done === false ? false : 1;
      }
    };
    $insert = fn (string $step) => $this->wpdb->query("INSERT INTO `{$this->table('lost')}` VALUES ('$step')");
    try {
      $failure = $this->failure(fn () => (new WpdbTransactionBoundary(wpdb: $this->wpdb))->run(function () use ($insert): void {
        $insert('before');
        $this->cut();
        $insert('after');
        $insert('later');
      }));
    } finally {
      $this->wpdb->close();
      $this->wpdb = $plain;
    }

    self::assertInstanceOf(TransactionFailed::class, $failure);
    self::assertSame(['after'], $this->saved());
  }

  /** MariaDB 11.6 and newer: a row that has changed since the transaction read it (innodb_snapshot_isolation). */
  public function test_a_changed_row_that_ended_the_transaction_is_not_ignored(): void {
    $suppressed = $this->wpdb->suppress_errors(true);
    $failure = $this->failure(fn () => (new WpdbTransactionBoundary())->run(function (): void {
      $this->write('before');
      $this->wpdb->query("SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = 1020, MESSAGE_TEXT = 'Record has changed since last read'");
      $this->write('after');
    }));
    $this->wpdb->suppress_errors($suppressed);

    self::assertInstanceOf(TransactionFailed::class, $failure);
    self::assertSame(1020, $failure->getCode());
    self::assertSame([], $this->saved());
  }

  public function test_the_command_bus_does_not_run_without_its_transaction(): void {
    $refused = static fn (string $sql): string => $sql === 'START TRANSACTION' ? "SIGNAL SQLSTATE '08S01' SET MYSQL_ERRNO = 1053, MESSAGE_TEXT = 'Server shutdown in progress'" : $sql;
    add_filter('query', $refused);
    $suppressed = $this->wpdb->suppress_errors(true);
    $failure = $this->failure(fn () => (new UncheckedWpdbTransactionBoundary($this->wpdb))->run(fn () => $this->write('unprotected')));
    $this->wpdb->suppress_errors($suppressed);
    remove_filter('query', $refused);

    self::assertInstanceOf(TransactionFailed::class, $failure);
    self::assertSame([], $this->saved());
    $this->assert_usable((new UncheckedWpdbTransactionBoundary($this->wpdb))->run(...));
  }

  /** A db.php that reads from a replica changes the handle between statements. */
  public function test_a_statement_on_another_handle_does_not_fail_the_transaction(): void {
    $primary = $this->wpdb->dbh;
    $replica = $this->another();
    (new WpdbTransactionBoundary())->run(function () use ($primary, $replica): void {
      $this->write('one');
      $this->wpdb->dbh = $replica->dbh;
      self::assertSame('1', $this->wpdb->get_var('SELECT 1'));
      $this->wpdb->dbh = $primary;
      $this->write('two');
    });
    $replica->close();

    self::assertSame(['one', 'two'], $this->saved());
  }

  public function test_the_transaction_of_another_connection_can_still_end(): void {
    $other = new WpdbHostConnection($this->another());
    $insert = fn (string $step) => $other->execute("INSERT INTO `{$this->table('lost')}` VALUES (?)", [$step]);
    $failure = $this->failure(fn () => (new UncheckedWpdbTransactionBoundary($this->wpdb))->run(function () use ($other, $insert): void {
      $other->begin();
      $insert('kept');
      $this->cut();
      $this->failure(fn () => $this->write('after'));
      $this->failure(fn () => $this->write('later'));
      $insert('kept too');
      $other->commit();
      $other->begin();
      $insert('undone');
      $other->rollback();
    }));

    self::assertInstanceOf(TransactionFailed::class, $failure);
    self::assertSame(['kept', 'kept too'], $this->saved());
  }

  /** MySQL has rolled back the whole transaction, not the one statement that returns false. */
  #[DataProvider('transactions')]
  public function test_a_deadlock_nobody_looked_at_fails_the_transaction(\Closure $transaction): void {
    $rows = $this->table('dead');
    $this->wpdb->query("CREATE TABLE `$rows` (id INT PRIMARY KEY, v INT NOT NULL) ENGINE=InnoDB");
    $this->wpdb->query("INSERT INTO `$rows` VALUES (1, 0), (2, 0)");
    $other = $this->another()->dbh;
    $suppressed = $this->wpdb->suppress_errors(true);
    $failure = $this->failure(fn () => $transaction(function () use ($rows, $other): void {
      $this->write('before');
      $this->wpdb->query("UPDATE `$rows` SET v = 1 WHERE id = 1");
      mysqli_query($other, 'START TRANSACTION');
      for ($i = 10; $i < 60; $i++) { // the transaction that changed less is the victim
        mysqli_query($other, "INSERT INTO `$rows` VALUES ($i, 0)");
      }
      mysqli_query($other, "UPDATE `$rows` SET v = 2 WHERE id = 2");
      mysqli_query($other, "UPDATE `$rows` SET v = 2 WHERE id = 1", MYSQLI_ASYNC);
      usleep(300000);
      $this->noted = $this->wpdb->query("UPDATE `$rows` SET v = 1 WHERE id = 2");
      $this->write('after');
    }));
    $this->wpdb->suppress_errors($suppressed);
    mysqli_reap_async_query($other);
    mysqli_query($other, 'ROLLBACK');
    mysqli_close($other);

    self::assertFalse($this->noted, 'the deadlock');
    self::assertInstanceOf(TransactionFailed::class, $failure);
    self::assertSame(1213, $failure->getCode());
    self::assertSame([], $this->saved());
    $this->assert_usable($transaction);
  }

  /** PHP 8.4 reports a session that MySQL ended for inactivity as 4031, for which wpdb does not reconnect. */
  #[DataProvider('transactions')]
  public function test_a_session_ended_before_the_transaction_is_replaced(\Closure $transaction): void {
    $ended = static function (string $sql) use (&$ended): string {
      if ($sql !== 'START TRANSACTION') {
        return $sql;
      }
      remove_filter('query', $ended);
      return "SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = 4031, MESSAGE_TEXT = 'disconnected because of inactivity'";
    };
    add_filter('query', $ended);
    $suppressed = $this->wpdb->suppress_errors(true);
    $transaction(fn () => $this->write('one'));
    $this->failure(fn () => $transaction(function (): void {
      $this->write('undone');
      throw new \DomainException('business');
    }));
    $this->wpdb->suppress_errors($suppressed);

    self::assertSame(['one'], $this->saved());
  }

  public function test_the_command_bus_does_not_ignore_a_refused_commit(): void {
    $refused = static fn (string $sql): string => $sql === 'COMMIT' ? "SIGNAL SQLSTATE '70100' SET MYSQL_ERRNO = 1317, MESSAGE_TEXT = 'Query execution was interrupted'" : $sql;
    add_filter('query', $refused);
    $suppressed = $this->wpdb->suppress_errors(true);
    $failure = $this->failure(fn () => (new UncheckedWpdbTransactionBoundary($this->wpdb))->run(fn () => $this->write('before')));
    $this->wpdb->suppress_errors($suppressed);
    remove_filter('query', $refused);

    self::assertInstanceOf(TransactionFailed::class, $failure);
    self::assertStringContainsString('interrupted', $failure->getMessage());
    self::assertSame([], $this->saved());
    $this->assert_usable((new UncheckedWpdbTransactionBoundary($this->wpdb))->run(...));
  }

  public function test_a_handle_closed_by_the_work_is_a_loss(): void {
    $failure = $this->failure(fn () => (new WpdbTransactionBoundary())->run(function (): void {
      $this->write('before');
      mysqli_close($this->wpdb->dbh);
    }));
    $this->wpdb->db_connect(); // wpdb cannot use a closed handle, with or without a transaction

    self::assertInstanceOf(TransactionFailed::class, $failure);
    self::assertSame([], $this->saved());
    $this->assert_usable((new WpdbTransactionBoundary())->run(...));
  }
}
