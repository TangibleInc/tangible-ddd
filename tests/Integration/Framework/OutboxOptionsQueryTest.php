<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\Framework;

use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\Tests\Integration\IntegrationTestCase;
use TangibleDDD\WordPress\Adapter\WpOptionsOutboxConfigReader;

/**
 * Reading the outbox settings costs one query per request, not one per
 * setting.
 *
 * Nothing writes the nine outbox options, so on a normal site none has a row
 * and none is in the autoloaded set. WordPress queries a missing option on
 * its first read in a request, so reading them one by one cost nine queries
 * that each found nothing (reported by Igor Zinovyev in #85).
 */
final class OutboxOptionsQueryTest extends IntegrationTestCase
{
    private const NAMES = [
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

    private IDDDConfig $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = \Tangible\Datastream\WordPress\DI\di()->get(IDDDConfig::class);
        foreach (self::NAMES as $name) {
            delete_option($this->config->option($name));
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        // The rollback undid any option written here; drop what the object
        // cache still holds of it.
        wp_cache_flush();
    }

    /** The object cache as a new request starts: only the autoloaded set is loaded. */
    private function start_request(): void
    {
        wp_cache_flush();
        wp_load_alloptions();
    }

    private function queries_while(callable $read): int
    {
        $before = $this->wpdb->num_queries;
        $read();
        return $this->wpdb->num_queries - $before;
    }

    public function test_reading_unset_settings_costs_one_query_and_gives_the_defaults(): void
    {
        $this->start_request();

        $config = null;
        $queries = $this->queries_while(function () use (&$config): void {
            $config = (new WpOptionsOutboxConfigReader())->read($this->config);
        });

        $this->assertSame(1, $queries);
        $this->assertSame(50, $config->batch_size);
        $this->assertSame(5, $config->max_attempts);
        $this->assertSame(60, $config->base_retry_delay_seconds);
        $this->assertSame(2.0, $config->retry_multiplier);
        $this->assertSame(3600, $config->max_retry_delay_seconds);
        $this->assertSame(30, $config->processor_interval_seconds);
        $this->assertSame(300, $config->lock_timeout_seconds);
        $this->assertSame(50000, $config->max_action_scheduler_payload_bytes);
        $this->assertFalse($config->route_large_payloads_to_external);
    }

    public function test_a_second_read_in_the_same_request_costs_no_query(): void
    {
        $this->start_request();
        (new WpOptionsOutboxConfigReader())->read($this->config);

        $this->assertSame(0, $this->queries_while(fn () => (new WpOptionsOutboxConfigReader())->read($this->config)));
    }

    public function test_a_setting_stored_without_autoload_is_read_in_the_same_query(): void
    {
        add_option($this->config->option('outbox_retry_multiplier'), '3', '', false);
        $this->start_request();

        $config = null;
        $queries = $this->queries_while(function () use (&$config): void {
            $config = (new WpOptionsOutboxConfigReader())->read($this->config);
        });

        $this->assertSame(1, $queries);
        $this->assertSame(3.0, $config->retry_multiplier);
        $this->assertSame(50, $config->batch_size);
    }

    public function test_nothing_is_written(): void
    {
        $this->start_request();
        (new WpOptionsOutboxConfigReader())->read($this->config);

        foreach (self::NAMES as $name) {
            $row = $this->wpdb->get_var($this->wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->wpdb->options} WHERE option_name = %s",
                $this->config->option($name)
            ));
            $this->assertSame('0', (string) $row, $name);
        }
    }
}
