<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Unit\WordPress\Adapter;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use TangibleDDD\Domain\Events\IIntegrationEvent;
use TangibleDDD\Infra\DDDConfig;
use TangibleDDD\Runtime\IFactObserver;
use TangibleDDD\Runtime\Outbox\OutboxRecord;
use TangibleDDD\Tests\Fakes\FakeDDDConfig;
use TangibleDDD\Tests\Fakes\FakeIntegrationEvent;
use TangibleDDD\WordPress\Adapter\QueueStartingFactObserver;
use TangibleDDD\WordPress\Adapter\WpQueueStarter;

/**
 * A request that published a fact ends by making the relay due and sending
 * Action Scheduler's loopback once, whatever the request context (#91).
 */
final class WpQueueStarterTest extends TestCase {

  private int $dispatched = 0;

  protected function setUp(): void {
    global $_test_actions, $_test_action_registrations, $_test_scheduled_actions;
    $_test_actions = [];
    $_test_action_registrations = [];
    $_test_scheduled_actions = [];
    $this->dispatched = 0;
    // register_outbox_hooks() has run for both consumers in these tests.
    add_action('test_outbox_process', static function (): void {});
    add_action('acme_outbox_process', static function (): void {});
    WpQueueStarter::reset_for_tests(function (): void {
      $this->dispatched++;
    });
  }

  protected function tearDown(): void {
    WpQueueStarter::reset_for_tests();
  }

  private static function record(): OutboxRecord {
    return new OutboxRecord('evt-1', 'fake', 'test_integration_fake', 'corr', 1, null, [], new \DateTimeImmutable());
  }

  public function test_a_published_fact_hooks_shutdown_once_before_action_schedulers_own_dispatch(): void {
    global $_test_action_registrations;

    WpQueueStarter::note(new FakeDDDConfig());
    WpQueueStarter::note(new FakeDDDConfig());

    self::assertCount(1, $_test_action_registrations['shutdown']);
    self::assertSame(9, $_test_action_registrations['shutdown'][0]['priority']);
  }

  public function test_shutdown_enqueues_a_unique_relay_per_consumer_and_dispatches_once(): void {
    global $_test_scheduled_actions;

    WpQueueStarter::note(new FakeDDDConfig());
    WpQueueStarter::note(new DDDConfig('acme', 'Acme', '1'));
    WpQueueStarter::note(new FakeDDDConfig());
    WpQueueStarter::start();

    self::assertSame([
      ['hook' => 'test_outbox_process', 'args' => [], 'group' => 'test-outbox-now', 'unique' => true],
      ['hook' => 'acme_outbox_process', 'args' => [], 'group' => 'acme-outbox-now', 'unique' => true],
    ], $_test_scheduled_actions);
    self::assertSame(1, $this->dispatched);
  }

  public function test_a_consumer_without_a_relay_hook_gets_no_relay_action_and_no_loopback(): void {
    global $_test_scheduled_actions;

    WpQueueStarter::note(new DDDConfig('norelay', 'NoRelay', '1'));
    WpQueueStarter::start();

    self::assertSame([], $_test_scheduled_actions, 'an action with no callback would only fail in Action Scheduler');
    self::assertSame(0, $this->dispatched);
  }

  public function test_a_request_that_published_nothing_does_nothing(): void {
    global $_test_scheduled_actions;

    WpQueueStarter::start();

    self::assertSame([], $_test_scheduled_actions);
    self::assertSame(0, $this->dispatched);
  }

  public function test_the_published_set_is_consumed_by_one_shutdown(): void {
    WpQueueStarter::note(new FakeDDDConfig());
    WpQueueStarter::start();
    WpQueueStarter::start();

    self::assertSame(1, $this->dispatched);
  }

  public function test_a_failing_dispatch_never_breaks_the_request(): void {
    WpQueueStarter::reset_for_tests(static function (): void {
      throw new \RuntimeException('loopback refused');
    });
    WpQueueStarter::note(new FakeDDDConfig());
    $log = tempnam(sys_get_temp_dir(), 'ddd-log');
    $previous = ini_set('error_log', (string) $log);

    try {
      WpQueueStarter::start();
    } finally {
      ini_set('error_log', (string) $previous);
    }

    self::assertStringContainsString('could not start the queue after the request: loopback refused', (string) file_get_contents((string) $log));
    @unlink((string) $log);
  }

  public function test_the_observer_notes_the_consumer_even_when_the_inner_observer_fails(): void {
    $observer = new QueueStartingFactObserver(new class implements IFactObserver {
      public function observe(IIntegrationEvent $e, OutboxRecord $r): void {
        throw new \RuntimeException('touches index down');
      }
    }, new FakeDDDConfig());

    try {
      $observer->observe(new FakeIntegrationEvent(), self::record());
      self::fail('the inner error propagates to the bus, which logs it');
    } catch (\RuntimeException) {
    }
    WpQueueStarter::start();

    self::assertSame(1, $this->dispatched);
  }

  #[RunInSeparateProcess]
  #[PreserveGlobalState(false)]
  public function test_wp_cli_runs_the_queue_itself(): void {
    require_once dirname(__DIR__, 4) . '/vendor/autoload.php';
    require_once dirname(__DIR__, 4) . '/tests/wp-stubs.php';
    define('WP_CLI', true);
    $GLOBALS['_test_scheduled_actions'] = [];
    $dispatched = 0;
    WpQueueStarter::reset_for_tests(static function () use (&$dispatched): void {
      $dispatched++;
    });

    WpQueueStarter::note(new FakeDDDConfig());
    WpQueueStarter::start();

    self::assertSame([], $GLOBALS['_test_scheduled_actions']);
    self::assertSame(0, $dispatched);
  }

  #[RunInSeparateProcess]
  #[PreserveGlobalState(false)]
  public function test_a_site_with_wp_cron_disabled_leaves_the_queue_to_its_system_cron(): void {
    self::assertSame([0, 0], self::publish_with_disable_wp_cron(true));
  }

  #[RunInSeparateProcess]
  #[PreserveGlobalState(false)]
  public function test_disable_wp_cron_set_to_false_still_starts_the_queue(): void {
    self::assertSame([1, 1], self::publish_with_disable_wp_cron(false));
  }

  /** @return array{int, int} relay actions enqueued, loopbacks dispatched */
  private static function publish_with_disable_wp_cron(bool $disabled): array {
    require_once dirname(__DIR__, 4) . '/vendor/autoload.php';
    require_once dirname(__DIR__, 4) . '/tests/wp-stubs.php';
    define('DISABLE_WP_CRON', $disabled);
    $GLOBALS['_test_scheduled_actions'] = [];
    add_action('test_outbox_process', static function (): void {});
    $dispatched = 0;
    WpQueueStarter::reset_for_tests(static function () use (&$dispatched): void {
      $dispatched++;
    });

    WpQueueStarter::note(new FakeDDDConfig());
    WpQueueStarter::start();

    return [count($GLOBALS['_test_scheduled_actions']), $dispatched];
  }
}
