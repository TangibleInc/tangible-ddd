<?php

namespace TangibleDDD\Application\Outbox;

use TangibleDDD\Infra\IDDDConfig;

/**
 * Configuration for the transactional outbox.
 */
final class OutboxConfig {

  const OPTION_NAMES = [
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

  public function __construct(
    public readonly int $batch_size = 50,
    public readonly int $max_attempts = 5,
    public readonly int $base_retry_delay_seconds = 60,
    public readonly float $retry_multiplier = 2.0,
    public readonly int $max_retry_delay_seconds = 3600,
    public readonly int $processor_interval_seconds = 30,
    public readonly int $lock_timeout_seconds = 300,
    public readonly string $action_scheduler_group = 'ddd-outbox',
    public readonly int $max_action_scheduler_payload_bytes = 50000,
    public readonly bool $route_large_payloads_to_external = false,
  ) {}

  /**
   * Create config from WordPress options using plugin config for prefixes.
   */
  public static function from_options(IDDDConfig $config): self {
    return new self(
      batch_size: (int) get_option(
        $config->option('outbox_batch_size'),
        self::default_value('outbox_batch_size')
      ),
      max_attempts: (int) get_option(
        $config->option('outbox_max_attempts'),
        self::default_value('outbox_max_attempts')
      ),
      base_retry_delay_seconds: (int) get_option(
        $config->option('outbox_retry_delay'),
        self::default_value('outbox_retry_delay')
      ),
      retry_multiplier: (float) get_option(
        $config->option('outbox_retry_multiplier'),
        self::default_value('outbox_retry_multiplier')
      ),
      max_retry_delay_seconds: (int) get_option(
        $config->option('outbox_max_retry_delay'),
        self::default_value('outbox_max_retry_delay')
      ),
      processor_interval_seconds: (int) get_option(
        $config->option('outbox_processor_interval'),
        self::default_value('outbox_processor_interval')
      ),
      lock_timeout_seconds: (int) get_option(
        $config->option('outbox_lock_timeout'),
        self::default_value('outbox_lock_timeout')
      ),
      action_scheduler_group: $config->as_group('outbox'),
      max_action_scheduler_payload_bytes: (int) get_option(
        $config->option('outbox_max_as_payload_bytes'),
        self::default_value('outbox_max_as_payload_bytes')
      ),
      route_large_payloads_to_external: (bool) get_option(
        $config->option('outbox_route_large_payloads_external'),
        self::default_value('outbox_route_large_payloads_external')
      ),
    );
  }

  /**
   * Create config from WordPress options using defaults if they are not set.
   * Used for priming options at first use.
   */
  public static function prime_options(IDDDConfig $config): void {
    foreach(self::OPTION_NAMES as $option_name) {
      $value = get_option($config->option($option_name));

      if ($value === false) {

        // Setting the option for the first time with autoload set to true.
        update_option($config->option($option_name), self::default_value($option_name), true);
      }
    }
  }

  protected static function default_value(string $option): int|float|bool|null {
    return match ($option) {
      'outbox_batch_size' => 50,
      'outbox_max_attempts' => 5,
      'outbox_retry_delay' => 60,
      'outbox_retry_multiplier' => 2.0,
      'outbox_max_retry_delay' => 3600,
      'outbox_processor_interval' => 30,
      'outbox_lock_timeout' => 300,
      'outbox_max_as_payload_bytes' => 50000,
      'outbox_route_large_payloads_external' => 0, // Intentionally set to zero so the default will get stored.
      default => null,
    };
  }
}
