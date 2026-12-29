<?php

declare(strict_types=1);

namespace TangibleDDD\Symfony\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use TangibleDDD\Application\BehaviourWorkflows\IWorkflowWaitStore;
use TangibleDDD\Application\BehaviourWorkflows\WaitState;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowWait;
use TangibleDDD\Runtime\Support\Log;

/**
 * IWorkflowWaitStore on Postgres 16 (schema 012), on the domain connection:
 * the one the workflow stores, the wakeups and the boundary use.
 *
 * settle() is one conditional UPDATE. Of two transactions, the second waits
 * for the first one's row lock and then finds the wait no longer open.
 * Storage errors propagate; a second open wait for a run is DBAL's
 * UniqueConstraintViolationException (a \RuntimeException).
 */
final class DbalWorkflowWaitStore implements IWorkflowWaitStore {

  private readonly string $waits;
  private readonly string $routes;

  public function __construct(private readonly Connection $connection, string $tablePrefix = '') {
    $names = TableNames::of($tablePrefix);
    $this->waits = $names->table('ddd_behaviour_workflow_waits');
    $this->routes = $names->table('ddd_behaviour_workflow_wait_routes');
  }

  public function open(WorkflowWait $wait): void {
    $this->connection->insert($this->waits, [
      'id' => $wait->id,
      'workflow_id' => $wait->workflow_id,
      'state' => WaitState::Open->value,
      'handler' => $wait->handler,
      'behaviour_idx' => $wait->behaviour_idx,
      'phase' => $wait->phase,
      'awaited' => $wait->encode_on(),
      'goes_on' => $wait->goes_on,
      'due_at' => $wait->due_at === null ? null : Time::to_db($wait->due_at),
      'opened_at' => Time::to_db($wait->opened_at),
      'correlation_id' => $wait->correlation_id,
    ], [
      'workflow_id' => ParameterType::INTEGER, 'behaviour_idx' => ParameterType::INTEGER,
      'phase' => ParameterType::INTEGER, 'goes_on' => ParameterType::BOOLEAN,
    ]);
    foreach ($wait->routes() as $route) {
      $this->connection->insert($this->routes, [
        'wait_id' => $wait->id, 'event_class' => ltrim($route->event_class, '\\'), 'await_key' => $route->await_key,
      ]);
    }
  }

  public function find(string $id): ?WorkflowWait {
    $row = $this->connection->fetchAssociative("SELECT * FROM {$this->waits} WHERE id = ?", [$id]);
    return $row === false ? null : self::wait_from_row($row);
  }

  public function open_wait_of(int $workflow_id): ?WorkflowWait {
    $row = $this->connection->fetchAssociative("SELECT * FROM {$this->waits} WHERE workflow_id = ? AND state = 'open'", [$workflow_id], [ParameterType::INTEGER]);
    return $row === false ? null : self::wait_from_row($row);
  }

  public function awaiting(array $event_classes, ?string $await_key): array {
    $rows = $this->connection->fetchAllAssociative(
      "SELECT w.* FROM {$this->waits} w
        WHERE w.state = 'open' AND EXISTS (
          SELECT 1 FROM {$this->routes} r WHERE r.wait_id = w.id AND r.event_class IN (?) AND r.await_key IN (?))
        ORDER BY w.opened_at, w.id",
      [array_map(static fn (string $class) => ltrim($class, '\\'), $event_classes), $await_key === null ? [''] : ['', $await_key]],
      [ArrayParameterType::STRING, ArrayParameterType::STRING]
    );
    $waits = [];
    foreach ($rows as $row) {
      try {
        $waits[] = self::wait_from_row($row);
      } catch (\Throwable $e) {
        Log::write(null, "[ddd-workflow] the wait of workflow #{$row['workflow_id']} cannot be read, so no event wakes it: {$e->getMessage()}", 'error');
      }
    }
    return $waits;
  }

  public function settle(string $id, string $wake_key): bool {
    return $this->connection->executeStatement(
      "UPDATE {$this->waits} SET state = 'settled', settled_by = ? WHERE id = ? AND state = 'open'",
      [$wake_key, $id]
    ) === 1;
  }

  public function move(string $id, WaitState $from, WaitState $to): bool {
    return $this->connection->executeStatement(
      "UPDATE {$this->waits} SET state = ? WHERE id = ? AND state = ?",
      [$to->value, $id, $from->value]
    ) === 1;
  }

  public function delete(string $id): void {
    $this->connection->delete($this->waits, ['id' => $id]); // the routes go with it
  }

  public function forget_finished(int $workflow_id): void {
    $this->connection->executeStatement("DELETE FROM {$this->waits} WHERE workflow_id = ? AND state <> 'open'", [$workflow_id], [ParameterType::INTEGER]);
  }

  /** @param array<string, mixed> $row */
  private static function wait_from_row(array $row): WorkflowWait {
    return new WorkflowWait(
      (string) $row['id'],
      (int) $row['workflow_id'],
      (string) $row['handler'],
      (int) $row['behaviour_idx'],
      (int) $row['phase'],
      WorkflowWait::decode_on((string) $row['awaited']),
      (bool) $row['goes_on'],
      Time::from_db_or_null($row['due_at'] === null ? null : (string) $row['due_at']),
      Time::from_db((string) $row['opened_at']),
      $row['correlation_id'] === null ? null : (string) $row['correlation_id'],
      WaitState::from((string) $row['state']),
      $row['settled_by'] === null ? null : (string) $row['settled_by'],
    );
  }
}
