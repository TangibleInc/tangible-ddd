<?php

declare(strict_types=1);

namespace TangibleDDD\Testing;

use TangibleDDD\Application\BehaviourWorkflows\IWorkflowWaitStore;
use TangibleDDD\Application\BehaviourWorkflows\WaitState;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowWait;

/**
 * In-memory IWorkflowWaitStore. Enlist it in the InMemoryTransactionBoundary
 * that the runs and the wakeups use. The awaited events are kept as text, so a
 * wait comes back the way a database would return it.
 */
final class InMemoryWorkflowWaitStore implements IWorkflowWaitStore, InMemoryTransactional {

  /** @var array<string, array{WorkflowWait, string}> wait id => the wait, its encoded events */
  private array $rows = [];

  public function open(WorkflowWait $wait): void {
    if ($this->open_wait_of($wait->workflow_id) !== null) {
      throw new \RuntimeException("Workflow #{$wait->workflow_id} already has an open wait");
    }
    $this->rows[$wait->id] = [$wait, $wait->encode_on()];
  }

  public function find(string $id): ?WorkflowWait {
    return isset($this->rows[$id]) ? self::read($this->rows[$id]) : null;
  }

  public function open_wait_of(int $workflow_id): ?WorkflowWait {
    foreach ($this->rows as $row) {
      if ($row[0]->workflow_id === $workflow_id && $row[0]->state === WaitState::Open) {
        return self::read($row);
      }
    }
    return null;
  }

  public function awaiting(array $event_classes, ?string $await_key): array {
    $found = [];
    foreach ($this->rows as $row) {
      foreach ($row[0]->state === WaitState::Open ? $row[0]->routes() : [] as $route) {
        if (in_array($route->event_class, $event_classes, true) && in_array($route->await_key, ['', $await_key], true)) {
          $found[] = self::read($row);
          break;
        }
      }
    }
    return $found;
  }

  public function settle(string $id, string $wake_key): bool {
    if (($this->rows[$id][0]->state ?? null) !== WaitState::Open) {
      return false;
    }
    $this->rows[$id][0] = $this->rows[$id][0]->in_state(WaitState::Settled, $wake_key);
    return true;
  }

  public function move(string $id, WaitState $from, WaitState $to): bool {
    if (($this->rows[$id][0]->state ?? null) !== $from) {
      return false;
    }
    $this->rows[$id][0] = $this->rows[$id][0]->in_state($to);
    return true;
  }

  public function delete(string $id): void {
    unset($this->rows[$id]);
  }

  public function forget_finished(int $workflow_id): void {
    $this->rows = array_filter(
      $this->rows,
      static fn (array $row) => $row[0]->workflow_id !== $workflow_id || $row[0]->state === WaitState::Open
    );
  }

  /** @return list<WorkflowWait> */
  public function all(): array {
    return array_map(self::read(...), array_values($this->rows));
  }

  public function snapshot(): mixed {
    return $this->rows;
  }

  public function restore(mixed $state): void {
    $this->rows = $state;
  }

  /** @param array{WorkflowWait, string} $row */
  private static function read(array $row): WorkflowWait {
    [$w, $on] = $row;
    return new WorkflowWait(
      $w->id, $w->workflow_id, $w->handler, $w->behaviour_idx, $w->phase, WorkflowWait::decode_on($on), $w->goes_on,
      $w->due_at, $w->opened_at, $w->correlation_id, $w->state, $w->settled_by,
    );
  }
}
