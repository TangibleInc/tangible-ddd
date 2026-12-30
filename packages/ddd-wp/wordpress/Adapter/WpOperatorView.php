<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Adapter;

use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\Infra\Persistence\ProcessRepository;
use TangibleDDD\Runtime\Effects\UnrecordedEffects;
use TangibleDDD\Runtime\HostDefaults;
use TangibleDDD\Runtime\IClock;
use TangibleDDD\Runtime\Ops\Layer;
use TangibleDDD\Runtime\Ops\OperatorItem;
use TangibleDDD\Runtime\SystemClock;

/**
 * The wp operator view (register 3.10, 5.1, D9): one read-only list over
 * every retry layer of one consumer, attempts against budget, the last
 * error and the repairs that apply. Backs `wp ddd ops`.
 *
 * Layers (the core `Runtime\Ops\Layer` values):
 * - relay:    DLQ rows (budget = max_attempts) and pending rows retrying;
 * - delivery: ledger pairs `failed` (repair `abandon`) or `exhausted`
 *             (repair `redeliver`; budget WpLedgeredDelivery::budget(): 1
 *             for a listener unless opted in, 5 for process ignition and
 *             resume);
 * - wakeup:   intents that failed at least once or died while firing, and
 *             exhausted intents (budget 10, repair `rearm`);
 * - process:  stranded `scheduled`/`running` rows (a `running` one with
 *             repairs `resume-stranded`, `fail-stranded`) and quarantined
 *             rows;
 * - workflow: work items past their retries and failed workflows (no repair:
 *             the library has no command that runs one again);
 * - effect:   external effects performed more than five minutes ago and not
 *             recorded (UnrecordedEffects, repair `invalidate`).
 *
 * Schema v10 only for the delivery, wakeup and process layers, v14 for
 * effects; the relay and workflow layers work on the 0.6 schema too. Rows are
 * plain arrays with the OperatorItem fields (layer, consumer, key, attempts, budget, last_error,
 * first_seen, repair_actions) until core's IOperatorView lands
 * (change request WP8-2).
 */
final class WpOperatorView {

  public const LAYERS = ['relay', 'delivery', 'wakeup', 'process', 'workflow', 'effect'];

  /** Repairs of a stranded `running` row: the `wp ddd ops` flags that dispatch them (WP8-10). */
  public const STRANDED_REPAIRS = ['resume-stranded', 'fail-stranded'];

  public function __construct(
    private readonly IDDDConfig $config,
    private readonly ?IClock $clock = null,
  ) {}

  /** @return list<array{layer: string, consumer: string, key: string, attempts: int, budget: int, last_error: ?string, first_seen: string, repair_actions: list<string>}> */
  public function list(?string $layer = null, int $limit = 100): array {
    if ($layer !== null && !in_array($layer, self::LAYERS, true)) {
      throw new \InvalidArgumentException("Unknown layer $layer (one of " . implode(', ', self::LAYERS) . ')');
    }
    $rows = [];
    foreach (self::LAYERS as $l) {
      if ($layer === null || $layer === $l) {
        array_push($rows, ...$this->{$l}($limit));
      }
    }
    return array_slice($rows, 0, max(0, $limit));
  }

  private function relay(int $limit): array {
    $db = self::db();
    $out = [];
    foreach ((array) $db->get_results($db->prepare(
      "SELECT id, event_id, attempts, final_error, moved_at FROM `{$this->config->table('integration_dlq')}` ORDER BY id DESC LIMIT %d",
      $limit
    )) as $r) {
      $out[] = $this->item('relay', 'dlq#' . $r->id . ' ' . $r->event_id, (int) $r->attempts, (int) $r->attempts, $r->final_error, (string) $r->moved_at, ['replay', 'discard']);
    }
    foreach ((array) $db->get_results($db->prepare(
      "SELECT event_id, attempts, max_attempts, last_error, created_at FROM `{$this->config->table('integration_outbox')}`
       WHERE status = 'pending' AND attempts > 0 ORDER BY id DESC LIMIT %d",
      $limit
    )) as $r) {
      $out[] = $this->item('relay', (string) $r->event_id, (int) $r->attempts, (int) $r->max_attempts, $r->last_error, (string) $r->created_at, ['retry']);
    }
    return $out;
  }

  private function delivery(int $limit): array {
    if (!WpSchema::is_v10($this->config)) {
      return [];
    }
    return array_map(fn (array $r) => $this->item(
      'delivery',
      $r['subscriber_id'] . ' @ ' . $r['event_id'],
      $r['attempts'],
      WpLedgeredDelivery::budget($this->config->prefix(), $r['subscriber_id']),
      $r['last_error'],
      $r['updated_at'],
      // A failed pair is redelivered on its own (`{prefix}_ddd_redeliver`,
      // restored by the relay tick when lost) until its budget is spent, an
      // unbound subscriber included; `abandon` ends it at once. An exhausted
      // pair stays as it is until an operator redelivers it.
      match (true) {
        $r['status'] === 'failed' => ['abandon'],
        $r['redeliverable'] => ['redeliver'],
        default => [],
      },
    ), (new WpDeliveryLedger($this->config->prefix(), $this->clock))->problems($limit));
  }

  private function wakeup(int $limit): array {
    if (!WpSchema::is_v10($this->config)) {
      return [];
    }
    $db = self::db();
    $rows = $db->get_results($db->prepare(
      "SELECT idempotency_key, status, attempts, last_error, created_at FROM `{$this->config->table('ddd_wakeups')}`
       WHERE (status IN ('pending', 'firing') AND attempts > 0) OR status = 'exhausted' ORDER BY updated_at DESC LIMIT %d",
      $limit
    ));
    // Pending and firing rows retry on their own (backoff, relay tick);
    // an exhausted one waits for `wp ddd ops --rearm=<key>`.
    return array_map(fn (object $r) => $this->item(
      'wakeup',
      (string) $r->idempotency_key,
      (int) $r->attempts,
      WpdbWakeupScheduler::WAKE_BUDGET,
      $r->last_error,
      (string) $r->created_at,
      $r->status === 'exhausted' ? ['rearm'] : [],
    ), is_array($rows) ? $rows : []);
  }

  private function process(int $limit): array {
    if (!WpSchema::is_v10($this->config)) {
      return [];
    }
    $out = [];
    $store = new WpdbProcessStore(new ProcessRepository($this->config), $this->config, $this->clock);
    // A stranded `scheduled` row is continued by the relay tick on its own
    // (no label). A stranded `running` row needs an operator (an automatic
    // re-run would repeat step effects): `wp ddd ops --resume-stranded=<id>`
    // / `--fail-stranded=<id>` dispatch core's ResumeStrandedProcess /
    // FailStrandedProcess (WpStrandedRepairs, WP8-10).
    foreach (array_slice($store->find_stranded($this->now()), 0, $limit) as $s) {
      $out[] = $this->item(
        'process',
        "#{$s->process_id} {$s->process_class} ({$s->status}, step {$s->step_index})",
        0,
        0,
        'stranded',
        $s->updated_at->format('Y-m-d H:i:s'),
        $s->status === 'running' ? self::STRANDED_REPAIRS : [],
      );
    }
    $db = self::db();
    foreach ((array) $db->get_results($db->prepare(
      "SELECT id, process_class, quarantine_reason, updated_at FROM `{$this->config->table('long_processes')}`
       WHERE quarantine_reason IS NOT NULL ORDER BY id DESC LIMIT %d",
      $limit
    )) as $r) {
      $out[] = $this->item('process', "#{$r->id} {$r->process_class} (quarantined)", 0, 0, $r->quarantine_reason, (string) $r->updated_at, []);
    }
    return $out;
  }

  /**
   * Work items past their retries, then failed workflows, oldest first: the
   * keys and texts of ddd-symfony's DbalWorkflowOperatorSource. An item shows
   * no budget: its handler sets $max_retries, and a run does not say which
   * handler it has.
   */
  private function workflow(int $limit): array {
    $db = self::db();
    $out = [];
    foreach ((array) $db->get_results($db->prepare(
      "SELECT workflow_id, behaviour_idx, phase, item_key, attempts, last_error, updated_at FROM `{$this->config->table('behaviour_workflow_items')}`
       WHERE status = 'failed' ORDER BY updated_at, id LIMIT %d",
      $limit
    )) as $r) {
      $out[] = $this->item('workflow', "item:{$r->workflow_id}:{$r->behaviour_idx}:{$r->phase}:{$r->item_key}", (int) $r->attempts, 0, $r->last_error, (string) $r->updated_at, []);
    }
    foreach ((array) $db->get_results($db->prepare(
      "SELECT id, ref_type, ref_id, current_idx, current_phase, updated_at FROM `{$this->config->table('behaviour_workflows')}`
       WHERE is_failed = 1 ORDER BY updated_at, id LIMIT %d",
      $limit
    )) as $r) {
      $out[] = $this->item('workflow', "workflow:{$r->id}", 0, 0, "workflow failed at step {$r->current_idx} phase {$r->current_phase} ({$r->ref_type} #{$r->ref_id})", (string) $r->updated_at, []);
    }
    return $out;
  }

  private function effect(int $limit): array {
    if (!WpSchema::is_v14($this->config)) {
      return [];
    }
    $effects = new UnrecordedEffects(new WpdbEffectJournal($this->config, $this->clock), $this->config->prefix(), $this->clock ?? HostDefaults::get(IClock::class));
    return array_map(
      fn (OperatorItem $i) => $this->item('effect', $i->key, 0, 0, $i->last_error, (string) $i->first_seen?->format('Y-m-d H:i:s'), $i->repairs),
      $effects->items(Layer::Effect, $limit),
    );
  }

  /** @param list<string> $repairs */
  private function item(string $layer, string $key, int $attempts, int $budget, mixed $error, string $firstSeen, array $repairs): array {
    return [
      'layer' => $layer,
      'consumer' => $this->config->prefix(),
      'key' => $key,
      'attempts' => $attempts,
      'budget' => $budget,
      'last_error' => $error === null ? null : (string) $error,
      'first_seen' => $firstSeen,
      'repair_actions' => $repairs,
    ];
  }

  private function now(): \DateTimeImmutable {
    return ($this->clock ?? HostDefaults::get(IClock::class) ?? new SystemClock())->now();
  }

  private static function db(): \wpdb {
    return $GLOBALS['wpdb'];
  }
}
