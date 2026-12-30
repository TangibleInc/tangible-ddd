<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Adapter;

use TangibleDDD\IncorrectUsage;
use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\Infra\IProvidesHostConnection;
use TangibleDDD\Runtime\IHostConnection;
use TangibleDDD\Runtime\NestedTransactionRejected;

/**
 * IHostConnection over WordPress' global `$wpdb`: the connection every
 * framework store on WordPress used before a consumer could supply its own.
 *
 * - Parameters: wpdb has no bound parameters, so `?` and `:name`
 *   placeholders outside quoted literals are rewritten for wpdb::prepare():
 *   int and bool as %d, string and float as %s, null as a literal NULL.
 *   Every literal `%` in the SQL is doubled first, so prepare() keeps it.
 *   Mixing `?` and `:name`, a missing or unused parameter, or a value of any
 *   other type is refused with \InvalidArgumentException.
 * - Errors: wpdb::query() returns false and leaves the message in
 *   last_error; here that throws WpdbQueryFailed, with the MySQL error
 *   number as its code when the mysqli handle is reachable.
 * - Transactions: on the global `$wpdb`, counted in WpdbTransactionDepth,
 *   which the checked and the 0.6 wpdb boundaries share, so a transaction
 *   TransactionMiddleware opened is open here too. An injected wpdb that is
 *   not the global one is a session of its own and counts its own.
 *   begin() inside an open transaction throws NestedTransactionRejected:
 *   MySQL would otherwise commit it implicitly. Transactions opened with a
 *   raw `START TRANSACTION` are invisible. When the connection is lost while
 *   a transaction is open, the next statement or commit() throws
 *   TransactionFailed (WpdbConnectionWatch).
 *
 * The wpdb is read from the global per call unless one is injected, so a
 * late `$wpdb` swap is honoured, as the stores did before.
 */
final class WpdbHostConnection implements IHostConnection {

  private const MYSQL_DUPLICATE_ENTRY = 1062;

  /** Open transactions of an injected, non-global wpdb (the global one uses WpdbTransactionDepth). */
  private int $own_depth = 0;

  public function __construct(private readonly ?\wpdb $wpdb = null) {}

  /**
   * The connection a consumer's framework stores write through: the one its
   * config supplies (IProvidesHostConnection), else `$wpdb`.
   */
  public static function for(IDDDConfig $config): IHostConnection {
    return $config instanceof IProvidesHostConnection ? $config->host_connection() : new self();
  }

  public function execute(string $sql, array $params = []): int {
    $db = $this->db();
    $result = $db->query($this->bind($db, $sql, $params));
    if ($result === false) {
      throw $this->failure($db, $sql);
    }
    return is_int($result) ? $result : 0;
  }

  public function fetch_all(string $sql, array $params = []): array {
    $db = $this->db();
    $rows = $db->get_results($this->bind($db, $sql, $params), ARRAY_A);
    // get_results() returns [] or null on an error and leaves it in
    // last_error, which every query resets first.
    if ((string) $db->last_error !== '') {
      throw $this->failure($db, $sql);
    }
    return is_array($rows) ? array_values($rows) : [];
  }

  public function fetch_one(string $sql, array $params = []): ?array {
    $db = $this->db();
    $row = $db->get_row($this->bind($db, $sql, $params), ARRAY_A);
    if ((string) $db->last_error !== '') {
      throw $this->failure($db, $sql);
    }
    return is_array($row) ? $row : null;
  }

  public function last_insert_id(): string {
    return (string) $this->db()->insert_id;
  }

  public function begin(): void {
    if ($this->depth() > 0) {
      throw new NestedTransactionRejected('A WordPress transaction is already open on this request; begin() does not nest.');
    }
    $db = $this->db();
    if ($db->query('START TRANSACTION') === false) {
      throw $this->failure($db, 'START TRANSACTION');
    }
    $this->is_global() ? WpdbTransactionDepth::enter() : $this->own_depth++;
    WpdbConnectionWatch::start($db);
  }

  public function commit(): void {
    $this->end('COMMIT', WpdbConnectionWatch::commit(...));
  }

  public function rollback(): void {
    $this->end('ROLLBACK', static fn (\wpdb $db): bool => WpdbConnectionWatch::stop($db) || $db->query('ROLLBACK') !== false);
  }

  public function in_transaction(): bool {
    return $this->depth() > 0;
  }

  public function is_duplicate_key(\Throwable $e): bool {
    for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
      if ($cause instanceof WpdbQueryFailed && $cause->getCode() === self::MYSQL_DUPLICATE_ENTRY) {
        return true;
      }
    }
    return false;
  }

  /** The server's version string (mysqli's server info, no query). */
  public function server_info(): string {
    return (string) $this->db()->db_server_info();
  }

  /** Whether this connection is the global `$wpdb`, which Action Scheduler also writes through. */
  public function is_global(): bool {
    return $this->wpdb === null || $this->wpdb === ($GLOBALS['wpdb'] ?? null);
  }

  /** @param \Closure(\wpdb): bool $run false when wpdb reports a failure */
  private function end(string $statement, \Closure $run): void {
    if ($this->depth() === 0) {
      throw new IncorrectUsage("$statement without an open transaction.");
    }
    $db = $this->db();
    try {
      if (!$run($db)) {
        throw $this->failure($db, $statement);
      }
    } finally {
      $this->is_global() ? WpdbTransactionDepth::leave() : $this->own_depth = max(0, $this->own_depth - 1);
    }
  }

  private function depth(): int {
    return $this->is_global() ? WpdbTransactionDepth::current() : $this->own_depth;
  }

  /** @param array<int|string, mixed> $params */
  private function bind(\wpdb $db, string $sql, array $params): string {
    if ($params === []) {
      return $sql;
    }
    $named = !array_is_list($params);
    $format = '';
    $args = [];
    $used = [];
    $position = 0;
    $length = strlen($sql);
    $quote = null;

    for ($i = 0; $i < $length; $i++) {
      $char = $sql[$i];
      if ($char === '%') {
        $format .= '%%';
        continue;
      }
      if ($quote !== null) {
        $format .= $char;
        if ($char === '\\' && $quote !== '`' && $i + 1 < $length) {
          $format .= $sql[++$i] === '%' ? '%%' : $sql[$i];
        } elseif ($char === $quote) {
          $quote = null;
        }
        continue;
      }
      if ($char === "'" || $char === '"' || $char === '`') {
        $quote = $char;
        $format .= $char;
        continue;
      }
      if ($char === '?') {
        if ($named) {
          throw new \InvalidArgumentException('Positional `?` placeholder in SQL bound with named parameters.');
        }
        if (!array_key_exists($position, $params)) {
          throw new \InvalidArgumentException("No parameter for placeholder #$position.");
        }
        $format .= $this->placeholder($params[$position], $args);
        $used[$position++] = true;
        continue;
      }
      if ($char === ':' && $i + 1 < $length && preg_match('/[A-Za-z_]/', $sql[$i + 1]) === 1
        && ($i === 0 || $sql[$i - 1] !== ':')) {
        preg_match('/[A-Za-z_][A-Za-z0-9_]*/', $sql, $match, 0, $i + 1);
        $name = $match[0];
        if (!$named) {
          throw new \InvalidArgumentException("Named placeholder :$name in SQL bound with positional parameters.");
        }
        $key = array_key_exists($name, $params) ? $name : ':' . $name;
        if (!array_key_exists($key, $params)) {
          throw new \InvalidArgumentException("No parameter for placeholder :$name.");
        }
        $format .= $this->placeholder($params[$key], $args);
        $used[$key] = true;
        $i += strlen($name);
        continue;
      }
      $format .= $char;
    }

    if (count($used) !== count($params)) {
      throw new \InvalidArgumentException(sprintf('%d parameter(s) given, %d used by the SQL.', count($params), count($used)));
    }

    return $args === [] ? str_replace('%%', '%', $format) : (string) $db->prepare($format, ...$args);
  }

  /** @param list<int|string> $args */
  private function placeholder(mixed $value, array &$args): string {
    if ($value === null) {
      return 'NULL';
    }
    if (is_bool($value) || is_int($value)) {
      $args[] = (int) $value;
      return '%d';
    }
    if (is_string($value) || is_float($value)) {
      $args[] = (string) $value;
      return '%s';
    }
    throw new \InvalidArgumentException('Cannot bind a value of type ' . get_debug_type($value) . '.');
  }

  private function failure(\wpdb $db, string $sql): WpdbQueryFailed {
    $handle = $db->dbh ?? null;
    $errno = $handle instanceof \mysqli ? mysqli_errno($handle) : 0;
    $message = (string) $db->last_error;
    if ($errno === 0 && str_starts_with($message, 'Duplicate entry')) {
      $errno = self::MYSQL_DUPLICATE_ENTRY;
    }
    return new WpdbQueryFailed(sprintf('wpdb query failed: %s [%s]', $message !== '' ? $message : 'unknown error', strtok($sql, "\n")), $errno);
  }

  private function db(): \wpdb {
    return $this->wpdb ?? $GLOBALS['wpdb'];
  }
}
