<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\Conformance;

use PHPUnit\Framework\Attributes\Group;
use TangibleDDD\Conformance\HostConnectionContract;
use TangibleDDD\Runtime\IHostConnection;
use TangibleDDD\WordPress\Adapter\WpdbHostConnection;
use TangibleDDD\WordPress\Adapter\WpdbTransactionDepth;

/** The IHostConnection contract on WpdbHostConnection, over the real $wpdb. */
#[Group('wp')]
final class WpdbHostConnectionConformance extends HostConnectionContract {

  protected function connection(): IHostConnection {
    WpdbTransactionDepth::reset_for_tests();
    return new WpdbHostConnection();
  }

  protected function table(): string {
    return $GLOBALS['wpdb']->prefix . 'ddd_host_connection_contract';
  }
}
