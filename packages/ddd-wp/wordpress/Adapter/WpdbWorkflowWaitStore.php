<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Adapter;

use TangibleDDD\Application\BehaviourWorkflows\IWorkflowWaitStore;
use TangibleDDD\Application\BehaviourWorkflows\WaitState;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowWait;
use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\Runtime\Support\Log;

/**
 * The wp IWorkflowWaitStore on schema v12: `{prefix}_behaviour_workflow_waits`
 * and `{prefix}_behaviour_workflow_wait_routes`, on $wpdb, the connection of
 * the wakeups and of the framework's workflow repositories.
 *
 * settle() is one conditional UPDATE. Of two transactions, the second waits
 * for the first one's row lock and then finds the wait no longer open.
 *
 * Every failed query throws \RuntimeException, reads included: a wait that
 * could not be looked up is not a wait that is gone.
 */
final class WpdbWorkflowWaitStore implements IWorkflowWaitStore {

  public function __construct(private readonly IDDDConfig $config) {}

  public function open(WorkflowWait $wait): void {
    $this->write(self::insert_sql($this->waits(), [
      'id' => $wait->id,
      'workflow_id' => $wait->workflow_id,
      'open_workflow_id' => $wait->workflow_id,
      'state' => WaitState::Open->value,
      'handler' => $wait->handler,
      'behaviour_idx' => $wait->behaviour_idx,
      'phase' => $wait->phase,
      'awaited' => $wait->encode_on(),
      'goes_on' => (int) $wait->goes_on,
      'due_at' => self::to_db($wait->due_at),
      'opened_at' => self::to_db($wait->opened_at),
      'correlation_id' => $wait->correlation_id,
      'blog_id' => is_multisite() ? get_current_blog_id() : 1,
    ]), "open the wait of workflow #{$wait->workflow_id}");

    foreach ($wait->routes() as $route) {
      $this->write(self::insert_sql($this->routes(), [
        'wait_id' => $wait->id,
        'route_key' => self::route_key($route->event_class, $route->await_key),
        'event_class' => $route->event_class,
        'await_key' => $route->await_key,
      ]), "route {$route->event_class} to workflow #{$wait->workflow_id}");
    }
  }

  public function find(string $id): ?WorkflowWait {
    return $this->one(self::db()->prepare("SELECT * FROM `{$this->waits()}` WHERE id = %s", $id));
  }

  public function open_wait_of(int $workflow_id): ?WorkflowWait {
    return $this->one(self::db()->prepare("SELECT * FROM `{$this->waits()}` WHERE open_workflow_id = %d", $workflow_id));
  }

  public function awaiting(array $event_classes, ?string $await_key): array {
    $keys = [];
    foreach ($event_classes as $class) {
      $keys[] = self::route_key($class, '');
      if ($await_key !== null && $await_key !== '') {
        $keys[] = self::route_key($class, $await_key);
      }
    }
    $in = implode(', ', array_fill(0, count($keys), '%s'));
    $rows = self::db()->get_results(self::db()->prepare(
      "SELECT w.* FROM `{$this->waits()}` w
       WHERE w.state = 'open' AND w.id IN (SELECT r.wait_id FROM `{$this->routes()}` r WHERE r.route_key IN ($in))
       ORDER BY w.opened_at, w.id",
      ...$keys
    ));
    $this->assert_read();
    $waits = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
      try {
        $waits[] = self::wait_from_row($row);
      } catch (\Throwable $e) {
        Log::write(null, "[ddd-workflow] the wait of workflow #{$row->workflow_id} cannot be read, so no event wakes it: {$e->getMessage()}", 'error');
      }
    }
    return $waits;
  }

  public function settle(string $id, string $wake_key): bool {
    return $this->write(self::db()->prepare(
      "UPDATE `{$this->waits()}` SET state = 'settled', settled_by = %s, open_workflow_id = NULL WHERE id = %s AND state = 'open'",
      $wake_key,
      $id
    ), "settle wait $id") === 1;
  }

  public function move(string $id, WaitState $from, WaitState $to): bool {
    return $this->write(self::db()->prepare(
      "UPDATE `{$this->waits()}` SET state = %s WHERE id = %s AND state = %s",
      $to->value,
      $id,
      $from->value
    ), "move wait $id to {$to->value}") === 1;
  }

  public function delete(string $id): void {
    $this->write(self::db()->prepare("DELETE FROM `{$this->routes()}` WHERE wait_id = %s", $id), "delete the routes of wait $id");
    $this->write(self::db()->prepare("DELETE FROM `{$this->waits()}` WHERE id = %s", $id), "delete wait $id");
  }

  public function forget_finished(int $workflow_id): void {
    $finished = self::db()->get_col(self::db()->prepare("SELECT id FROM `{$this->waits()}` WHERE workflow_id = %d AND state <> 'open'", $workflow_id));
    $this->assert_read();
    foreach ((array) $finished as $id) {
      $this->delete((string) $id);
    }
  }

  /** The class name is stored without its leading backslash and compared exactly; a PHP class name differs from another in more than case. */
  private static function route_key(string $event_class, string $await_key): string {
    return sha1(ltrim($event_class, '\\') . "\0" . $await_key);
  }

  private function one(string $sql): ?WorkflowWait {
    $row = self::db()->get_row($sql);
    $this->assert_read();
    return is_object($row) ? self::wait_from_row($row) : null;
  }

  private static function wait_from_row(object $row): WorkflowWait {
    return new WorkflowWait(
      (string) $row->id,
      (int) $row->workflow_id,
      (string) $row->handler,
      (int) $row->behaviour_idx,
      (int) $row->phase,
      WorkflowWait::decode_on((string) $row->awaited),
      (bool) (int) $row->goes_on,
      $row->due_at === null ? null : self::from_db((string) $row->due_at),
      self::from_db((string) $row->opened_at),
      $row->correlation_id === null ? null : (string) $row->correlation_id,
      WaitState::from((string) $row->state),
      $row->settled_by === null ? null : (string) $row->settled_by,
    );
  }

  /** wpdb answers a failed read like an empty one; only last_error tells (it is reset per query). */
  private function assert_read(): void {
    if (self::db()->last_error !== '') {
      throw new \RuntimeException('Reading workflow waits failed: ' . self::db()->last_error);
    }
  }

  /** @return int rows affected */
  private function write(string $sql, string $what): int {
    $affected = self::db()->query($sql);
    if ($affected === false) {
      throw new \RuntimeException("Could not $what: " . self::db()->last_error);
    }
    return (int) $affected;
  }

  /** @param array<string, string|int|null> $row */
  private static function insert_sql(string $table, array $row): string {
    $given = array_filter($row, static fn (string|int|null $value) => $value !== null);
    return self::db()->prepare(
      sprintf('INSERT INTO `%s` (%s) VALUES (%s)', $table, implode(', ', array_keys($given)), implode(', ', array_map(static fn (string|int $v) => is_int($v) ? '%d' : '%s', $given))),
      ...array_values($given)
    );
  }

  private static function to_db(?\DateTimeImmutable $at): ?string {
    return $at?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
  }

  private static function from_db(string $at): \DateTimeImmutable {
    return new \DateTimeImmutable($at, new \DateTimeZone('UTC'));
  }

  private function waits(): string {
    return $this->config->table('behaviour_workflow_waits');
  }

  private function routes(): string {
    return $this->config->table('behaviour_workflow_wait_routes');
  }

  private static function db(): \wpdb {
    return $GLOBALS['wpdb'];
  }
}
