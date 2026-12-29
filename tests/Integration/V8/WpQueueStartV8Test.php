<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\V8;

use TangibleDDD\Application\Outbox\OutboxConfig;
use TangibleDDD\Infra\Persistence\OutboxRepository;
use TangibleDDD\Infra\Services\OutboxIntegrationEventBus;
use TangibleDDD\Tests\Integration\V8\Fakes\V8Fact;
use TangibleDDD\WordPress\Adapter\WpQueueStarter;

/**
 * Issue #91: a REST request (not is_admin(), so Action Scheduler sends no
 * loopback of its own) that publishes a fact ends by making the consumer's
 * relay due and sending Action Scheduler's loopback, once; a second
 * publication inside the 60-second lock window sends none.
 */
final class WpQueueStartV8Test extends V8TestCase {

  private const LOCK_OPTION = 'action_scheduler_lock_async-request-runner';

  /** @var list<string> loopback URLs the request would have sent */
  private array $loopbacks = [];

  private ?\Closure $intercept = null;

  protected function setUp(): void {
    parent::setUp();
    $this->installV10();
    // The harness sets DISABLE_WP_CRON; these tests are about a site without it.
    WpQueueStarter::reset_for_tests(wp_cron_disabled: false);
    delete_option(self::LOCK_OPTION);
    // The relay hook register_outbox_hooks() adds (the base class removes
    // every ddd8it_ hook in tearDown).
    add_action($this->config->hook('outbox_process'), static function (): void {});
    $this->intercept = function ($pre, array $args, string $url) {
      $body = is_array($args['body'] ?? null) ? $args['body'] : [];
      if (str_contains($url, 'admin-ajax.php') && str_contains($url, 'as_async_request_queue_runner')) {
        $this->loopbacks[] = $url;
        return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
      }
      return $pre;
    };
    add_filter('pre_http_request', $this->intercept, 10, 3);
    rest_get_server();
    // Registered as a plugin would, inside rest_api_init (which has already
    // fired for this process), so WordPress does not flag it.
    global $wp_current_filter;
    $wp_current_filter[] = 'rest_api_init';
    register_rest_route('ddd8it/v1', '/publish', [
      'methods' => 'POST',
      'permission_callback' => '__return_true',
      'callback' => function (): array {
        (new OutboxIntegrationEventBus(new OutboxRepository($this->config, new OutboxConfig()), $this->config))->publish(new V8Fact());
        return ['published' => true];
      },
    ]);
    array_pop($wp_current_filter);
  }

  protected function tearDown(): void {
    remove_filter('pre_http_request', $this->intercept, 10);
    delete_option(self::LOCK_OPTION);
    WpQueueStarter::reset_for_tests();
    parent::tearDown();
  }

  /** One REST request that publishes a fact, then its shutdown. */
  private function publishOverRest(): void {
    $response = rest_do_request(new \WP_REST_Request('POST', '/ddd8it/v1/publish'));
    self::assertSame(200, $response->get_status(), (string) wp_json_encode($response->get_data()));
    WpQueueStarter::start();
  }

  public function test_a_rest_request_that_publishes_starts_the_queue_once(): void {
    self::assertFalse(is_admin(), 'Action Scheduler would send no loopback of its own');

    $this->publishOverRest();

    self::assertCount(1, $this->loopbacks, 'one loopback to Action Scheduler\'s queue runner');
    $kicks = as_get_scheduled_actions(['hook' => $this->config->hook('outbox_process'), 'group' => $this->config->as_group('outbox-now'), 'status' => \ActionScheduler_Store::STATUS_PENDING], 'ids');
    self::assertCount(1, $kicks, 'the relay is due now');
  }

  public function test_a_second_publication_inside_the_lock_window_sends_no_loopback(): void {
    $this->publishOverRest();
    $this->publishOverRest();

    self::assertCount(1, $this->loopbacks);
    $kicks = as_get_scheduled_actions(['hook' => $this->config->hook('outbox_process'), 'group' => $this->config->as_group('outbox-now'), 'status' => \ActionScheduler_Store::STATUS_PENDING], 'ids');
    self::assertCount(1, $kicks, 'the one-off relay is unique while pending');
  }

  public function test_a_site_with_disable_wp_cron_sends_no_loopback_and_adds_no_relay_action(): void {
    self::assertTrue(defined('DISABLE_WP_CRON') && DISABLE_WP_CRON, 'the harness sets the constant');
    WpQueueStarter::reset_for_tests();

    $this->publishOverRest();

    self::assertSame([], $this->loopbacks);
    $kicks = as_get_scheduled_actions(['hook' => $this->config->hook('outbox_process'), 'group' => $this->config->as_group('outbox-now'), 'status' => \ActionScheduler_Store::STATUS_PENDING], 'ids');
    self::assertSame([], $kicks);
  }

  public function test_a_request_that_publishes_nothing_sends_no_loopback(): void {
    WpQueueStarter::start();

    self::assertSame([], $this->loopbacks);
  }
}
