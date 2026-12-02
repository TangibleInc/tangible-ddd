<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Adapter;

use TangibleDDD\Application\Outbox\OutboxConfig;
use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\Runtime\Outbox\IOutboxOptionsReader;

/**
 * The wp IOutboxOptionsReader (X11): the 0.6 OutboxConfig::from_options()
 * body, unchanged (same option names, same defaults, the consumer's
 * `outbox` Action Scheduler group).
 *
 * Nothing writes these options, so on most sites none has a row and none is
 * autoloaded. WordPress queries a missing option on its first read in a
 * request, so reading them one by one cost a query each. They are fetched
 * together first, in one query, and the misses are cached for the request.
 * Defaults stay here, not in the database, so a site that never set an
 * option follows a changed default.
 */
final class WpOptionsOutboxConfigReader implements IOutboxOptionsReader {

  private const OPTIONS = [
    'outbox_batch_size',
    'outbox_max_attempts',
    'outbox_retry_delay',
    'outbox_retry_multiplier',
    'outbox_max_retry_delay',
    'outbox_processor_interval',
    'outbox_lock_timeout',
    'outbox_max_as_payload_bytes',
    'outbox_route_large_payloads_external',
  ];

  public function read(IDDDConfig $config): OutboxConfig {
    // WordPress has it from 6.4 (the floor is 6.6). A consumer's test
    // bootstrap that stubs only get_option(), as tangible-lms's does, has
    // not, and reading still works there, one option at a time.
    if (function_exists('wp_prime_option_caches')) {
      wp_prime_option_caches(array_map(static fn (string $name): string => $config->option($name), self::OPTIONS));
    }

    return new OutboxConfig(
      batch_size: (int) get_option($config->option('outbox_batch_size'), 50),
      max_attempts: (int) get_option($config->option('outbox_max_attempts'), 5),
      base_retry_delay_seconds: (int) get_option($config->option('outbox_retry_delay'), 60),
      retry_multiplier: (float) get_option($config->option('outbox_retry_multiplier'), 2.0),
      max_retry_delay_seconds: (int) get_option($config->option('outbox_max_retry_delay'), 3600),
      processor_interval_seconds: (int) get_option($config->option('outbox_processor_interval'), 30),
      lock_timeout_seconds: (int) get_option($config->option('outbox_lock_timeout'), 300),
      action_scheduler_group: $config->as_group('outbox'),
      max_action_scheduler_payload_bytes: (int) get_option($config->option('outbox_max_as_payload_bytes'), 50000),
      route_large_payloads_to_external: (bool) get_option($config->option('outbox_route_large_payloads_external'), false),
    );
  }
}
