<?php

namespace TangibleDDD\Tests\Fakes;

use TangibleDDD\Infra\IDDDConfig;

use const TangibleDDD\WordPress\DDD_SCHEMA_VERSION;

if( !function_exists('TangibleDDD\\WordPress\\ddd_schema_at_least') ) {
  require_once __DIR__ . '/../../packages/ddd-wp/wordpress/migrations.php';
}

/**
 * The framework's feature gates read the consumer's installed schema version
 * (ddd_schema_at_least()). This sets that version in the get_option() stub,
 * so a unit test opens or closes the gates without a database.
 */
final class FakeSchema {

  public static function install(IDDDConfig $config, ?int $version = null): void {
    $GLOBALS['_test_options'][$config->prefix() . '_ddd_schema_version'] = $version ?? DDD_SCHEMA_VERSION;
  }

  public static function reset(): void {
    $GLOBALS['_test_options'] = [];
    $GLOBALS['_test_option_autoload'] = [];
  }
}
