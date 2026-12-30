<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Adapter;

use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\Runtime\Effects\EffectEntry;
use TangibleDDD\Runtime\Effects\EffectResult;
use TangibleDDD\Runtime\Effects\EffectState;
use TangibleDDD\Runtime\Effects\ITracksEffectState;
use TangibleDDD\Runtime\HostDefaults;
use TangibleDDD\Runtime\IClock;
use TangibleDDD\Runtime\IHostConnection;
use TangibleDDD\Runtime\SystemClock;

/**
 * The wp IEffectJournal with entry states (D1, E2) on one consumer's
 * `{prefix}_ddd_effect_journal` (schema v14), on the connection the
 * consumer's repositories use (WpdbHostConnection::for()): mark_recorded()
 * and invalidate() commit or roll back with the command that calls them, and
 * store(), which EffectMiddleware calls outside any transaction, commits at
 * once.
 *
 * Same contract as PdoEffectJournal and DbalEffectJournal, with two
 * differences that come from WordPress:
 *
 * - A key over 191 characters is refused by every method, find included, so
 *   before the effect performs. WordPress turns off MySQL's strict mode, and
 *   the column would otherwise cut the key short without an error.
 * - result_json is plain ASCII (non-ASCII characters are \u-escaped), so it
 *   can be stored whatever character set the site's tables use.
 *
 * Rows are kept for good: deleting one lets its effect perform again.
 * Storage failures and corrupt rows throw \RuntimeException.
 */
final class WpdbEffectJournal implements ITracksEffectState {

  private const MAX_KEY = 191;
  private const TIME = 'Y-m-d H:i:s.u';
  private const COLUMNS = 'idempotency_key, result_json, external_ref, performed_at, recorded_at';

  private readonly string $table;
  private readonly IHostConnection $db;

  public function __construct(IDDDConfig $config, private readonly ?IClock $clock = null) {
    $this->table = $config->table('ddd_effect_journal');
    $this->db = WpdbHostConnection::for($config);
  }

  public function find(string $key): ?EffectResult {
    return $this->find_entry($key)?->result;
  }

  public function store(string $key, EffectResult $r): void {
    self::check($key);
    try {
      $json = json_encode((object) $r->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    } catch (\JsonException $e) {
      throw new \RuntimeException("Effect result for '$key' does not encode as JSON: " . $e->getMessage(), 0, $e);
    }
    $now = $this->now();
    $this->guard('store', $key, fn () => $this->db->execute(
      "INSERT INTO `{$this->table}` (idempotency_key, result_json, external_ref, performed_at) VALUES (?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE result_json = ?, external_ref = ?, performed_at = ?, recorded_at = NULL, invalidated_at = NULL",
      [$key, $json, $r->external_ref, $now, $json, $r->external_ref, $now]
    ));
  }

  public function invalidate(string $key, string $reason): void {
    self::check($key);
    $this->guard('invalidate', $key, fn () => $this->db->execute(
      "UPDATE `{$this->table}` SET invalidated_at = ?, invalidation_reason = ?, invalidations = invalidations + 1
       WHERE idempotency_key = ? AND invalidated_at IS NULL",
      [$this->now(), $reason, $key]
    ));
  }

  public function mark_recorded(string $key): void {
    self::check($key);
    $this->guard('mark_recorded', $key, fn () => $this->db->execute(
      "UPDATE `{$this->table}` SET recorded_at = ? WHERE idempotency_key = ? AND invalidated_at IS NULL",
      [$this->now(), $key]
    ));
  }

  public function find_entry(string $key): ?EffectEntry {
    self::check($key);
    $row = $this->guard('find', $key, fn () => $this->db->fetch_one(
      'SELECT ' . self::COLUMNS . " FROM `{$this->table}` WHERE idempotency_key = ? AND invalidated_at IS NULL",
      [$key]
    ));
    return $row === null ? null : self::entry($row);
  }

  public function find_unrecorded(\DateTimeImmutable $performed_before, int $limit): array {
    if ($limit <= 0) {
      return [];
    }
    $rows = $this->guard('find_unrecorded', '*', fn () => $this->db->fetch_all(
      'SELECT ' . self::COLUMNS . " FROM `{$this->table}`
        WHERE recorded_at IS NULL AND invalidated_at IS NULL AND performed_at < ?
        ORDER BY performed_at, idempotency_key LIMIT ?",
      [self::utc($performed_before), $limit]
    ));
    return array_map(self::entry(...), $rows);
  }

  /** @param array<string, mixed> $row */
  private static function entry(array $row): EffectEntry {
    $key = (string) $row['idempotency_key'];
    $data = json_decode((string) $row['result_json'], true);
    if (!is_array($data)) {
      throw new \RuntimeException("Effect journal entry '$key' is not a JSON object.");
    }
    $recorded = $row['recorded_at'] === null ? null : self::time((string) $row['recorded_at']);
    return new EffectEntry(
      $key,
      new EffectResult($data, $row['external_ref'] === null ? null : (string) $row['external_ref']),
      $recorded === null ? EffectState::Performed : EffectState::Recorded,
      self::time((string) $row['performed_at']),
      $recorded,
    );
  }

  private static function check(string $key): void {
    if (mb_strlen($key, 'UTF-8') > self::MAX_KEY) {
      throw new \RuntimeException(sprintf('Effect idempotency key is longer than %d characters: %s…', self::MAX_KEY, mb_substr($key, 0, 60, 'UTF-8')));
    }
  }

  private function guard(string $operation, string $key, callable $statement): mixed {
    try {
      return $statement();
    } catch (\Throwable $e) {
      throw new \RuntimeException("Effect journal $operation('$key') failed: " . $e->getMessage(), 0, $e);
    }
  }

  private function now(): string {
    return self::utc(($this->clock ?? HostDefaults::get(IClock::class) ?? new SystemClock())->now());
  }

  private static function utc(\DateTimeImmutable $t): string {
    return $t->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME);
  }

  private static function time(string $value): \DateTimeImmutable {
    return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
  }
}
