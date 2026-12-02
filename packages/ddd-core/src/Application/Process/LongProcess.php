<?php

namespace TangibleDDD\Application\Process;

use DateTimeImmutable;
use TangibleDDD\Domain\Shared\Aggregate;
use TangibleDDD\Domain\Shared\JsonLifecycleValue;

/**
 * Base class for long-running business processes.
 *
 * Processes are defined as a series of steps (methods) that execute in declaration order.
 * Each step returns a Result that tells the runner what to do next:
 * - payload: pass data to the next step (must be JsonLifecycleValue)
 * - commands: execute these commands (fire-and-forget side effects)
 * - await: suspend until an integration event fires
 *
 * ## Step Signatures
 *
 * Steps can have different signatures depending on what they need:
 * - `protected function step_name(): Result` - no input needed
 * - `protected function step_name(SomePayload $payload): Result` - receives payload
 * - `protected function step_name(?SomePayload $payload, SomeEvent $event): Result` - post-await step
 *
 * ## When to use a LongProcess
 *
 * A LongProcess is reserved for a flow that:
 * - is a business process you can give a good name;
 * - may span time (it awaits facts, sets alarms, or waits);
 * - makes sense to have all in one place.
 * Anything else is not a LongProcess: a single command, a listener, or a
 * behaviour workflow.
 *
 * ## Why a process, and why its step names matter
 *
 * A LongProcess keeps a multi-step flow in one class, in order. The
 * alternative, a chain of integration events and listeners where each
 * listener works out from state where the flow is, scatters the story so
 * that it exists nowhere in the code. Having the flow in one place pays off
 * even when the step names are technical; naming the steps in the
 * business's words makes it pay off more, because the one place the flow
 * lives then reads as the business story.
 *
 * ## Step names
 *
 * Name steps as verbs in the domain's words, so the method list reads as the
 * process's story, top to bottom:
 *
 * ```php
 * // Bad: engine vocabulary. Nobody can tell what this process does.
 * protected function push_target(...): Result
 * protected function probe_target(...): Result
 * protected function settle_target(...): Result
 *
 * // Good: the same cycle-change story, in the business's words.
 * protected function add_app_to_annual_subscription(...): Result
 * protected function remove_app_from_monthly_subscription(...): Result
 * protected function grant_the_new_entitlement(...): Result
 *
 * #[Compensates('add_app_to_annual_subscription')]
 * protected function take_app_back_off_annual(\Throwable $cause, mixed $checkpoint): Result
 * ```
 *
 * - Prefer one process per business story over one generic process that
 *   covers several kinds of change. A process that handles subscribe,
 *   release and cycle change at once is forced into generic words.
 * - Keep engine concerns out of the step list where the library has a
 *   mechanism for them: timeouts go on the await (`timeout_seconds` and
 *   `on_timeout`; `within()` / `until()` on `AwaitAny`), retries on
 *   `#[RetryStep]`, idempotent external calls on an effect command, undo on
 *   `#[Compensates]`.
 *
 * ## DI Registration
 *
 * Register the consumer's process namespace as private, discovery-only
 * definitions and auto-tag every subclass:
 *
 * ```yaml
 * services:
 *   _instanceof:
 *     TangibleDDD\Application\Process\LongProcess:
 *       tags: ['ddd.long_process']
 *
 *   App\Application\Process\:
 *     resource: '../../ddd-src/Application/Process'
 *     autowire: false
 *     shared: false
 *     public: false
 * ```
 *
 * After loading YAML, call `DDDCompilerPasses::register($container)` before
 * `compile()`. The pass records process class names and legacy tag metadata in
 * `LongProcessCatalog`, so retained and dumped containers expose the same
 * runtime hooks without constructing process objects. Prefer `#[Awaits]` and
 * `#[StartsOn]`; existing `awaits:` tag attributes remain supported.
 *
 * ## Example
 *
 * ```php
 * class OrderFulfillmentProcess extends LongProcess {
 *   public function __construct(
 *     private readonly int $order_id,
 *   ) {
 *     parent::__construct(null);
 *   }
 *
 *   protected function initialize(): Result {
 *     return new Result(payload: new OrderPayload($this->order_id));
 *   }
 *
 *   protected function request_payment(OrderPayload $payload): Result {
 *     // Dispatch payment request...
 *     return new Result(
 *       payload: $payload,
 *       await: new AwaitEvent(PaymentReceived::class, ['order_id' => $this->order_id])
 *     );
 *   }
 *
 *   // Post-await step receives both payload and the event that woke it
 *   protected function process_payment(?OrderPayload $payload, PaymentReceived $event): Result {
 *     // Use $event->amount, $event->transaction_id, etc.
 *     return new Result();
 *   }
 * }
 * ```
 */
abstract class LongProcess extends Aggregate {

  // ─────────────────────────────────────────────────────────────────────────
  // Framework state (persisted to DB columns)
  // ─────────────────────────────────────────────────────────────────────────

  protected string $status = 'pending';
  protected string $correlation_id;

  /**
   * Ignition metadata. ignited_by_event_id = the journey id of the
   * integration event that ignited this process via #[StartsOn] (null for
   * edge starts) — it is both the causation edge on the trajectory row and
   * the replay-dedup key. source = the channel the process was born through
   * ('cli' | 'web' | 'event').
   */
  protected ?string $ignited_by_event_id = null;
  protected ?string $source = null;
  protected ?string $waiting_for = null;
  protected ?array $match_criteria = null;
  protected ?IAwaitMechanism $await_mechanism = null;
  protected ?string $last_error = null;
  protected ?DateTimeImmutable $created_at = null;
  protected ?DateTimeImmutable $updated_at = null;

  /**
   * Typed payload passed between steps.
   * Serialized with class name for reconstruction.
   */
  protected ?JsonLifecycleValue $payload = null;

  /**
   * Step execution schema and state.
   * Computed once at process start, then frozen.
   */
  protected ?ProcessSteps $steps = null;

  // ─────────────────────────────────────────────────────────────────────────
  // Accessors (framework state)
  // ─────────────────────────────────────────────────────────────────────────

  public function status(): string {
    return $this->status;
  }

  public function waiting_for(): ?string {
    return $this->waiting_for;
  }

  public function match_criteria(): ?array {
    return $this->match_criteria;
  }

  public function await_mechanism(): ?IAwaitMechanism {
    return $this->await_mechanism;
  }

  /** Persist accumulated arrivals without advancing (partial fan-in). */
  public function update_await(IAwaitMechanism $mechanism): void {
    $this->await_mechanism = $mechanism;
    $this->updated_at = new DateTimeImmutable();
  }

  /**
   * The index routes of the current await (D3): what a store that indexes
   * awaits per route (sf `process_waits`) writes, one row each, while the
   * process is `suspended`. Empty otherwise, and for a pure alarm.
   *
   * @return list<\TangibleDDD\Runtime\Process\AwaitRoute>
   */
  public function await_routes(): array {
    $mechanism = $this->await_mechanism;
    if ($this->status !== 'suspended' || $mechanism === null) {
      return [];
    }
    if ($mechanism instanceof IRoutedAwait) {
      return $mechanism->routes();
    }
    $class = $mechanism->event_class();
    return $class === '' ? [] : [new \TangibleDDD\Runtime\Process\AwaitRoute($class, '')];
  }

  /**
   * A deterministic ref this process mints in its current step (D3, D13):
   * a job id, a request ref, the key of the await that waits for the answer.
   * uuid5 of (process class, process id, step index, $purpose), so a re-run
   * of the step (crash resume, RetryStep) mints the same ref. Requires a
   * persisted process (the runner persists before any step runs).
   */
  public function step_ref(string $purpose = ''): string {
    if ($this->id === null) {
      throw new \TangibleDDD\IncorrectUsage('step_ref() needs a persisted process (no id yet)');
    }
    $process = \TangibleDDD\Runtime\Ids\NameBasedUuid::v5(
      \TangibleDDD\Runtime\Ids\DeterministicCommandId::PROCESS_NAMESPACE,
      static::class . ':' . $this->id
    );
    return \TangibleDDD\Runtime\Ids\NameBasedUuid::v5($process, 'ref:' . $this->current_step_index() . ':' . $purpose);
  }

  /** Retries used by a step so far (RetryStep, D1). */
  public function step_attempts(string $step_name): int {
    return $this->steps?->attempts[$step_name] ?? 0;
  }

  /** @internal runner machinery: count one retry of $step_name */
  public function record_step_attempt(string $step_name): void {
    if ($this->steps !== null) {
      $this->steps->attempts[$step_name] = ($this->steps->attempts[$step_name] ?? 0) + 1;
    }
  }

  /**
   * @internal runner machinery: the persisted source of the current step's
   * resume argument (ResumeSource), when that step is re-run in a later wake.
   */
  public function resume_source(): ?array {
    $source = $this->steps?->resume;
    if ($source === null || ($source['step_index'] ?? null) !== $this->current_step_index()) {
      return null; // none, or one left behind by an earlier step
    }
    return $source;
  }

  /** @internal runner machinery */
  public function set_resume_source(?array $source): void {
    if ($this->steps !== null) {
      $this->steps->resume = $source === null ? null : ['step_index' => $this->current_step_index()] + $source;
    }
  }

  /**
   * The event id of the fact that resumed the current step (D13, TXP demand
   * AW1; wave 5): the cause a post-await step derives deterministic ids
   * from, as a listener reads Correlation::current_fact() and an ignited
   * process ignited_by_event_id(). Persisted with the resuming save, so a
   * #[RetryStep] re-run, an #[Async] continuation and a parked resume (AW2)
   * read the same id. Null in a step no fact resumed (the first step, an
   * alarm, a precheck, an id-less fact). For an AwaitAll it is the fact that
   * completed the gather.
   */
  public function resumed_by_event_id(): ?string {
    $by = $this->steps?->resumed_by;
    if ($by === null || ($by['step_index'] ?? null) !== $this->current_step_index()) {
      return null; // none, or one left behind by an earlier step
    }
    $id = $by['event_id'] ?? null;
    return is_string($id) && $id !== '' ? $id : null;
  }

  /** The current await's alarm instant (UTC), fixed when the step suspended (D7). */
  public function await_deadline(): ?DateTimeImmutable {
    $at = $this->steps?->await_due_at;
    return $at === null ? null : new DateTimeImmutable($at, new \DateTimeZone('UTC'));
  }

  /** @internal runner machinery */
  public function set_await_deadline(?DateTimeImmutable $deadline): void {
    if ($this->steps !== null) {
      $this->steps->await_due_at = $deadline?->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
    }
  }

  public function payload(): ?JsonLifecycleValue {
    return $this->payload;
  }

  public function correlation_id(): string {
    return $this->correlation_id;
  }

  public function last_error(): ?string {
    return $this->last_error;
  }

  public function created_at(): ?DateTimeImmutable {
    return $this->created_at;
  }

  public function updated_at(): ?DateTimeImmutable {
    return $this->updated_at;
  }

  // ─────────────────────────────────────────────────────────────────────────
  // Step state accessors (delegates to ProcessSteps, hides internal structure)
  // ─────────────────────────────────────────────────────────────────────────

  /**
   * Get the raw ProcessSteps VO (for persistence only).
   * @internal
   */
  public function steps(): ?ProcessSteps {
    return $this->steps;
  }

  /**
   * Current step index (for persistence/debugging).
   */
  public function current_step_index(): int {
    return $this->steps?->step_index ?? 0;
  }

  /**
   * Current step method name.
   */
  public function current_step_name(): ?string {
    return $this->steps?->current_step();
  }

  /**
   * Check if all forward steps are complete.
   */
  public function is_steps_complete(): bool {
    return $this->steps?->is_complete() ?? true;
  }

  /**
   * Check if process is in compensation mode.
   */
  public function is_compensating(): bool {
    return $this->steps?->is_compensating() ?? false;
  }

  /**
   * Current compensation step method name.
   */
  public function current_undo_step(): ?string {
    return $this->steps?->current_undo_step();
  }

  /**
   * Get compensation method name for a forward step.
   */
  public function compensation_for(string $step_name): ?string {
    return $this->steps?->compensation_for($step_name);
  }

  /**
   * Get checkpoint data for a step (for compensation).
   */
  public function checkpoint_for(string $step_name): ?JsonLifecycleValue {
    return $this->steps?->checkpoint_for($step_name);
  }

  /**
   * Get the step name that failed (triggered compensation).
   */
  public function failed_step(): ?string {
    return $this->steps?->failed_step();
  }

  /**
   * Get the failure message.
   */
  public function failure_message(): ?string {
    return $this->steps?->failure_msg;
  }

  /**
   * Check if compensation is complete (undo_index < 0).
   */
  public function is_compensation_complete(): bool {
    if ($this->steps === null) return true;
    return $this->steps->undo_index < 0;
  }

  /**
   * Find step index by method name.
   */
  public function find_step_index(string $method_name): int {
    if ($this->steps === null) return 0;
    foreach ($this->steps->steps as $index => $name) {
      if ($name === $method_name) {
        return $index;
      }
    }
    return 0;
  }

  // ─────────────────────────────────────────────────────────────────────────
  // Lifecycle
  // ─────────────────────────────────────────────────────────────────────────

  /**
   * Initialize a new process with correlation ID and step schema.
   * Called by ProcessRunner at start — @internal runner machinery, not the
   * public ignition door (that is ProcessRunner::start).
   */
  public function initialize_lifecycle(string $correlation_id, ProcessSteps $steps): void {
    $this->correlation_id = $correlation_id;
    $this->steps = $steps;
    $this->status = 'running';
    $this->created_at = new DateTimeImmutable();
    $this->updated_at = $this->created_at;
  }

  /**
   * Update process state.
   */
  public function advance(
    string $status,
    ?JsonLifecycleValue $payload = null,
    ?string $waiting_for = null,
    ?array $match_criteria = null,
    ?IAwaitMechanism $await_mechanism = null,
    ?string $ignited_by_event_id = null,
    ?string $source = null,
  ): void {
    $this->status = $status;
    $this->payload = $payload;
    $this->waiting_for = $waiting_for;
    $this->match_criteria = $match_criteria;
    $this->await_mechanism = $await_mechanism;
    if ($await_mechanism === null && $this->steps !== null) {
      $this->steps->await_due_at = null; // the await (and its alarm) is over
    }
    $this->updated_at = new DateTimeImmutable();
  }

  /**
   * Move step cursor forward.
   */
  public function advance_step(): void {
    $this->steps?->advance();
  }

  /**
   * Advance step cursor to a specific index.
   */
  public function advance_step_to(int $index): void {
    if ($this->steps === null) return;
    while ($this->steps->step_index < $index) {
      $this->steps->advance();
    }
  }

  /**
   * Record checkpoint for current step (for compensation).
   */
  public function record_checkpoint(?JsonLifecycleValue $checkpoint): void {
    $step_name = $this->steps?->current_step();
    if ($step_name !== null && $checkpoint !== null) {
      $this->steps->record_checkpoint($step_name, $checkpoint);
    }
  }

  /**
   * Enter compensation mode after a failure.
   */
  public function begin_compensation(string $error_message): void {
    $this->steps?->begin_undo($error_message);
  }

  /**
   * Move to next compensation step.
   */
  public function advance_compensation(): void {
    $this->steps?->advance_undo();
  }

  /**
   * Finish compensation and mark process as failed.
   */
  public function finish_compensation(): void {
    $this->steps?->finish_undo();
    $this->fail($this->steps?->failure_msg ?? 'Process failed');
  }

  /**
   * Mark as failed.
   */
  public function fail(string $error): void {
    $this->status = 'failed';
    $this->last_error = $error;
    $this->updated_at = new DateTimeImmutable();
  }

  /**
   * Mark as completed.
   */
  public function complete(): void {
    $this->status = 'completed';
    $this->updated_at = new DateTimeImmutable();
  }

  // ─────────────────────────────────────────────────────────────────────────
  // Hydration (from persistence)
  // ─────────────────────────────────────────────────────────────────────────

  /**
   * Hydrate all framework state from persistence.
   *
   * Called by repository after creating instance via reflection.
   */
  public function hydrate(
    int $id,
    string $status,
    string $correlation_id,
    ?ProcessSteps $steps = null,
    ?JsonLifecycleValue $payload = null,
    ?string $waiting_for = null,
    ?array $match_criteria = null,
    ?string $last_error = null,
    ?DateTimeImmutable $created_at = null,
    ?DateTimeImmutable $updated_at = null,
    ?IAwaitMechanism $await_mechanism = null,
    ?string $ignited_by_event_id = null,
    ?string $source = null,
  ): void {
    $this->id = $id;
    $this->status = $status;
    $this->correlation_id = $correlation_id;
    $this->steps = $steps;
    $this->payload = $payload;
    $this->waiting_for = $waiting_for;
    $this->match_criteria = $match_criteria;
    $this->last_error = $last_error;
    $this->created_at = $created_at;
    $this->updated_at = $updated_at;
    $this->await_mechanism = $await_mechanism;
    $this->ignited_by_event_id = $ignited_by_event_id;
    $this->source = $source;
  }

  public function mark_ignited_by(string $event_id): void {
    $this->ignited_by_event_id = $event_id;
  }

  public function ignited_by_event_id(): ?string {
    return $this->ignited_by_event_id;
  }

  public function mark_source(string $source): void {
    $this->source = $source;
  }

  public function source(): ?string {
    return $this->source;
  }
}
