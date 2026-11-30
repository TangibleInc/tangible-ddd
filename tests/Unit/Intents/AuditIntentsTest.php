<?php

namespace TangibleDDD\Tests\Unit\Intents;

use PHPUnit\Framework\TestCase;
use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\Tests\Fakes\FakeSchema;

use function TangibleDDD\WordPress\command_audit_finalise;
use function TangibleDDD\WordPress\command_audit_has_intents_column;
use function TangibleDDD\WordPress\ddd_column_exists;

/**
 * command_audit_finalise() writes the act's intents only when there are some
 * AND the column exists (a consumer not yet migrated to schema v8 must keep
 * finalising its audit row). The column is known from the installed schema
 * version, not from information_schema.
 */
class AuditIntentsTest extends TestCase {

  /** @var array<int, array> */
  private array $updates = [];

  protected function setUp(): void {
    $this->updates = [];
    FakeSchema::reset();
  }

  private function config(string $prefix): IDDDConfig {
    return new class($prefix) implements IDDDConfig {
      public function __construct(private string $p) {}
      public function prefix(): string { return $this->p; }
      public function table(string $name): string { return 'wp_' . $this->p . '_' . $name; }
      public function hook(string $name): string { return $this->p . '_' . $name; }
      public function as_group(string $name): string { return $this->p . '-' . $name; }
      public function option(string $name): string { return $this->p . '_' . $name; }
      public function domain_action(string $e): string { return $this->p . '_domain_' . $e; }
      public function integration_action(string $e): string { return $this->p . '_integration_' . $e; }
      public function version(): string { return $this->p; }
    };
  }

  private int $column_queries = 0;
  private bool $column_present = true;

  private function wpdb(): void {
    $this->column_queries = 0;
    $wpdb = $this->createMock(\wpdb::class);
    $wpdb->method('prepare')->willReturnArgument(0);
    $wpdb->method('get_var')->willReturnCallback(function(string $sql) {
      if( !str_contains($sql, 'information_schema.COLUMNS') ) {
        return null;
      }
      $this->column_queries++;
      return $this->column_present ? 1 : 0;
    });
    $wpdb->method('update')->willReturnCallback(function($table, $row) {
      $this->updates[] = $row;
      return true;
    });
    $GLOBALS['wpdb'] = $wpdb;
  }

  private function finalise(string $prefix, array $extra): void {
    command_audit_finalise($this->config($prefix), ['command_id' => 'abc', 'status' => 'success'] + $extra);
  }

  private const INTENTS = [[
    'command'  => 'Some\\Command',
    'origin'   => 'file.php:1',
    'decision' => 'rejected',
    'reason'   => 'mine',
  ]];

  public function test_finalise_writes_intents_when_present(): void {
    $this->wpdb();
    FakeSchema::install($this->config('aud1'), 8);
    $this->finalise('aud1', ['intents' => self::INTENTS]);

    $this->assertCount(1, $this->updates);
    $this->assertSame(self::INTENTS, json_decode($this->updates[0]['intents'], true));
  }

  public function test_finalise_omits_intents_when_empty(): void {
    $this->wpdb();
    FakeSchema::install($this->config('aud2'), 8);
    $this->finalise('aud2', ['intents' => []]);

    $this->assertCount(1, $this->updates);
    $this->assertArrayNotHasKey('intents', $this->updates[0]);
  }

  public function test_finalise_omits_intents_when_the_column_is_missing(): void {
    $this->wpdb();
    FakeSchema::install($this->config('aud3'), 7);
    $this->finalise('aud3', ['intents' => self::INTENTS]);

    $this->assertCount(1, $this->updates);
    $this->assertArrayNotHasKey('intents', $this->updates[0]);
    $this->assertSame('success', $this->updates[0]['status']);
  }

  public function test_the_column_is_read_from_the_schema_version_not_queried(): void {
    $this->wpdb();
    $config = $this->config('aud4');

    $this->assertFalse(command_audit_has_intents_column($config), 'nothing installed');
    FakeSchema::install($config, 7);
    $this->assertFalse(command_audit_has_intents_column($config), 'v7 predates the column');
    FakeSchema::install($config, 8);
    $this->assertTrue(command_audit_has_intents_column($config), 'a worker sees its own migration');

    $this->assertSame(0, $this->column_queries);
  }

  public function test_column_exists_reads_information_schema(): void {
    $this->wpdb();
    $this->assertTrue(ddd_column_exists('wp_x_command_audit', 'intents'));

    $this->column_present = false;
    $this->assertFalse(ddd_column_exists('wp_x_command_audit', 'intents'));
  }
}
