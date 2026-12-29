<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Adapter;

use TangibleDDD\Infra\IDDDConfig;

/**
 * Starts Action Scheduler's queue at the end of a request that published a
 * fact, so the fact is relayed and delivered now and not when the next
 * visitor arrives (issue #91).
 *
 * Action Scheduler runs its queue from WP-Cron, which on a stock install
 * only runs when a request arrives after the event is due, and from its own
 * loopback, which it sends at shutdown only when is_admin(). A learner's
 * request is front-end or REST, so without this a fact published by the last
 * request for a while waits until the next one.
 *
 * At shutdown, for each consumer that published in this request and whose
 * relay hook has a callback (register_outbox_hooks() ran for it; a relay
 * action with no callback would only fail in Action Scheduler):
 *
 * 1. Enqueue a one-off relay action, due now: the consumer's
 *    `outbox_process` hook in the group `{prefix}-outbox-now`, unique, so at
 *    most one is pending. Its own group because Action Scheduler's
 *    uniqueness compares hook and group only, and the recurring relay
 *    action under `{prefix}-outbox` is always pending. Without it the
 *    loopback below would find nothing due whenever the recurring relay ran
 *    less than its interval ago.
 * 2. If anything was enqueued, send Action Scheduler's own loopback once
 *    for the request, through its ActionScheduler_AsyncRequest_QueueRunner,
 *    under its `async-request-runner` lock (60 seconds, shared with the loopback it sends for admin requests,
 *    so the two never both go out). Action Scheduler decides the rest: it
 *    dispatches only when an action is due, its
 *    `action_scheduler_allow_async_request_runner` filter can switch it off,
 *    and the loopback chains while actions remain due.
 *
 * Skipped under WP-CLI, which runs the queue itself (`wp action-scheduler
 * run`, `wp ddd relay`). Skipped when DISABLE_WP_CRON is set: the site has a
 * system cron, which runs the queue on the schedule its owner chose, and
 * publishing requests must not start queue runs in its web workers.
 *
 * The runner class is Action Scheduler's, not a documented API (unchanged
 * since 3.0); without it nothing is dispatched and step 1 still makes the
 * relay due for the next queue run.
 *
 * Errors are caught and logged: this never breaks the request it ends.
 */
final class WpQueueStarter {

  /** @var array<string, IDDDConfig> prefix => config of the consumers that published in this request */
  private static array $published = [];

  private static bool $hooked = false;

  /** @var (\Closure(): void)|null test seam: replaces the loopback dispatch */
  private static ?\Closure $dispatch = null;

  /** @var bool|null test seam: replaces the DISABLE_WP_CRON constant */
  private static ?bool $wp_cron_disabled = null;

  /** A fact of this consumer was published in this request. */
  public static function note(IDDDConfig $config): void {
    self::$published[$config->prefix()] = $config;
    if (!self::$hooked && function_exists('add_action')) {
      // Before Action Scheduler's own shutdown dispatch (priority 10), which
      // then finds the lock taken.
      add_action('shutdown', [self::class, 'start'], 9);
      self::$hooked = true;
    }
  }

  /** The shutdown callback. */
  public static function start(): void {
    $published = self::$published;
    self::$published = [];
    if ($published === [] || (defined('WP_CLI') && WP_CLI) || self::wp_cron_disabled() || !function_exists('as_enqueue_async_action')) {
      return;
    }

    try {
      $enqueued = false;
      foreach ($published as $config) {
        $relay = $config->hook('outbox_process');
        if (has_action($relay) === false) {
          continue;
        }
        as_enqueue_async_action($relay, [], $config->as_group('outbox-now'), true);
        $enqueued = true;
      }
      if ($enqueued) {
        self::dispatch();
      }
    } catch (\Throwable $e) {
      error_log('[ddd outbox] could not start the queue after the request: ' . $e->getMessage());
    }
  }

  private static function wp_cron_disabled(): bool {
    return self::$wp_cron_disabled ?? (defined('DISABLE_WP_CRON') && (bool) constant('DISABLE_WP_CRON'));
  }

  private static function dispatch(): void {
    if (self::$dispatch !== null) {
      (self::$dispatch)();
      return;
    }
    if (!class_exists(\ActionScheduler::class) || !class_exists(\ActionScheduler_AsyncRequest_QueueRunner::class)) {
      return;
    }
    $lock = \ActionScheduler::lock();
    if ($lock->is_locked('async-request-runner') || !$lock->set('async-request-runner')) {
      return;
    }
    (new \ActionScheduler_AsyncRequest_QueueRunner(\ActionScheduler::store()))->maybe_dispatch();
  }

  /** @internal test seam */
  public static function reset_for_tests(?\Closure $dispatch = null, ?bool $wp_cron_disabled = null): void {
    self::$published = [];
    self::$hooked = false;
    self::$dispatch = $dispatch;
    self::$wp_cron_disabled = $wp_cron_disabled;
  }
}
