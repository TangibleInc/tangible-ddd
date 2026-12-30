<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Adapter;

use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\Infra\Persistence\OutboxRepository;
use TangibleDDD\Runtime\HostDefaults;
use TangibleDDD\Runtime\IClock;
use TangibleDDD\Runtime\IHostConnection;
use TangibleDDD\Runtime\NestedTransactionRejected;
use TangibleDDD\Runtime\Outbox\Claim;
use TangibleDDD\Runtime\Outbox\IOutboxStore;
use TangibleDDD\Runtime\Outbox\IRelayPauseStore;
use TangibleDDD\Runtime\Outbox\IReportsClaimDeadLetters;
use TangibleDDD\Runtime\Outbox\OutboxRecord;
use TangibleDDD\Runtime\Outbox\OutboxWriteFailed;
use TangibleDDD\Runtime\SystemClock;

/**
 * The wp IOutboxStore on schema v10 (register 3.4; rulings on statuses;
 * WPC-3), fenced by `claim_token`, over `{prefix}_integration_outbox` and
 * `{prefix}_integration_dlq`, on the same connection as the
 * OutboxRepository it is built with: `$wpdb` (WpdbHostConnection) unless
 * the consumer's config supplies another (IProvidesHostConnection), so the
 * rows a command appends commit and roll back with the command's own
 * transaction.
 *
 * - append(): one row from the record, `scheduled_at` = the record's
 *   absolute UTC due_at and `delay_seconds` 0 (bug 3: no relative delay is
 *   stored, so no publisher can add it again, a request still running 0.6
 *   included). An is_unique record first cancels the UNLEASED `pending`
 *   rows with the same event type and payload signature (C26, O6). A failed
 *   insert throws OutboxWriteFailed.
 * - claim($limit, $now, $leaseSeconds): its own short transaction
 *   (NestedTransactionRejected inside an open one), `SELECT … FOR UPDATE
 *   SKIP LOCKED` of due (`scheduled_at <= $now`, `next_attempt_at <= $now`),
 *   lease-free, unpaused rows oldest first, then ONE update that sets a
 *   fresh per-row `claim_token` AND the 0.6 lock columns `locked_until`
 *   (= $now + $leaseSeconds) / `locked_by` (the worker), so a 0.6 copy
 *   running alongside during a deploy keeps excluding claimed rows. Time is
 *   the caller's $now, never the wall clock.
 * - CR-PDO-6 (IReportsClaimDeadLetters): a selected row that still carries
 *   a claim_token is a re-claim of an expired N lease (every outcome clears
 *   the token): it counts one attempt (`attempts + 1`, `last_error` =
 *   LEASE_EXPIRED_ERROR, an error_history entry), and Claim::$attempts
 *   includes it. When that reaches max_attempts the row is dead-lettered
 *   inside the claim's transaction (status `dlq`, lease cleared, DLQ row)
 *   and returned by take_claim_dead_letters(), not handed out. A row a 0.6
 *   copy leased (locked_until without claim_token) is not counted: 0.6
 *   counts its own attempts.
 * - accept() writes status `completed` (the 0.6 ENUM value; `accepted` is
 *   the port's read alias, so the purge and the counts treat rows from
 *   before and after the upgrade alike); retry_later() attempts + 1 in SQL, `next_attempt_at` =
 *   $nextAt, the error appended to `error_history`; dead_letter() counts the
 *   final attempt and inserts the DLQ row in one transaction. All three are
 *   fenced `WHERE event_id = ? AND claim_token = ?`: 0 rows = lease lost,
 *   false, nothing written.
 *
 * Time for the rows' own stamps (created_at, processed_at, moved_at) is the
 * host IClock (constructor, else HostDefaults, else SystemClock).
 *
 * Pauses: a WpRelayPauseStore (default) is applied in the claim's SQL; any
 * other IRelayPauseStore filters the selected rows before they are leased.
 *
 * The OutboxRepository argument gives the store its connection (unless
 * one is passed explicitly); the v10 store does not delegate any SQL to it.
 * Errors from the connection surface as OutboxWriteFailed, with the
 * connection's exception as the previous one.
 */
final class WpdbOutboxStore implements IOutboxStore, IReportsClaimDeadLetters {

  private readonly IRelayPauseStore $pauses;

  private readonly IHostConnection $db;

  private ?bool $mariadb = null;

  /** @var list<array{0: Claim, 1: string}> claim-time dead letters not yet taken by the relay step */
  private array $claim_dead_letters = [];

  public function __construct(
    OutboxRepository $repository,
    private readonly IDDDConfig $config,
    private readonly ?IClock $clock = null,
    ?IRelayPauseStore $pauses = null,
    ?IHostConnection $connection = null,
  ) {
    $this->pauses = $pauses ?? new WpRelayPauseStore($config, $clock);
    $this->db = $connection ?? $repository->connection();
  }

  /**
   * Whether the store writes through the global `$wpdb`, which Action
   * Scheduler also uses: only then can the relay submit and accept in one
   * transaction (ActionSchedulerTransport::shares_connection()).
   */
  public function shares_wpdb(): bool {
    return $this->db instanceof WpdbHostConnection && $this->db->is_global();
  }

  public function append(OutboxRecord $r): void {
    $payload = json_encode($r->payload, JSON_UNESCAPED_SLASHES);
    if (!is_string($payload)) {
      throw new OutboxWriteFailed("Outbox payload of {$r->event_id} is not JSON-encodable: " . json_last_error_msg());
    }
    $now = $this->stamp();

    if ($r->is_unique) {
      $signature = json_encode($r->payload_signature ?? $r->payload, JSON_UNESCAPED_SLASHES);
      // Before the v10 migration ran there is no claim_token column; the
      // 0.6 lock column alone marks a leased row then.
      $unclaimed = WpSchema::is_v10($this->config) ? 'claim_token IS NULL AND ' : '';
      $this->write("Cancelling duplicates of {$r->event_id}",
        "UPDATE `{$this->outbox()}` SET status = 'cancelled'
         WHERE event_type = ? AND status = 'pending' AND is_unique = 1
           AND {$unclaimed}(locked_until IS NULL OR locked_until <= ?)
           AND {$this->same_json_sql()}",
        [$r->event_type, $now, (string) $signature]);
    }

    $this->write("Outbox insert of {$r->event_id}",
      "INSERT INTO `{$this->outbox()}`
         (event_id, event_type, integration_action, message_kind, transport, queue, payload_bytes,
          correlation_id, sequence, command_id, payload, delay_seconds, scheduled_at, is_unique,
          status, attempts, max_attempts, created_at, blog_id)
       VALUES (?, ?, ?, 'event', 'action_scheduler', ?, ?, ?, ?, ?, ?, 0, ?, ?, 'pending', 0, ?, ?, ?)",
      [
        $r->event_id,
        $r->event_type,
        $r->integration_action,
        $this->config->prefix() . '-outbox',
        strlen($payload),
        $r->correlation_id,
        $r->sequence ?? 1,
        $r->command_id,
        $payload,
        $r->due_at->format('Y-m-d H:i:s'),
        $r->is_unique ? 1 : 0,
        $r->max_attempts,
        $now,
        $r->blog_id ?? (is_multisite() ? get_current_blog_id() : 1),
      ]);
  }

  public function claim(int $limit, \DateTimeImmutable $now, int $leaseSeconds): array {
    if ($this->db->in_transaction()) {
      throw new NestedTransactionRejected('IOutboxStore::claim() runs its own transaction and must be called outside one.');
    }
    if ($limit <= 0) {
      return [];
    }

    $at = $now->setTimezone(new \DateTimeZone('UTC'));
    [$exclude, $params] = $this->pauses instanceof WpRelayPauseStore ? $this->pauses->exclusion($at) : ['', []];
    if ($exclude === null) {
      return []; // a wildcard hold pauses everything
    }

    $leaseUntil = $at->modify('+' . max(0, $leaseSeconds) . ' seconds');
    $worker = substr(gethostname() . '-' . getmypid(), 0, 64);

    return $this->transaction(function () use ($limit, $at, $exclude, $params, $leaseUntil, $worker): array {
      $stamp = $at->format('Y-m-d H:i:s');
      try {
        $rows = $this->db->fetch_all(
          "SELECT * FROM `{$this->outbox()}`
           WHERE status = 'pending'
             AND scheduled_at <= ?
             AND (next_attempt_at IS NULL OR next_attempt_at <= ?)
             AND (locked_until IS NULL OR locked_until <= ?)
             $exclude
           ORDER BY scheduled_at ASC, id ASC
           LIMIT ?
           FOR UPDATE SKIP LOCKED",
          [$stamp, $stamp, $stamp, ...$params, $limit]
        );
      } catch (\Throwable $e) {
        throw new OutboxWriteFailed('Outbox claim failed: ' . $e->getMessage(), 0, $e);
      }

      $claims = [];
      foreach ($rows as $row) {
        $row = (object) $row;
        if (!$this->pauses instanceof WpRelayPauseStore && $this->pauses->is_paused((string) $row->event_type, $at)) {
          continue;
        }
        $token = bin2hex(random_bytes(16));
        // CR-PDO-6: a row that still carries a claim_token was claimed by N
        // and its holder died without an outcome (accept / retry_later /
        // dead_letter all clear the token). Its lease is expired (the SELECT
        // only takes lease-free rows), so this re-claim is one attempt.
        $reclaim = $row->claim_token !== null && $row->claim_token !== '';
        if ($reclaim) {
          // error_history is assigned before attempts, so it reads the old count.
          $this->write("Outbox claim of {$row->event_id}",
            "UPDATE `{$this->outbox()}`
             SET error_history = JSON_ARRAY_APPEND(COALESCE(error_history, JSON_ARRAY()), '$', JSON_OBJECT('attempt', attempts + 1, 'error', ?, 'timestamp', ?)),
                 attempts = attempts + 1, last_error = ?,
                 claim_token = ?, locked_until = ?, locked_by = ?
             WHERE id = ?",
            [self::LEASE_EXPIRED_ERROR, $stamp, self::LEASE_EXPIRED_ERROR, $token, $leaseUntil->format('Y-m-d H:i:s'), $worker, (int) $row->id]);
        } else {
          $this->write("Outbox claim of {$row->event_id}",
            "UPDATE `{$this->outbox()}` SET claim_token = ?, locked_until = ?, locked_by = ? WHERE id = ?",
            [$token, $leaseUntil->format('Y-m-d H:i:s'), $worker, (int) $row->id]);
        }
        $attempts = (int) $row->attempts + ($reclaim ? 1 : 0);
        $claim = new Claim((string) $row->event_id, $token, $leaseUntil, self::record($row), $attempts);
        if ($reclaim && $attempts >= (int) $row->max_attempts) {
          $error = sprintf('%s %d times; dead-lettered at claim', self::LEASE_EXPIRED_ERROR, $attempts);
          $this->deadLetterAtClaim($claim, $error, $stamp);
          $this->claim_dead_letters[] = [$claim, $error];
          continue;
        }
        $claims[] = $claim;
      }
      return $claims;
    });
  }

  public function take_claim_dead_letters(): array {
    $taken = $this->claim_dead_letters;
    $this->claim_dead_letters = [];
    return $taken;
  }

  /** Inside claim()'s transaction: the re-claimed row goes to the DLQ instead of being handed out. */
  private function deadLetterAtClaim(Claim $c, string $error, string $stamp): void {
    $n = $this->write("Dead-lettering {$c->event_id} at claim",
      "UPDATE `{$this->outbox()}`
       SET status = 'dlq', last_error = ?, locked_until = NULL, locked_by = NULL, claim_token = NULL
       WHERE event_id = ? AND claim_token = ?",
      [$error, $c->event_id, $c->token]);
    if ($n !== 1) {
      throw new OutboxWriteFailed("Dead-lettering {$c->event_id} at claim failed: the row lost its claim.");
    }
    $this->insert_dlq_row($c->event_id, $error, $stamp, 'at claim ');
  }

  private function insert_dlq_row(string $event_id, string $error, string $stamp, string $when = ''): void {
    $this->write("Dead-letter insert of {$event_id} {$when}",
      "INSERT INTO `{$this->dlq()}`
         (outbox_id, event_id, event_type, integration_action, correlation_id, command_id, payload, attempts, error_history, final_error, moved_at, blog_id)
       SELECT id, event_id, event_type, integration_action, correlation_id, command_id, payload, attempts, error_history, ?, ?, blog_id
       FROM `{$this->outbox()}` WHERE event_id = ?",
      [$error, $stamp, $event_id]);
  }

  public function accept(Claim $c, ?string $transportRef): bool {
    $n = $this->write("Outbox accept of {$c->event_id}",
      "UPDATE `{$this->outbox()}`
       SET status = 'completed', processed_at = ?, locked_until = NULL, locked_by = NULL, claim_token = NULL
       WHERE event_id = ? AND claim_token = ?",
      [$this->stamp(), $c->event_id, $c->token]);
    return $n === 1;
  }

  public function retry_later(Claim $c, string $error, \DateTimeImmutable $nextAt): bool {
    // error_history is assigned before attempts, so it reads the old count.
    $n = $this->write("Outbox retry_later of {$c->event_id}",
      "UPDATE `{$this->outbox()}`
       SET error_history = JSON_ARRAY_APPEND(COALESCE(error_history, JSON_ARRAY()), '$', JSON_OBJECT('attempt', attempts + 1, 'error', ?, 'timestamp', ?)),
           attempts = attempts + 1, last_error = ?, next_attempt_at = ?, status = 'pending',
           locked_until = NULL, locked_by = NULL, claim_token = NULL
       WHERE event_id = ? AND claim_token = ?",
      [$error, $this->stamp(), $error, $nextAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $c->event_id, $c->token]);
    return $n === 1;
  }

  public function dead_letter(Claim $c, string $error): bool {
    return $this->atomically(function () use ($c, $error): bool {
      $n = $this->write("Outbox dead_letter of {$c->event_id}",
        "UPDATE `{$this->outbox()}`
         SET attempts = attempts + 1, last_error = ?, status = 'dlq',
             locked_until = NULL, locked_by = NULL, claim_token = NULL
         WHERE event_id = ? AND claim_token = ?",
        [$error, $c->event_id, $c->token]);
      if ($n !== 1) {
        return false;
      }
      $this->insert_dlq_row($c->event_id, $error, $this->stamp());
      return true;
    });
  }

  /**
   * One statement on the store's connection; its error becomes an
   * OutboxWriteFailed naming $what.
   *
   * @param list<mixed> $params
   * @return int affected rows
   */
  private function write(string $what, string $sql, array $params): int {
    try {
      return $this->db->execute($sql, $params);
    } catch (OutboxWriteFailed $e) {
      throw $e;
    } catch (\Throwable $e) {
      throw new OutboxWriteFailed("$what failed: " . $e->getMessage(), 0, $e);
    }
  }

  /**
   * @template T
   * @param callable():T $work
   * @return T
   */
  private function atomically(callable $work): mixed {
    return $this->db->in_transaction() ? $work() : $this->transaction($work);
  }

  /**
   * $work in a transaction of its own on the store's connection: committed
   * when it returns, rolled back when it throws (the original exception is
   * rethrown; a failed ROLLBACK never replaces it).
   *
   * @template T
   * @param callable():T $work
   * @return T
   */
  private function transaction(callable $work): mixed {
    $this->db->begin();
    try {
      $result = $work();
    } catch (\Throwable $original) {
      try {
        $this->db->rollback();
      } catch (\Throwable) {
        // The original failure is the one to report.
      }
      throw $original;
    }
    $this->db->commit();
    return $result;
  }

  private static function record(object $row): OutboxRecord {
    $payload = json_decode((string) $row->payload, true);
    return new OutboxRecord(
      (string) $row->event_id,
      (string) $row->event_type,
      (string) $row->integration_action,
      $row->correlation_id ?? null,
      isset($row->sequence) ? (int) $row->sequence : null,
      $row->command_id ?? null,
      is_array($payload) ? $payload : [],
      new \DateTimeImmutable((string) $row->scheduled_at, new \DateTimeZone('UTC')),
      (bool) $row->is_unique,
      null,
      (int) $row->max_attempts,
      isset($row->blog_id) ? (int) $row->blog_id : null,
    );
  }

  private function stamp(): string {
    return ($this->clock ?? HostDefaults::get(IClock::class) ?? new SystemClock())->now()
      ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
  }

  private function outbox(): string {
    return $this->config->table('integration_outbox');
  }

  private function dlq(): string {
    return $this->config->table('integration_dlq');
  }

  /**
   * "The payload column holds the same JSON document as the bound
   * parameter", compared as documents (key order and whitespace do not
   * matter).
   *
   * MySQL compares its native JSON type with `= CAST(… AS JSON)`. MariaDB has
   * no JSON cast (its JSON type is text with a validity check) and compares
   * documents with JSON_EQUALS(), available from MariaDB 10.7.
   */
  private function same_json_sql(): string {
    return $this->is_mariadb() ? 'JSON_EQUALS(payload, ?)' : 'payload = CAST(? AS JSON)';
  }

  private function is_mariadb(): bool {
    if ($this->mariadb === null) {
      $version = $this->db instanceof WpdbHostConnection
        ? $this->db->server_info()
        : (string) ($this->db->fetch_one('SELECT VERSION() AS v')['v'] ?? '');
      $this->mariadb = stripos($version, 'mariadb') !== false;
    }
    return $this->mariadb;
  }
}
