<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Unit\WordPress\Adapter;

use PHPUnit\Framework\TestCase;
use TangibleDDD\IncorrectUsage;
use TangibleDDD\Runtime\NestedTransactionRejected;
use TangibleDDD\Tests\Fakes\FakeDDDConfig;
use TangibleDDD\Tests\Fakes\FakeHostConnectionConfig;
use TangibleDDD\Tests\Fakes\RecordingHostConnection;
use TangibleDDD\Tests\Fakes\SqlRecordingWpdb;
use TangibleDDD\WordPress\Adapter\UncheckedWpdbTransactionBoundary;
use TangibleDDD\WordPress\Adapter\WpdbHostConnection;
use TangibleDDD\WordPress\Adapter\WpdbQueryFailed;
use TangibleDDD\WordPress\Adapter\WpdbTransactionDepth;

/** IHostConnection over $wpdb: placeholders rewritten for wpdb::prepare(), errors thrown, depth shared. */
final class WpdbHostConnectionTest extends TestCase {

  private SqlRecordingWpdb $db;

  protected function setUp(): void {
    WpdbTransactionDepth::reset_for_tests();
    $GLOBALS['wpdb'] = $this->db = new SqlRecordingWpdb('/FAIL/');
  }

  private function last(): string {
    return (string) end($this->db->queries);
  }

  public function test_positional_parameters_bind_by_type(): void {
    (new WpdbHostConnection())->execute('UPDATE t SET a = ?, b = ?, c = ?, d = ?, e = ? WHERE id = ?', ['x', 3, null, true, 1.5, 9]);

    self::assertSame("UPDATE t SET a = 'x', b = 3, c = NULL, d = 1, e = '1.5' WHERE id = 9", $this->last());
  }

  public function test_named_parameters_bind_with_or_without_the_colon_key(): void {
    (new WpdbHostConnection())->execute('SELECT :a, :b, :a', ['a' => 'one', ':b' => 2]);

    self::assertSame("SELECT 'one', 2, 'one'", $this->last());
  }

  public function test_placeholders_inside_quoted_literals_and_percent_signs_are_left_alone(): void {
    (new WpdbHostConnection())->execute(
      "SELECT '?', \"a:b\", `c?`, 'it''s ?', 'x\\'?', '%d %' , JSON_ARRAY_APPEND(h, '$', ?) WHERE n LIKE '10%' AND m = ?",
      ['v', 'w']
    );

    self::assertSame(
      "SELECT '?', \"a:b\", `c?`, 'it''s ?', 'x\\'?', '%d %' , JSON_ARRAY_APPEND(h, '$', 'v') WHERE n LIKE '10%' AND m = 'w'",
      $this->last()
    );
  }

  public function test_sql_without_parameters_runs_unchanged(): void {
    (new WpdbHostConnection())->execute("SELECT '100%' WHERE a = '?'");

    self::assertSame("SELECT '100%' WHERE a = '?'", $this->last());
  }

  public function test_a_parameter_without_a_placeholder_is_refused(): void {
    $this->expectException(\InvalidArgumentException::class);
    (new WpdbHostConnection())->execute('SELECT ?', ['a', 'b']);
  }

  public function test_a_placeholder_without_a_parameter_is_refused(): void {
    $this->expectException(\InvalidArgumentException::class);
    (new WpdbHostConnection())->execute('SELECT ?, ?', ['a']);
  }

  public function test_mixed_placeholder_styles_are_refused(): void {
    $this->expectException(\InvalidArgumentException::class);
    (new WpdbHostConnection())->execute('SELECT ?, :b', ['a' => 1]);
  }

  public function test_an_array_value_is_refused(): void {
    $this->expectException(\InvalidArgumentException::class);
    (new WpdbHostConnection())->execute('SELECT ?', [[1]]);
  }

  public function test_a_failed_query_throws_with_the_wpdb_error(): void {
    try {
      (new WpdbHostConnection())->execute('FAIL ?', ['x']);
      self::fail('no exception');
    } catch (WpdbQueryFailed $e) {
      self::assertStringContainsString('Duplicate entry', $e->getMessage());
    }
  }

  public function test_a_duplicate_entry_is_a_duplicate_key_anywhere_in_the_chain(): void {
    $connection = new WpdbHostConnection();
    try {
      $connection->execute('FAIL');
      self::fail('no exception');
    } catch (WpdbQueryFailed $e) {
      self::assertSame(1062, $e->getCode());
      self::assertTrue($connection->is_duplicate_key(new \RuntimeException('wrapped', 0, $e)));
    }
    self::assertFalse($connection->is_duplicate_key(new WpdbQueryFailed('other', 1452)));
  }

  public function test_transactions_are_counted_with_the_wpdb_boundaries(): void {
    $connection = new WpdbHostConnection();
    self::assertFalse($connection->in_transaction());

    $connection->begin();
    self::assertTrue($connection->in_transaction());
    $connection->commit();
    self::assertFalse($connection->in_transaction());

    (new UncheckedWpdbTransactionBoundary($this->db))->run(static function () use ($connection): void {
      self::assertTrue($connection->in_transaction(), 'a TransactionMiddleware transaction is open here too');
    });
    self::assertSame(['START TRANSACTION', 'COMMIT', 'START TRANSACTION', 'COMMIT'], $this->db->queries);
  }

  public function test_a_separate_wpdb_session_counts_its_own_transactions(): void {
    $global = new WpdbHostConnection();
    $separate = new WpdbHostConnection(new SqlRecordingWpdb());

    $separate->begin();
    self::assertTrue($separate->in_transaction());
    self::assertFalse($global->in_transaction(), 'the global $wpdb session has no open transaction');
    self::assertFalse($separate->is_global());

    $global->begin();
    $separate->commit();
    self::assertTrue($global->in_transaction());
    self::assertFalse($separate->in_transaction());
    $global->rollback();
  }

  public function test_begin_inside_an_open_transaction_is_refused(): void {
    $connection = new WpdbHostConnection();
    $connection->begin();

    $this->expectException(NestedTransactionRejected::class);
    $connection->begin();
  }

  public function test_commit_without_a_transaction_is_incorrect_usage(): void {
    $this->expectException(IncorrectUsage::class);
    (new WpdbHostConnection())->commit();
  }

  public function test_a_failed_rollback_still_closes_the_transaction(): void {
    $GLOBALS['wpdb'] = new SqlRecordingWpdb('/ROLLBACK/');
    $connection = new WpdbHostConnection();
    $connection->begin();

    try {
      $connection->rollback();
      self::fail('no exception');
    } catch (WpdbQueryFailed) {
    }
    self::assertFalse($connection->in_transaction());
  }

  public function test_a_config_without_a_connection_gets_wpdb(): void {
    $connection = WpdbHostConnection::for(new FakeDDDConfig());

    self::assertInstanceOf(WpdbHostConnection::class, $connection);
    self::assertTrue($connection->is_global());
  }

  public function test_a_config_that_supplies_a_connection_gets_it(): void {
    $supplied = new RecordingHostConnection();

    self::assertSame($supplied, WpdbHostConnection::for(new FakeHostConnectionConfig($supplied)));
  }
}
