<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\V8;

use PHPUnit\Framework\Attributes\DataProvider;
use TangibleDDD\Runtime\TransactionFailed;
use TangibleDDD\WordPress\Adapter\UncheckedWpdbTransactionBoundary;
use TangibleDDD\WordPress\Adapter\WpdbConnectionWatch;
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
    self::assertSame('1', $this->wpdb->get_var('SELECT @@SESSION.autocommit'));
    self::assertFalse(has_filter('query', [WpdbConnectionWatch::class, 'before_query']));
    self::assertFalse(has_filter('incompatible_sql_modes', [WpdbConnectionWatch::class, 'on_connect']));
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
    $announces = new \ReflectionProperty(WpdbConnectionWatch::class, 'announces');
    $before = $announces->getValue();
    $announces->setValue(null, [mysqli_get_host_info($this->wpdb->dbh) => false]);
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

  /** A db.php that manages several connections changes the handle as it likes. */
  public function test_a_wpdb_that_connects_in_its_own_way_is_left_alone(): void {
    $own = new class(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST) extends \wpdb {
      public function db_connect($allow_bail = true) {
        return parent::db_connect($allow_bail);
      }
    };
    (new WpdbTransactionBoundary(wpdb: $own))->run(static function (): void {
      self::assertFalse(has_filter('query', [WpdbConnectionWatch::class, 'before_query']));
    });
    $own->close();
  }
}
