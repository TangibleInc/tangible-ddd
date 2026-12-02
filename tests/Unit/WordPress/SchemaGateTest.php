<?php

namespace TangibleDDD\Tests\Unit\WordPress;

use PHPUnit\Framework\TestCase;
use TangibleDDD\Tests\Fakes\FakeDDDConfig;
use TangibleDDD\Tests\Fakes\FakeSchema;

use function TangibleDDD\WordPress\command_audit_enabled;
use function TangibleDDD\WordPress\ddd_schema_at_least;
use function TangibleDDD\WordPress\outbox_enabled;
use function TangibleDDD\WordPress\processes_enabled;

if( !function_exists('TangibleDDD\\WordPress\\processes_enabled') ) {
  require_once __DIR__ . '/../../../packages/ddd-wp/wordpress/hooks.php';
  require_once __DIR__ . '/../../../packages/ddd-wp/wordpress/tables.php';
  require_once __DIR__ . '/../../../packages/ddd-wp/wordpress/migrations.php';
  require_once __DIR__ . '/../../../packages/ddd-wp/wordpress/audit.php';
  require_once __DIR__ . '/../../../packages/ddd-wp/wordpress/ConsumerHandle.php';
  require_once __DIR__ . '/../../../packages/ddd-wp/wordpress/ConsumerRegistry.php';
}

/**
 * The feature gates read the installed schema version; they never query the
 * database. The migration creates every framework table together and records
 * the version after it has run, so the version says what a table probe would.
 */
class SchemaGateTest extends TestCase {

  /** @var list<string> */
  private array $queries = [];

  protected function setUp(): void {
    FakeSchema::reset();
    $this->queries = [];
    $queries = &$this->queries;
    $GLOBALS['wpdb'] = new class($queries) extends \wpdb {
      public function __construct(private array &$seen) {}
      public function query(string $query) {
        $this->seen[] = $query;
        return true;
      }
      public function get_var(?string $query = null, int $x = 0, int $y = 0) {
        $this->seen[] = (string) $query;
        return null;
      }
    };
  }

  public function test_gates_are_closed_before_the_first_migration(): void {
    $config = new FakeDDDConfig();

    $this->assertFalse(outbox_enabled($config));
    $this->assertFalse(processes_enabled($config));
    $this->assertFalse(command_audit_enabled($config));
  }

  public function test_gates_open_once_any_schema_is_installed(): void {
    $config = new FakeDDDConfig();
    FakeSchema::install($config, 1);

    $this->assertTrue(outbox_enabled($config));
    $this->assertTrue(processes_enabled($config));
    $this->assertTrue(command_audit_enabled($config));
  }

  public function test_schema_at_least_compares_the_installed_version(): void {
    $config = new FakeDDDConfig();
    FakeSchema::install($config, 8);

    $this->assertTrue(ddd_schema_at_least($config, 8));
    $this->assertFalse(ddd_schema_at_least($config, 9));
  }

  public function test_gates_issue_no_query(): void {
    $config = new FakeDDDConfig();
    FakeSchema::install($config);

    outbox_enabled($config);
    processes_enabled($config);
    command_audit_enabled($config);

    $this->assertSame([], $this->queries);
  }
}
