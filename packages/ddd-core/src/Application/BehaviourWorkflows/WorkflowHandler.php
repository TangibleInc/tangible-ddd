<?php

namespace TangibleDDD\Application\BehaviourWorkflows;

use TangibleDDD\Application\CommandHandlers\IReturningCommandHandler;
use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Application\Correlation\Correlation;
use TangibleDDD\Application\Infrastructure\WorkflowFailed;
use TangibleDDD\Application\Process\RescheduleAware;
use TangibleDDD\Domain\Exceptions\InvariantException;
use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\Repositories\IBehaviourWorkflowRepository;
use TangibleDDD\Domain\Repositories\IWorkItemRepository;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BatchableBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionStatus;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItem;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemList;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemStatus;
use TangibleDDD\Runtime\Ids\DeterministicCommandId;

/**
 * Base behaviour workflow runner.
 *
 * - Abstract: apps implement scheduling + execute_one() behaviour logic.
 * - Uses work item ledger (behaviour_workflow_items) for per-item progress tracking.
 * - Supports forking: failed items can be spun off into a child workflow.
 * - Parks a run whose saga phase waits, and wakes it (ParksRuns, WorkflowWaits).
 * - Returns a receipt: handle() returns whatever the subclass passed to
 *   set_result() during the dispatch (IReturningCommandHandler, D11).
 *
 * Core form (register 1.4): no host call. Work items are not blog-stamped
 * here (repositories stamp `blog_id`); an InvariantException is logged
 * through PSR-3 (the host logger, else error_log).
 */
abstract class WorkflowHandler implements IReturningCommandHandler {
  use ParksRuns;
  use RescheduleAware;
  use \TangibleDDD\Application\Events\RaisesEvents;

  /**
   * How often an item may run in one phase before its failure is final; the
   * first run counts. 0 or 1: a failed item is never run again. An item
   * forked into a child run starts over there, once.
   *
   * A retry repeats the whole of execute_one() for that item, and its first
   * command keeps its id (item_command_id()). A handler that cannot repeat an
   * item safely redeclares this as 0, or returns `skipped` for that failure.
   */
  public static int $max_retries = 3;
  public static int $reschedule_interval = 5;
  public static int $fork_delay_seconds = 30;

  protected BehaviourWorkflow $current_workflow;

  public function __construct(
    protected readonly IBehaviourWorkflowRepository $workflow_repo,
    protected readonly IWorkItemRepository $item_repo,
    // Optional + distinctly named so it can't collide with a subclass's own
    // $config property. Existing subclasses (parent::__construct(repo, item_repo))
    // are unaffected; pass it to enable WorkflowFailed infrastructure events.
    protected readonly ?IDDDConfig $infra_config = null,
    // Optional + distinctly named ($events would collide with subclasses
    // promoting their own — e.g. mega-trace's IssuanceRoutine holds its bus
    // as $events). Pass the consumer's live EventsUnitOfWork to enable the
    // act-level $this->event() lane (RaisesEvents); without it event()
    // throws rather than silently dropping moments.
    protected readonly ?\TangibleDDD\Application\Events\EventsUnitOfWork $events_uow = null,
  ) {}

  protected function events_uow(): ?\TangibleDDD\Application\Events\EventsUnitOfWork {
    return $this->events_uow;
  }

  /**
   * What handle() returns to the sender, set by the subclass during this
   * dispatch. Reset at the start of every handle(), so a shared handler never
   * returns a previous dispatch's value.
   */
  private mixed $result = null;

  /**
   * Returns whatever the subclass passed to set_result() during this dispatch,
   * or null. The value reaches the caller unchanged through send().
   */
  public function handle(ICommand $command): mixed {
    $this->started_at = time();
    $this->result = null;

    $workflows = $this->get_workflows($command);
    $wake = $command instanceof ICarriesWorkflowWake ? $command->workflow_wake() : null;
    if( $wake !== null ) {
      // One run is woken, and only that one. When it is not among them the
      // wake stays unanswered, and WorkflowWaits tries it again.
      foreach( $workflows as $wf ) {
        if( $wf->get_id() === $wake->workflow_id ) {
          $this->answer_wake($wf, $wake);
          break;
        }
      }
      return $this->result;
    }
    if (empty($workflows)) {
      $this->no_workflows();
      return $this->result;
    }

    foreach( $workflows as $wf ) {
      $this->validate_workflow($wf);
    }

    $first = array_shift($workflows);
    $this->handle_workflow($first);

    foreach ($workflows as $wf) {
      $this->reschedule($wf, 0);
    }

    return $this->result;
  }

  /**
   * Hand the sender a value: typically the id of something this dispatch
   * created, so the adapter that sent the command can redirect to it. A
   * scalar or a DTO; never a domain object, and never something later domain
   * behaviour depends on (consumer-design-interview: return values steer
   * adapters only).
   */
  protected function set_result(mixed $value): void {
    $this->result = $value;
  }

  /**
   * @return BehaviourWorkflow[]
   */
  abstract protected function get_workflows(ICommand $command): array;

  /**
   * Execute the behaviour for a single work item.
   *
   * $previous is the behaviour's latest result, if it has one: that of the
   * phase before, or of an earlier try at this one.
   */
  abstract protected function execute_one(
    BaseBehaviourConfig $config,
    WorkItem $item,
    ?BehaviourExecutionResult $previous
  ): BehaviourExecutionResult;

  /**
   * Generate the work items for a workflow step.
   *
   * Implementations can:
   * - compute from workflow ref/meta (recommended)
   * - optionally include a payload for the ledger
   *
   * This must be deterministic for idempotency.
   */
  abstract protected function generate_work_items(BehaviourWorkflow $workflow, BaseBehaviourConfig $config): WorkItemList;

  /**
   * Schedule (or immediately run) the workflow to continue later.
   * Consumers decide the mechanism (a job queue, outbox, cron, etc).
   */
  abstract protected function reschedule(BehaviourWorkflow $workflow, int $delay_seconds): void;

  protected function no_workflows(): void {}

  /**
   * Refuse a run this handler cannot execute, by throwing. Nothing by default.
   *
   * Called for every run get_workflows() returned before any of them starts,
   * at the start of handle_workflow(), and before a fact-started run is
   * saved. An exception here reaches the caller and leaves the run as it was
   * stored; it does not mark it failed. A consumer that saves a run or
   * releases its waiting items itself calls this first.
   */
  protected function validate_workflow(BehaviourWorkflow $workflow): void {}

  /** Run on from where the run stands. A run that is waiting is left alone. */
  protected function handle_workflow(BehaviourWorkflow $workflow): void {
    $this->validate_workflow($workflow);
    if( !$this->is_parked($workflow) ) {
      $this->run_from_where_it_stands($workflow);
    }
  }

  private function run_from_where_it_stands(BehaviourWorkflow $workflow): void {
    $this->current_workflow = $workflow;
    $this->parking = null;
    $reschedule = false;

    // We never execute workflows without an ID: persist early so ledger items can attach to workflow_id.
    if ($workflow->get_id() === null) {
      $this->workflow_repo->save($workflow);
    }

    while (!$workflow->is_complete()) {
      $config = $workflow->get_current();
      $previous = $workflow->get_current_result();
      $step = [(int) $workflow->get_id(), $workflow->get_current_idx(), $workflow->get_current_phase()];
      $this->ran = [];

      try {
        $result = $this->execute_step($workflow, $config, $previous);
      } catch (\Throwable $e) {
        WorkflowPasses::add(...$step, status: BehaviourExecutionStatus::failed, items: $this->ran);
        if( !$e instanceof InvariantException ) {
          throw $e;
        }
        \TangibleDDD\Runtime\Support\Log::write(null, sprintf(
          '[ddd-workflow] InvariantException in execute_one for workflow %d: %s',
          $workflow->get_id(),
          $e->getMessage()
        ), 'error');
        $workflow->fail();
        $this->workflow_repo->save($workflow);
        return;
      }

      WorkflowPasses::add(...$step, status: $result->status, items: $this->ran);
      $complete = $workflow->advance($result);

      if ($result->status === BehaviourExecutionStatus::waiting) {
        break;
      }

      // A failed step is scheduled only with something to run, whatever a
      // subclass answers: otherwise it would fail the same way for ever.
      if( !$complete && $this->needs_rescheduling($result)
        && ($result->status !== BehaviourExecutionStatus::failed || $this->return_failed_items_to_pending()) ) {
        $reschedule = true;
        break;
      }

      if ($result->status === BehaviourExecutionStatus::failed) {
        $workflow->fail();
        // Infrastructure event — observability signal. Correlation comes from
        // the active context (the workflow runs inside its driving command); no
        // causation (a workflow is a coordinator, not a causer). Opt-in: only
        // when the consumer wired IDDDConfig into the handler.
        if ($this->infra_config !== null) {
          (new WorkflowFailed($workflow, Correlation::peek()?->correlation_id))->dispatch($this->infra_config);
        }
        break;
      }
    }

    if( $this->parking !== null ) {
      $this->park($workflow); // saves the run, its item and the wait together
      return;
    }
    $this->workflow_repo->save($workflow);

    if ($reschedule) {
      $this->reschedule($workflow, static::$reschedule_interval);
    }
  }

  /**
   * Whether the run goes on in a later dispatch. True for a failed step means
   * its failed items run again, so running out of time must not grant that.
   */
  protected function needs_rescheduling(BehaviourExecutionResult $result): bool {
    return $result->status === BehaviourExecutionStatus::failed
      ? !$this->items_with_tries_left()->empty()
      : $this->resources_exceeded();
  }

  /** The failed items of the step the run stands at that may run again. None once the run was given up. */
  private function items_with_tries_left(): WorkItemList {
    $run = $this->current_workflow;
    if( $run->is_failed() ) {
      return new WorkItemList([]);
    }
    return $this->item_repo->get_for_step((int) $run->get_id(), $run->get_current_idx(), $run->get_current_phase())
      ->failed()
      ->filter(static fn(WorkItem $item) => $item->attempts < static::$max_retries, clone: true);
  }

  /**
   * Only pending items run, so a failed step is retried by making its failed
   * items pending again. They keep their attempts and last_error; the items
   * that did not fail, or are out of tries, stay as they are.
   *
   * @return bool whether there was any
   */
  private function return_failed_items_to_pending(): bool {
    $items = $this->items_with_tries_left();
    foreach( $items as $item ) {
      $item->status = WorkItemStatus::pending;
      $item->updated_at = null;
      $this->item_repo->save($item);
    }
    return !$items->empty();
  }

  protected function execute_step(
    BehaviourWorkflow $workflow,
    BaseBehaviourConfig $config,
    ?BehaviourExecutionResult $previous
  ): BehaviourExecutionResult {
    $items = $this->ensure_work_items($workflow, $config);
    return $this->execute_with_ledger($workflow, $config, $previous, $items);
  }

  /**
   * Ensure ledger work items exist for this workflow step.
   */
  protected function ensure_work_items(BehaviourWorkflow $workflow, BaseBehaviourConfig $config): WorkItemList {
    $idx = $workflow->get_current_idx();
    $phase = $workflow->get_current_phase();
    $workflow_id = $workflow->get_id();

    $existing = $this->item_repo->get_for_step($workflow_id, $idx, $phase);
    if (!$existing->empty()) {
      return $existing;
    }

    $generated = $this->generate_work_items($workflow, $config);

    foreach ($generated as $item) {
      $item->workflow_id = $workflow_id;
      $item->behaviour_idx = $idx;
      $item->phase = $phase;
      // The blog stamp is storage's job (register 1.4): the wp
      // WorkItemRepository writes the current blog id on save.
      $this->item_repo->save($item);
    }

    return $this->item_repo->get_for_step($workflow_id, $idx, $phase);
  }

  // ─────────────────────────────────────────────────────────────────────────────
  // Core execution with ledger
  // ─────────────────────────────────────────────────────────────────────────────
  /** @var array<array-key, string> the items this step ran, by key, and how each came out; for the audit only (WorkflowPasses) */
  private array $ran = [];

  protected function execute_with_ledger(
    BehaviourWorkflow $workflow,
    BaseBehaviourConfig $config,
    ?BehaviourExecutionResult $previous,
    WorkItemList $items
  ): BehaviourExecutionResult {
    $phase = $workflow->get_current_phase();
    $batch_size = $this->get_batch_size($config);

    // No pending work - skip to resolution
    if (!$items->has_pending()) {
      goto resolve;
    }

    // Process a chunk of pending items
    $stop_reason = $this->process_chunk(
      $items->pending()->take($batch_size),
      $config,
      $previous
    );

    // If processing was interrupted, return appropriate result
    if ($stop_reason !== null) {
      // Currently the only supported stop reason is resource exhaustion.
      return $this->build_result($config, $phase, true, 'Resource limits reached', BehaviourExecutionStatus::batched);
    }

    resolve:
      return $this->resolve_step_state($workflow, $config, $items, $phase);
  }

  /**
   * Process a chunk of work items.
   *
   * We intentionally do NOT stop on per-item `waiting`/`failed`:
   * - waiting/failed are per-item states; other items may still be processable in this run.
   * - the final step status is resolved from the aggregate item set in `resolve_step_state()`.
   *
   * @return string|null Stop reason ('resources') or null if chunk completed
   */
  protected function process_chunk(
    WorkItemList $chunk,
    BaseBehaviourConfig $config,
    ?BehaviourExecutionResult $previous
  ): ?string {
    foreach ($chunk as $work_item) {
      // W4: the item's first command gets for_item() as its id, so a re-run
      // of the item (crash between its command's commit and the ledger save)
      // dispatches the same id and the handler or the D1 journal absorbs it.
      $result = DeterministicCommandId::within(
        $this->item_command_id($work_item),
        fn () => $this->execute_one($config, $work_item, $previous),
      );
      $tries = $work_item->attempts;
      $this->apply_result_to_item($work_item, $result);
      if( $work_item->status === WorkItemStatus::failed ) {
        // A subclass may override the call above and count nothing.
        $work_item->attempts = max($work_item->attempts, $tries + 1);
      }
      $this->ran[$work_item->item_key] = $work_item->status->value;
      if( $this->parking !== null ) {
        return null; // the only item of its step; it is saved with its wait
      }
      $this->item_repo->save($work_item);

      if ($this->resources_exceeded()) return 'resources';
    }

    return null;
  }

  /**
   * The deterministic id of the $ordinal-th command $item dispatches
   * (DeterministicCommandId::for_item; consumer = the IDDDConfig prefix, ''
   * without one). The handler hints ordinal 0 around execute_one(); an item
   * that dispatches more commands sends the others inside
   * DeterministicCommandId::within($this->item_command_id($item, $n), ...).
   */
  protected function item_command_id(WorkItem $item, int $ordinal = 0): string {
    return DeterministicCommandId::for_item(
      $this->infra_config?->prefix() ?? '', $item->workflow_id, $item->behaviour_idx, $item->phase, $item->item_key, $ordinal,
    );
  }

  /**
   * Apply execution result to work item. Its attempts are the tries
   * $max_retries limits; an item that only found it has to wait used none.
   */
  protected function apply_result_to_item(WorkItem $item, BehaviourExecutionResult $result): void {
    $item->updated_at = null;
    $item->status = $this->status_from_result($result);
    if( $item->status !== WorkItemStatus::waiting ) {
      $item->attempts++;
    }
    $item->last_error = $item->status === WorkItemStatus::failed
      ? (string) ($result->context['message'] ?? 'failed')
      : null;
  }

  // ─────────────────────────────────────────────────────────────────────────────
  // State resolution
  // ─────────────────────────────────────────────────────────────────────────────

  /**
   * Resolve final state based on work item statuses.
   *
   * Handles: pending (more work), waiting, failed (maybe fork), done/skipped (complete).
   */
  protected function resolve_step_state(
    BehaviourWorkflow $workflow,
    BaseBehaviourConfig $config,
    WorkItemList $items,
    int $phase
  ): BehaviourExecutionResult {
    $status = $items->aggregate_status();

    // Forking opportunity on failure (before delegating to generic handler)
    if ($status === WorkItemStatus::failed) {
      return $this->maybe_fork_or_fail($workflow, $config, $items, $phase);
    }

    return $this->result_from_item_status($status, $config, $phase);
  }

  /**
   * Either fork failed items into a child workflow, or fail the step.
   */
  protected function maybe_fork_or_fail(
    BehaviourWorkflow $workflow,
    BaseBehaviourConfig $config,
    WorkItemList $items,
    int $phase
  ): BehaviourExecutionResult {
    $failed_items = $items->failed();

    // Fork only on PARTIAL failure: some items succeeded while others failed.
    // When ALL items fail there is nothing gained by forking — fall through to
    // the normal failed/reschedule path so the whole workflow retries together.
    $has_non_failed = count($items) > count($failed_items);

    if (
      $config instanceof BatchableBehaviourConfig
      && !$workflow->is_forked()
      && !$failed_items->empty()
      && $has_non_failed
    ) {
      $this->fork_workflow($workflow, $config, $failed_items);
      return $this->build_result($config, $phase, true, 'Forked failed items to child workflow', BehaviourExecutionStatus::forked);
    }

    // Already forked or can't fork - fail
    $message = $workflow->is_forked()
      ? 'Forked workflow failed, will rely on retry system'
      : 'Work items failed';

    return $this->build_result($config, $phase, false, $message, BehaviourExecutionStatus::failed);
  }

  // ─────────────────────────────────────────────────────────────────────────────
  // Forking
  // ─────────────────────────────────────────────────────────────────────────────

  /**
   * Fork failed items into a new child workflow.
   *
   * The child workflow:
   * - Has root_workflow_id pointing to parent (lineage tracking)
   * - Gets its own retry budget
   *
   * Work items are TRANSFERRED (not duplicated):
   * - Same item IDs, re-parented to child workflow
   * - Reset to pending with fresh attempt counter
   * - Preserves item history/identity
   */
  protected function fork_workflow(
    BehaviourWorkflow $parent,
    BaseBehaviourConfig $config,
    WorkItemList $failed_items
  ): void {
    $forked = new BehaviourWorkflow(
      id: null,
      ref_id: $parent->get_ref_id(),
      ref_type: $parent->get_ref_type(),
      behaviour_configs: [$config],
      behaviour_results: [],
      meta: $parent->get_all_meta(),
      root_workflow_id: $parent->get_id()
    );

    $this->workflow_repo->save($forked);

    // Transfer failed items to child workflow
    $this->transfer_items_to_workflow($failed_items, $forked);

    $this->reschedule($forked, static::$fork_delay_seconds);
  }

  /**
   * Transfer work items to a new workflow.
   *
   * Resets items to a fresh state (pending, 0 attempts) while preserving identity.
   */
  protected function transfer_items_to_workflow(WorkItemList $items, BehaviourWorkflow $target): void {
    foreach ($items as $item) {
      $item->workflow_id = $target->get_id();
      $item->behaviour_idx = 0;
      $item->phase = 1;
      $item->status = WorkItemStatus::pending;
      $item->attempts = 0;
      $item->last_error = null;
      $item->updated_at = null;

      $this->item_repo->save($item);
    }
  }

  // ─────────────────────────────────────────────────────────────────────────────
  // Result building
  // ─────────────────────────────────────────────────────────────────────────────

  protected function build_result(
    BaseBehaviourConfig $config,
    int $phase,
    bool $success,
    string $message,
    BehaviourExecutionStatus $status
  ): BehaviourExecutionResult {
    return BehaviourExecutionResult::builder($config, $phase)($success, $message, $status);
  }

  protected function get_batch_size(BaseBehaviourConfig $config): int {
    return $config instanceof BatchableBehaviourConfig
      ? $config->get_default_batch_size()
      : 1;
  }

  protected function result_from_item_status(
    WorkItemStatus $status,
    BaseBehaviourConfig $config,
    int $phase
  ): BehaviourExecutionResult {
    return match ($status) {
      WorkItemStatus::pending => $this->build_result($config, $phase, true, 'Work items remaining', BehaviourExecutionStatus::batched),
      WorkItemStatus::waiting => $this->build_result($config, $phase, true, 'Waiting on work items', BehaviourExecutionStatus::waiting),
      WorkItemStatus::failed  => $this->build_result($config, $phase, false, 'Work items failed', BehaviourExecutionStatus::failed),
      WorkItemStatus::done,
      WorkItemStatus::skipped => $this->build_result($config, $phase, true, 'Work items done', BehaviourExecutionStatus::completed),
      WorkItemStatus::cancelled => $this->build_result($config, $phase, true, 'Work items cancelled', BehaviourExecutionStatus::cancelled),
    };
  }

  protected function status_from_result(BehaviourExecutionResult $result): WorkItemStatus {
    return match ($result->status) {
      BehaviourExecutionStatus::completed => WorkItemStatus::done,
      BehaviourExecutionStatus::waiting   => WorkItemStatus::waiting,
      BehaviourExecutionStatus::skipped,
      BehaviourExecutionStatus::preempted => WorkItemStatus::skipped,
      BehaviourExecutionStatus::cancelled => WorkItemStatus::cancelled,
      BehaviourExecutionStatus::failed    => WorkItemStatus::failed,
      default => $result->success ? WorkItemStatus::done : WorkItemStatus::failed,
    };
  }
}


