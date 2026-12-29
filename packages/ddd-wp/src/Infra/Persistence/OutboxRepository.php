<?php

namespace TangibleDDD\Infra\Persistence;

use DateTimeImmutable;
use TangibleDDD\Application\Outbox\OutboxConfig;
use TangibleDDD\Domain\Events\IIntegrationEvent;
use TangibleDDD\Application\Outbox\OutboxEntry;
use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\Infra\IOutboxRepository;
use TangibleDDD\Runtime\IHostConnection;
use TangibleDDD\Runtime\Outbox\OutboxWriteFailed;
use TangibleDDD\WordPress\Adapter\WpdbHostConnection;

/**
 * MySQL/WordPress implementation of the outbox repository.
 *
 * Every statement runs on the consumer's host connection: the one its config
 * supplies (IProvidesHostConnection), else `$wpdb`. A command's write() then
 * commits and rolls back with the command's own transaction, on whichever
 * connection the consumer's repositories use. WpdbOutboxStore, built over
 * this repository, uses the same connection.
 *
 * A failed statement throws (OutboxWriteFailed from write(), the
 * connection's exception elsewhere). Up to 0.9.3 a failed write() was
 * ignored and the event was lost without a trace.
 */
class OutboxRepository implements IOutboxRepository {

  private ?IHostConnection $connection = null;

  public function __construct(
    private readonly IDDDConfig $config,
    private readonly OutboxConfig $outbox_config
  ) {}

  /** The connection every statement of this repository runs on. */
  public function connection(): IHostConnection {
    return $this->connection ??= WpdbHostConnection::for($this->config);
  }

  public function write(
    IIntegrationEvent $event,
    string $correlation_id,
    ?string $command_id = null
  ): string {
    $event_id = $this->generate_uuid();
    $now = gmdate('Y-m-d H:i:s');
    $delay_seconds = max(0, $event->delay());
    $scheduled_at = gmdate('Y-m-d H:i:s', time() + $delay_seconds);
    $payload_json = wp_json_encode($event->integration_payload(), JSON_UNESCAPED_SLASHES);
    $payload_bytes = strlen($payload_json);

    $row = [
      'event_id' => $event_id,
      'event_type' => $event::name(),
      'integration_action' => $event::integration_action(),
      'message_kind' => 'event',
      'transport' => 'action_scheduler',
      'queue' => $this->config->prefix() . '-outbox',
      'payload_bytes' => $payload_bytes,
      'correlation_id' => $correlation_id,
      'sequence' => \TangibleDDD\Application\Correlation\Correlation::peek() !== null
        ? \TangibleDDD\Application\Correlation\Correlation::next_sequence()
        : 1,   // a flat announce is position 1 of its own fresh story
      'command_id' => $command_id,
      'payload' => $payload_json,
      'delay_seconds' => $delay_seconds,
      'scheduled_at' => $scheduled_at,
      'is_unique' => $event->is_unique() ? 1 : 0,
      'status' => 'pending',
      'attempts' => 0,
      'max_attempts' => $this->outbox_config->max_attempts,
      'created_at' => $now,
      'blog_id' => is_multisite() ? get_current_blog_id() : 1,
    ];

    try {
      $this->insert($this->table_name(), $row);
    } catch( \Throwable $e ) {
      throw new OutboxWriteFailed("Outbox insert of {$event_id} failed: " . $e->getMessage(), 0, $e);
    }

    return $event_id;
  }

  public function fetch_pending(int $limit = 50, ?string $worker_id = null): array {
    // Relay pause: a wildcard hold pauses everything; otherwise exclude the
    // held event types. Paused rows stay 'pending' and are simply not selected.
    $paused = $this->active_pause_selectors();
    if (in_array('*', $paused, true)) {
      return [];
    }

    $db = $this->connection();
    $table = $this->table_name();
    $now = gmdate('Y-m-d H:i:s');
    $lock_until = gmdate('Y-m-d H:i:s', time() + 300); // 5 minute lock
    $worker_id = $worker_id ?? $this->get_worker_id();

    $exclude_sql = '';
    if (!empty($paused)) {
      $exclude_sql = ' AND event_type NOT IN (' . implode(',', array_fill(0, count($paused), '?')) . ')';
    }

    // Fetch and lock pending entries in one transaction. Only entries that
    // are pending, due (scheduled_at and next_attempt_at passed), not locked
    // (or the lock expired) and not of a paused event type.
    $db->begin();
    try {
      $rows = $db->fetch_all(
        "SELECT * FROM `$table`
         WHERE status = 'pending'
           AND scheduled_at <= ?
           AND (next_attempt_at IS NULL OR next_attempt_at <= ?)
           AND (locked_until IS NULL OR locked_until <= ?)
           $exclude_sql
         ORDER BY scheduled_at ASC
         LIMIT ?
         FOR UPDATE SKIP LOCKED",
        array_merge([$now, $now, $now], $paused, [$limit])
      );

      if( $rows !== [] ) {
        $ids = array_map(fn($row) => (int) $row['id'], $rows);
        $db->execute(
          "UPDATE `$table`
           SET locked_until = ?, locked_by = ?
           WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")",
          array_merge([$lock_until, $worker_id], $ids)
        );
      }
    } catch( \Throwable $e ) {
      $db->rollback();
      throw $e;
    }
    $db->commit();

    return array_map(fn($row) => $this->entry_from_row((object) $row), $rows);
  }

  public function find_by_event_id(string $event_id): ?OutboxEntry {
    $row = $this->connection()->fetch_one(
      "SELECT * FROM `{$this->table_name()}` WHERE event_id = ?",
      [$event_id]
    );

    return $row ? $this->entry_from_row((object) $row) : null;
  }

  public function mark_completed(string $event_id): void {
    $this->update(
      $this->table_name(),
      [
        'status' => 'completed',
        'processed_at' => gmdate('Y-m-d H:i:s'),
        'locked_until' => null,
        'locked_by' => null,
      ],
      ['event_id' => $event_id]
    );
  }

  public function mark_failed(string $event_id, string $error): void {
    $entry = $this->find_by_event_id($event_id);
    if (!$entry) return;

    $new_attempts = $entry->attempts + 1;

    // Exponential backoff: base * multiplier^(attempts-1), capped at max
    $delay = min(
      $this->outbox_config->base_retry_delay_seconds * pow($this->outbox_config->retry_multiplier, $new_attempts - 1),
      $this->outbox_config->max_retry_delay_seconds
    );

    $next_attempt_at = gmdate('Y-m-d H:i:s', time() + (int) $delay);

    // Append to error history
    $error_history = $entry->error_history ?? [];
    $error_history[] = [
      'attempt' => $new_attempts,
      'error' => $error,
      'timestamp' => gmdate('Y-m-d H:i:s'),
    ];

    $this->update(
      $this->table_name(),
      [
        'status' => 'pending', // Back to pending for retry
        'attempts' => $new_attempts,
        'last_error' => $error,
        'error_history' => wp_json_encode($error_history),
        'next_attempt_at' => $next_attempt_at,
        'locked_until' => null,
        'locked_by' => null,
      ],
      ['event_id' => $event_id]
    );
  }

  /**
   * Record a delivered-with-zero-listeners condition on the row (item 3).
   *
   * NOT part of IOutboxRepository — deliberately additive: the processor
   * guards the call with method_exists so consumer-authored repositories
   * predating this release keep working. Appends a structured note to
   * error_history and surfaces it in last_error; status is untouched (the
   * entry completed — unheard is a smell, not a failure).
   */
  public function note_delivered_unheard(string $event_id, string $note): void {
    $entry = $this->find_by_event_id($event_id);
    if (!$entry) return;

    $error_history = $entry->error_history ?? [];
    $error_history[] = [
      'condition' => 'delivered_unheard',
      'error' => $note,
      'attempt' => $entry->attempts,
      'timestamp' => gmdate('Y-m-d H:i:s'),
    ];

    $this->update(
      $this->table_name(),
      [
        'last_error' => $note,
        'error_history' => wp_json_encode($error_history),
      ],
      ['event_id' => $event_id]
    );
  }

  public function move_to_dlq(string $event_id, string $final_error = ''): void {
    $entry = $this->find_by_event_id($event_id);
    if (!$entry) return;

    // Prefer the real final error passed by the processor; fall back to the
    // row's last_error only when none was supplied. The final attempt skips
    // mark_failed, so last_error alone is the prior attempt's (stale).
    $final_error = $final_error !== '' ? $final_error : (string) $entry->last_error;

    // Insert into DLQ
    $this->insert(
      $this->dlq_table_name(),
      [
        'outbox_id' => $entry->id,
        'event_id' => $entry->event_id,
        'event_type' => $entry->event_type,
        'integration_action' => $entry->integration_action,
        'correlation_id' => $entry->correlation_id,
        'command_id' => $entry->command_id,
        'payload' => wp_json_encode($entry->payload, JSON_UNESCAPED_SLASHES),
        'attempts' => $entry->attempts,
        'error_history' => wp_json_encode($entry->error_history),
        'final_error' => $final_error,
        'moved_at' => gmdate('Y-m-d H:i:s'),
        'blog_id' => $entry->blog_id,
      ]
    );

    // Update outbox status
    $this->update(
      $this->table_name(),
      [
        'status' => 'dlq',
        'locked_until' => null,
        'locked_by' => null,
      ],
      ['event_id' => $event_id]
    );
  }

  public function release_stale_locks(int $timeout_seconds = 300): int {
    $cutoff = gmdate('Y-m-d H:i:s', time() - $timeout_seconds);

    return $this->connection()->execute(
      "UPDATE `{$this->table_name()}`
       SET locked_until = NULL, locked_by = NULL
       WHERE locked_until IS NOT NULL AND locked_until < ?",
      [$cutoff]
    );
  }

  public function cancel_duplicates(string $event_type, array $payload_signature): int {
    // For is_unique events, cancel older pending events of the same type
    // We compare by event_type only for simplicity; more sophisticated
    // implementations could hash the payload for exact matching
    return $this->connection()->execute(
      "UPDATE `{$this->table_name()}`
       SET status = 'cancelled'
       WHERE event_type = ?
         AND status = 'pending'
         AND is_unique = 1",
      [$event_type]
    );
  }

  public function get_stats(): array {
    $db = $this->connection();
    $table = $this->table_name();
    $rows = $db->fetch_all(
      "SELECT status, COUNT(*) as count FROM `$table` GROUP BY status"
    );

    $stats = [];
    foreach( $rows as $row ) {
      $stats[$row['status']] = (int) $row['count'];
    }

    // Also get DLQ count
    $dlq = $db->fetch_one(
      "SELECT COUNT(*) AS n FROM `{$this->dlq_table_name()}` WHERE resolved_at IS NULL"
    );
    $stats['dlq_unresolved'] = (int) ($dlq['n'] ?? 0);

    return $stats;
  }

  public function purge_completed(int $older_than_days = 30): int {
    $cutoff = gmdate('Y-m-d H:i:s', strtotime("-{$older_than_days} days"));

    return $this->connection()->execute(
      "DELETE FROM `{$this->table_name()}`
       WHERE status = 'completed' AND processed_at < ?",
      [$cutoff]
    );
  }

  // ── Relay pause ─────────────────────────────────────────────────────────────
  // Pauses are relay-lifecycle state, stored per-context (option scoped by
  // IDDDConfig), keyed by holder. They never touch rows; fetch_pending just skips
  // held event types. See tangible-ddd/docs/outbox-pause-design.md. The option
  // is autoloaded: the relay reads it on every fetch.

  public function set_pause(string $holder, string $selector, int $until = -1): void {
    $pauses = $this->read_pauses();
    $pauses[$holder] = ['selector' => $selector, 'until' => $until];
    update_option($this->pauses_option_key(), $pauses, true);
  }

  public function clear_pause(string $holder): void {
    $pauses = $this->read_pauses();
    if (!array_key_exists($holder, $pauses)) {
      return;
    }
    unset($pauses[$holder]);
    update_option($this->pauses_option_key(), $pauses, true);
  }

  public function is_paused(string $event_type): bool {
    $active = $this->active_pause_selectors();
    return in_array('*', $active, true) || in_array($event_type, $active, true);
  }

  private function pauses_option_key(): string {
    return $this->config->option('outbox_pauses');
  }

  /** @return array<string, array{selector: string, until: int}> */
  private function read_pauses(): array {
    $val = get_option($this->pauses_option_key(), []);
    return is_array($val) ? $val : [];
  }

  /**
   * Selectors of currently-active (non-expired) holds. May include '*'.
   * @return string[]
   */
  private function active_pause_selectors(): array {
    $now = time();
    $selectors = [];
    foreach ($this->read_pauses() as $hold) {
      $until = (int) ($hold['until'] ?? -1);
      if ($until !== -1 && $until <= $now) {
        continue; // expired
      }
      $selector = (string) ($hold['selector'] ?? '');
      if ($selector !== '') {
        $selectors[] = $selector;
      }
    }
    return array_values(array_unique($selectors));
  }

  /** @param array<string, mixed> $row column => value */
  private function insert(string $table, array $row): void {
    $this->connection()->execute(
      "INSERT INTO `$table` (" . implode(', ', array_keys($row)) . ")
       VALUES (" . implode(', ', array_fill(0, count($row), '?')) . ")",
      array_values($row)
    );
  }

  /**
   * @param array<string, mixed> $set column => value
   * @param array<string, mixed> $where column => value, ANDed
   */
  private function update(string $table, array $set, array $where): void {
    $assign = implode(', ', array_map(fn($column) => "$column = ?", array_keys($set)));
    $match = implode(' AND ', array_map(fn($column) => "$column = ?", array_keys($where)));
    $this->connection()->execute(
      "UPDATE `$table` SET $assign WHERE $match",
      array_merge(array_values($set), array_values($where))
    );
  }

  private function table_name(): string {
    return $this->config->table('integration_outbox');
  }

  private function dlq_table_name(): string {
    return $this->config->table('integration_dlq');
  }

  private function entry_from_row(object $row): OutboxEntry {
    return new OutboxEntry(
      id: (int) $row->id,
      event_id: $row->event_id,
      event_type: $row->event_type,
      integration_action: $row->integration_action,
      message_kind: $row->message_kind ?? 'event',
      transport: $row->transport ?? 'action_scheduler',
      queue: $row->queue ?? null,
      payload_bytes: (int) ($row->payload_bytes ?? 0),
      correlation_id: $row->correlation_id,
      sequence: (int) ($row->sequence ?? 1),
      command_id: $row->command_id,
      payload: json_decode($row->payload, true) ?? [],
      delay_seconds: (int) $row->delay_seconds,
      scheduled_at: $row->scheduled_at,
      is_unique: (bool) $row->is_unique,
      status: $row->status,
      attempts: (int) $row->attempts,
      max_attempts: (int) $row->max_attempts,
      next_attempt_at: $row->next_attempt_at ?? null,
      locked_until: $row->locked_until ?? null,
      locked_by: $row->locked_by ?? null,
      last_error: $row->last_error,
      error_history: $row->error_history ? json_decode($row->error_history, true) : null,
      created_at: $row->created_at,
      processed_at: $row->processed_at ?? null,
      blog_id: (int) $row->blog_id,
    );
  }

  private function generate_uuid(): string {
    // One mint, no fallback (0.3): wp_generate_uuid4() is mt_rand-based —
    // silently degrading event-id uniqueness (the ignited_by dedup key!) on
    // an entropy-less box was worse than failing loudly.
    return \TangibleDDD\Domain\Shared\Uuid::v4();
  }

  private function get_worker_id(): string {
    return gethostname() . '-' . getmypid();
  }
}
