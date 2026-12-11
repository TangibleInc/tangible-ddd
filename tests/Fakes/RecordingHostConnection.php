<?php

namespace TangibleDDD\Tests\Fakes;

use TangibleDDD\Runtime\IHostConnection;

/**
 * A connection a consumer supplies (IProvidesHostConnection), recorded: each
 * statement with its parameters, and the transaction calls. fetch_all() and
 * fetch_one() answer from $rows (empty by default). It has its own
 * transaction state, independent of $wpdb's.
 */
final class RecordingHostConnection implements IHostConnection {

  /** @var list<array{0: string, 1: array<int|string, mixed>}> */
  public array $statements = [];

  /** @var list<string> begin / commit / rollback, in order */
  public array $transactions = [];

  private bool $open = false;

  /** When set, execute() throws it. */
  public ?\Throwable $fail_with = null;

  /** @param list<array<string, mixed>> $rows */
  public function __construct(public array $rows = []) {}

  public function execute(string $sql, array $params = []): int {
    $this->statements[] = [$sql, $params];
    if( $this->fail_with !== null ) {
      throw $this->fail_with;
    }
    return 1;
  }

  public function fetch_all(string $sql, array $params = []): array {
    $this->statements[] = [$sql, $params];
    return $this->rows;
  }

  public function fetch_one(string $sql, array $params = []): ?array {
    $this->statements[] = [$sql, $params];
    return $this->rows[0] ?? null;
  }

  public function last_insert_id(): string {
    return '0';
  }

  public function begin(): void {
    $this->transactions[] = 'begin';
    $this->open = true;
  }

  public function commit(): void {
    $this->transactions[] = 'commit';
    $this->open = false;
  }

  public function rollback(): void {
    $this->transactions[] = 'rollback';
    $this->open = false;
  }

  public function in_transaction(): bool {
    return $this->open;
  }

  public function is_duplicate_key(\Throwable $e): bool {
    return false;
  }

  /** The SQL of every recorded statement whose text starts with $verb. @return list<string> */
  public function sql_starting_with(string $verb): array {
    return array_values(array_map(
      static fn (array $s) => $s[0],
      array_filter($this->statements, static fn (array $s) => str_starts_with(ltrim($s[0]), $verb))
    ));
  }
}
