<?php

namespace TangibleDDD\Tests\Fakes;

/**
 * A wpdb stub whose prepare() substitutes %d and %s the way wpdb does (%s
 * quoted and slash-escaped, `%%` back to `%`), and whose query() records the
 * final SQL. Statements matching $fail_on fail as wpdb fails: query() returns
 * false and last_error holds $error.
 *
 * inserts() reads the recorded INSERT ... VALUES statements back into
 * column => value rows, so a test can assert what a store wrote through
 * WpdbHostConnection without a database.
 */
class SqlRecordingWpdb extends \wpdb {

  /** @var list<string> */
  public array $queries = [];

  public function __construct(
    private readonly ?string $fail_on = null,
    private readonly string $error = 'Duplicate entry \'x\' for key \'event_id\'',
  ) {}

  public function prepare(string $query, ...$args): string {
    $i = 0;
    $sql = preg_replace_callback('/%%|%d|%s/', function( array $m ) use ( &$i, $args ) {
      if( $m[0] === '%%' ) {
        return '%';
      }
      $value = $args[$i++];
      return $m[0] === '%d' ? (string) (int) $value : "'" . addslashes((string) $value) . "'";
    }, $query);
    return (string) $sql;
  }

  public function query(string $query) {
    $this->queries[] = $query;
    if( $this->fail_on !== null && preg_match($this->fail_on, $query) === 1 ) {
      $this->last_error = $this->error;
      return false;
    }
    $this->last_error = '';
    return 1;
  }

  /** @return list<array{table: string, row: array<string, int|string|null>}> */
  public function inserts(): array {
    $found = [];
    foreach( $this->queries as $sql ) {
      if( preg_match('/^\s*INSERT INTO `([^`]+)`\s*\(([^)]*)\)\s*VALUES\s*\((.*)\)\s*$/s', $sql, $m) !== 1 ) {
        continue;
      }
      $columns = array_map('trim', explode(',', $m[2]));
      $found[] = ['table' => $m[1], 'row' => array_combine($columns, self::values($m[3]))];
    }
    return $found;
  }

  /** @return list<int|string|null> */
  private static function values(string $list): array {
    preg_match_all("/\s*('(?:[^'\\\\]|\\\\.)*'|NULL|-?\d+)\s*(?:,|$)/s", $list, $m);
    return array_map(static function( string $token ) {
      if( $token === 'NULL' ) {
        return null;
      }
      if( $token[0] === "'" ) {
        return stripslashes(substr($token, 1, -1));
      }
      return (int) $token;
    }, $m[1]);
  }
}
