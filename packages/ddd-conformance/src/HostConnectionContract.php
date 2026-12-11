<?php

declare(strict_types=1);

namespace TangibleDDD\Conformance;

use PHPUnit\Framework\TestCase;
use TangibleDDD\Runtime\IHostConnection;

/**
 * The IHostConnection contract on MySQL 8 and MariaDB 10.6+, for any
 * implementation: PdoConnection, WpdbHostConnection, or the adapter a
 * WordPress consumer supplies through IProvidesHostConnection (a Doctrine
 * DBAL one, for instance). The framework's stores rely on every rule here;
 * a connection that breaks one loses or duplicates rows without an error.
 *
 * A host extends this case and returns the connection under test from
 * connection(), on a database where it may create and drop a scratch table.
 * Each test starts with an empty scratch table and no open transaction.
 */
abstract class HostConnectionContract extends TestCase {

  private ?IHostConnection $db = null;

  /** The connection under test. Called once per test. */
  abstract protected function connection(): IHostConnection;

  /** The scratch table's name; override when the default could collide. */
  protected function table(): string {
    return 'ddd_host_connection_contract';
  }

  protected function setUp(): void {
    parent::setUp();
    $this->db = $this->connection();
    $this->db->execute("DROP TABLE IF EXISTS `{$this->table()}`");
    $this->db->execute(
      "CREATE TABLE `{$this->table()}` (
         id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
         k VARCHAR(32) NOT NULL,
         n INT NULL,
         UNIQUE KEY uniq_k (k)
       ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
  }

  protected function tearDown(): void {
    if ($this->db !== null) {
      if ($this->db->in_transaction()) {
        $this->db->rollback();
      }
      $this->db->execute("DROP TABLE IF EXISTS `{$this->table()}`");
    }
    $this->db = null;
    parent::tearDown();
  }

  private function db(): IHostConnection {
    self::assertNotNull($this->db, 'setUp() did not run');
    return $this->db;
  }

  private function insert(string $k, ?int $n = null): void {
    $this->db()->execute("INSERT INTO `{$this->table()}` (k, n) VALUES (?, ?)", [$k, $n]);
  }

  /** @return list<string> */
  private function keys(): array {
    return array_map(
      static fn (array $row): string => (string) $row['k'],
      $this->db()->fetch_all("SELECT k FROM `{$this->table()}` ORDER BY id")
    );
  }

  public function test_execute_returns_affected_rows_and_last_insert_id_the_new_id(): void {
    $this->insert('a');
    $first = $this->db()->last_insert_id();
    $this->insert('b');

    self::assertSame((string) ((int) $first + 1), $this->db()->last_insert_id());
    self::assertSame(2, $this->db()->execute("UPDATE `{$this->table()}` SET n = 1"));
    self::assertSame(0, $this->db()->execute("UPDATE `{$this->table()}` SET n = 1 WHERE k = ?", ['none']));
  }

  public function test_fetch_all_returns_a_list_of_column_keyed_rows(): void {
    $this->insert('a', 1);
    $this->insert('b', 2);

    $rows = $this->db()->fetch_all("SELECT k, n FROM `{$this->table()}` ORDER BY id");

    self::assertTrue(array_is_list($rows));
    self::assertSame(['a', 'b'], array_map(static fn (array $r) => (string) $r['k'], $rows));
    self::assertSame([1, 2], array_map(static fn (array $r) => (int) $r['n'], $rows));
    self::assertSame([], $this->db()->fetch_all("SELECT k FROM `{$this->table()}` WHERE k = ?", ['none']));
  }

  public function test_fetch_one_returns_the_first_row_or_null(): void {
    $this->insert('a', 1);

    self::assertSame('a', (string) ($this->db()->fetch_one("SELECT k FROM `{$this->table()}` WHERE n = ?", [1])['k'] ?? ''));
    self::assertNull($this->db()->fetch_one("SELECT k FROM `{$this->table()}` WHERE n = ?", [9]));
  }

  public function test_named_parameters_bind_by_name(): void {
    $this->db()->execute("INSERT INTO `{$this->table()}` (k, n) VALUES (:k, :n)", ['k' => 'a', 'n' => 5]);

    self::assertSame(5, (int) ($this->db()->fetch_one("SELECT n FROM `{$this->table()}` WHERE k = :k", ['k' => 'a'])['n'] ?? 0));
  }

  public function test_int_parameters_bind_as_integers_so_limit_placeholders_work(): void {
    foreach (['a', 'b', 'c'] as $k) {
      $this->insert($k);
    }

    self::assertCount(2, $this->db()->fetch_all("SELECT k FROM `{$this->table()}` ORDER BY id LIMIT ?", [2]));
  }

  public function test_null_binds_as_null_and_bool_as_zero_or_one(): void {
    $this->insert('a', null);
    $this->db()->execute("INSERT INTO `{$this->table()}` (k, n) VALUES (?, ?)", ['b', true]);

    self::assertNull($this->db()->fetch_one("SELECT n FROM `{$this->table()}` WHERE k = 'a'")['n'] ?? null);
    self::assertSame(1, (int) ($this->db()->fetch_one("SELECT n FROM `{$this->table()}` WHERE k = 'b'")['n'] ?? 0));
  }

  public function test_strings_bind_as_strings_even_when_numeric(): void {
    $this->insert('007');

    self::assertSame(['007'], $this->keys());
  }

  public function test_quotes_and_percent_signs_in_values_are_stored_verbatim(): void {
    $this->insert("it's 100% ?");

    self::assertSame(["it's 100% ?"], $this->keys());
  }

  public function test_a_failed_statement_throws(): void {
    $this->expectException(\Throwable::class);
    $this->db()->execute('SELECT * FROM `ddd_host_connection_contract_missing_table`');
  }

  public function test_commit_keeps_the_writes(): void {
    $this->db()->begin();
    self::assertTrue($this->db()->in_transaction());
    $this->insert('a');
    $this->db()->commit();

    self::assertFalse($this->db()->in_transaction());
    self::assertSame(['a'], $this->keys());
  }

  public function test_rollback_discards_the_writes(): void {
    $this->db()->begin();
    $this->insert('a');
    $this->db()->rollback();

    self::assertFalse($this->db()->in_transaction());
    self::assertSame([], $this->keys());
  }

  public function test_begin_inside_an_open_transaction_throws_and_leaves_it_open(): void {
    $this->db()->begin();
    $this->insert('a');

    try {
      $this->db()->begin();
      self::fail('begin() inside an open transaction must throw');
    } catch (\Throwable $e) {
      if ($e instanceof \PHPUnit\Framework\AssertionFailedError) {
        throw $e;
      }
    }

    self::assertTrue($this->db()->in_transaction(), 'the open transaction is neither committed nor closed');
    $this->db()->rollback();
    self::assertSame([], $this->keys(), 'nothing was committed implicitly');
  }

  public function test_a_unique_key_violation_is_a_duplicate_key(): void {
    $this->insert('a');
    try {
      $this->insert('a');
      self::fail('a duplicate unique key must throw');
    } catch (\Throwable $e) {
      if ($e instanceof \PHPUnit\Framework\AssertionFailedError) {
        throw $e;
      }
      self::assertTrue($this->db()->is_duplicate_key($e));
      self::assertTrue($this->db()->is_duplicate_key(new \RuntimeException('wrapped', 0, $e)), 'found anywhere in the previous chain');
    }
  }

  public function test_a_not_null_violation_is_not_a_duplicate_key(): void {
    // SQLSTATE class 23000 also covers this (MySQL 1048); only 1062 is a
    // duplicate key, or insert_ignited() would drop an ignition silently.
    try {
      $this->db()->execute("INSERT INTO `{$this->table()}` (k) VALUES (?)", [null]);
      self::fail('NULL into a NOT NULL column must throw');
    } catch (\Throwable $e) {
      if ($e instanceof \PHPUnit\Framework\AssertionFailedError) {
        throw $e;
      }
      self::assertFalse($this->db()->is_duplicate_key($e));
    }
    self::assertFalse($this->db()->is_duplicate_key(new \RuntimeException('not a database error')));
  }
}
