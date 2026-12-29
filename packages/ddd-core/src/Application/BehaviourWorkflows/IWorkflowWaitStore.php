<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

/**
 * Where parked runs keep what they wait for: one row per wait and one route
 * per awaited event class and key.
 *
 * Connection rules: the connection that holds the runs, their work items and
 * the wakeup intents, so a wait and the run it parks commit together.
 *
 * Error behaviour: every write that did not happen throws. Reads that cannot
 * be decoded throw \UnexpectedValueException. A missing row is null or false,
 * never an exception.
 */
interface IWorkflowWaitStore {

  /**
   * Store an open wait with its routes. Called inside a transaction.
   *
   * @throws \RuntimeException when the run already has an open wait
   */
  public function open(WorkflowWait $wait): void;

  public function find(string $id): ?WorkflowWait;

  /** The run's open wait, or null. Finished ones do not count. */
  public function open_wait_of(int $workflow_id): ?WorkflowWait;

  /**
   * Open waits with a route for one of these classes, under this key or under
   * none. Candidates only: the caller still asks accepts(). A wait that cannot
   * be read is logged and left out, or it would keep the event from every
   * other run.
   *
   * @param list<class-string> $event_classes the event's class and its integration-event ancestors
   * @param ?string $await_key the key the event reports; null matches unkeyed routes only
   * @return list<WorkflowWait> oldest first
   */
  public function awaiting(array $event_classes, ?string $await_key): array;

  /**
   * Open to Settled, by this wake. This is the gate: of several callers, true
   * for exactly one. Called inside a transaction.
   */
  public function settle(string $id, string $wake_key): bool;

  /**
   * From one finished state to another, never to or from Open. A gate like
   * settle(): of several callers, true for exactly one.
   */
  public function move(string $id, WaitState $from, WaitState $to): bool;

  /** Remove the wait and its routes, whatever its state. */
  public function delete(string $id): void;

  /** Remove the run's waits that are no longer open. */
  public function forget_finished(int $workflow_id): void;
}
