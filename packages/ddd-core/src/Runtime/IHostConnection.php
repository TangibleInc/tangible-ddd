<?php

declare(strict_types=1);

namespace TangibleDDD\Runtime;

/**
 * The host's own database connection (register 3.3): the "`$db` somewhere"
 * of a host. The host passes the connection its own repositories already
 * use; that shared connection is the only thing atomicity needs. ddd-core
 * never opens, closes or reconfigures it.
 *
 * A port, so it lives in Runtime: the PDO defaults implement it with
 * PdoConnection, WordPress with WpdbHostConnection (or the connection a
 * consumer supplies through IProvidesHostConnection). The older name
 * TangibleDDD\Defaults\Pdo\IHostConnection extends it unchanged.
 *
 * Error behaviour: every method throws on failure; nothing returns false.
 *
 * Transactions: begin() inside an open transaction throws (it never nests
 * and never commits the open one implicitly). in_transaction() is true from
 * begin() until commit() or rollback(), including a transaction the host
 * opened through its own API on the same connection.
 *
 * Parameters: a list binds positional `?` placeholders, a string-keyed map
 * binds `:name` placeholders. `int` (and `bool`, as 0/1) values are bound as
 * integers, so `LIMIT ?` works under emulated prepares; `null` as NULL;
 * everything else as a string.
 *
 * is_duplicate_key() matches the driver error code of a unique-key violation
 * only (MySQL 1062, Postgres 23505), never the SQLSTATE class 23000, which
 * also covers foreign-key and NOT NULL violations and would make
 * insert_ignited() silently drop an ignition.
 *
 * A host on another driver (CodeIgniter 4 on MySQLi, for instance)
 * implements this interface over its own handle in about 40 lines.
 */
interface IHostConnection {

  /** @param array<int|string, mixed> $params @return int affected rows */
  public function execute(string $sql, array $params = []): int;

  /** @param array<int|string, mixed> $params @return list<array<string, mixed>> */
  public function fetch_all(string $sql, array $params = []): array;

  /** @param array<int|string, mixed> $params @return array<string, mixed>|null the first row, or null */
  public function fetch_one(string $sql, array $params = []): ?array;

  public function last_insert_id(): string;

  public function begin(): void;

  public function commit(): void;

  public function rollback(): void;

  public function in_transaction(): bool;

  public function is_duplicate_key(\Throwable $e): bool;
}
