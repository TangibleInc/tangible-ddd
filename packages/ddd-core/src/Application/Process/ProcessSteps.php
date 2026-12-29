<?php

namespace TangibleDDD\Application\Process;

use stdClass;
use TangibleDDD\Domain\Shared\DirectJsonLifecycleValue;
use TangibleDDD\Domain\Shared\JsonLifecycleValue as JLV;

/**
 * Value Object that captures the execution schema and state of a LongProcess.
 *
 * The `steps` and `compensations` arrays are computed once at process start
 * via reflection, then frozen. This makes processes resilient to code changes:
 * each instance carries its own snapshot of the method structure.
 *
 * If drastic changes are needed (rename methods, restructure flow), create
 * a new process class (e.g., ProcessV2) rather than mutating the existing one.
 */
final class ProcessSteps extends DirectJsonLifecycleValue {

  public function __construct(
    /** @var string[] All step method names in execution order */
    public array $steps = [],

    /** @var array<string, string> step_name => compensation_method_name */
    public array $compensations = [],

    /** @var array<string, array> step_name => serialized checkpoint {_class, _data} */
    public array $checkpoints = [],

    /** Forward execution cursor (index into $steps) */
    public int $step_index = 0,

    /** Compensation cursor (-1 = not compensating, >= 0 = undoing step at this index) */
    public int $undo_index = -1,

    /** Error message when process failed */
    public ?string $failure_msg = null,

    /** @var array<string, int> step_name => retries used (RetryStep, D1; wave 4) */
    public array $attempts = [],

    /** The current await's alarm instant, ISO 8601 UTC, fixed at suspension (D7; wave 4) */
    public ?string $await_due_at = null,

    /**
     * The resumed step's argument source (ResumeSource shape plus
     * 'step_index'), persisted while that step is re-run in a later wake
     * (RetryStep, #[Async]); null otherwise (wave 4 fix round 1)
     */
    public ?array $resume = null,

    /**
     * The fact that resumed the step at 'step_index': ['step_index' => int,
     * 'event_id' => string], persisted with the resuming save, so a re-run
     * of that step reads the same id (D13, AW1; wave 5); null otherwise
     */
    public ?array $resumed_by = null,
  ) {
    parent::__construct();
  }

  /**
   * Create from reflection results (called once at process start).
   *
   * @param \ReflectionMethod[] $step_methods
   * @param array<string, string> $compensation_map step_name => compensation_name
   */
  public static function from_reflection(array $step_methods, array $compensation_map): self {
    return new self(
      steps: array_map(fn($m) => $m->getName(), $step_methods),
      compensations: $compensation_map,
    );
  }

  /**
   * Restore from JSON (implements JsonLifecycleValue contract).
   */
  protected static function from_json_instance(stdClass|array $data, ...$params): static {
    $data = (array) $data;
    return new self(
      steps: (array) ($data['steps'] ?? []),
      compensations: (array) ($data['compensations'] ?? []),
      checkpoints: array_map(self::checkpoint_envelope(...), (array) ($data['checkpoints'] ?? [])),
      step_index: $data['step_index'] ?? 0,
      undo_index: $data['undo_index'] ?? -1,
      failure_msg: $data['failure_msg'] ?? null,
      attempts: array_map('intval', (array) ($data['attempts'] ?? [])),
      await_due_at: isset($data['await_due_at']) ? (string) $data['await_due_at'] : null,
      // Nested objects arrive as stdClass when the row was decoded that way.
      resume: isset($data['resume']) ? json_decode((string) json_encode($data['resume']), true) : null,
      resumed_by: isset($data['resumed_by']) ? (array) json_decode((string) json_encode($data['resumed_by']), true) : null,
    );
  }

  /**
   * A checkpoint's `{_class, _data}` envelope as the array checkpoint_for()
   * reads. A store that decodes the steps column to objects (the WordPress
   * ProcessRepository, a consumer's own repository) hands it over as a
   * stdClass.
   */
  private static function checkpoint_envelope(mixed $checkpoint): mixed {
    return $checkpoint instanceof stdClass
      ? json_decode((string) json_encode($checkpoint), true)
      : $checkpoint;
  }

  /**
   * Override to always serialize current state (not init_state).
   *
   * ProcessSteps is mutable (advance(), record_checkpoint(), etc.),
   * so we must serialize current property values, not the original JSON.
   */
  public function to_json(bool $as_string = true): string|stdClass|array {
    $std = $this->serialize_properties();
    return $as_string ? json_encode($std) : $std;
  }

  // ─────────────────────────────────────────────────────────────────────────
  // Queries
  // ─────────────────────────────────────────────────────────────────────────

  public function is_compensating(): bool {
    return $this->undo_index >= 0;
  }

  public function is_complete(): bool {
    return $this->step_index >= count($this->steps);
  }

  public function current_step(): ?string {
    return $this->steps[$this->step_index] ?? null;
  }

  public function current_undo_step(): ?string {
    if ($this->undo_index < 0) return null;
    return $this->steps[$this->undo_index] ?? null;
  }

  public function compensation_for(string $step): ?string {
    return $this->compensations[$step] ?? null;
  }

  /**
   * Get checkpoint data for a step (deserialized).
   */
  public function checkpoint_for(string $step): ?JLV {
    $data = $this->checkpoints[$step] ?? null;
    if ($data === null) {
      return null;
    }
    return JLV::deserialize_polymorphic($data);
  }

  public function failed_step(): ?string {
    if (!$this->is_compensating()) return null;
    // The step that failed is at step_index (it never completed)
    return $this->steps[$this->step_index] ?? null;
  }

  // ─────────────────────────────────────────────────────────────────────────
  // Mutations (forward execution)
  // ─────────────────────────────────────────────────────────────────────────

  public function advance(): void {
    $this->step_index++;
  }

  /**
   * Record checkpoint (serialized) for a step.
   */
  public function record_checkpoint(string $step, JLV $checkpoint): void {
    $this->checkpoints[$step] = JLV::serialize_polymorphic($checkpoint);
  }

  /**
   * Record the fact that resumed the current step (D13, AW1); null or ''
   * clears it. Written by the ProcessRunner only, through the
   * persistence-only LongProcess::steps(); the aggregate exposes just the
   * reader resumed_by_event_id().
   */
  public function mark_resumed_by(?string $event_id): void {
    $this->resumed_by = $event_id === null || $event_id === ''
      ? null
      : ['step_index' => $this->step_index, 'event_id' => $event_id];
  }

  // ─────────────────────────────────────────────────────────────────────────
  // Mutations (compensation)
  // ─────────────────────────────────────────────────────────────────────────

  public function begin_undo(string $failure_msg): void {
    $this->undo_index = $this->step_index - 1; // Start at last completed step
    $this->failure_msg = $failure_msg;
  }

  public function advance_undo(): void {
    $this->undo_index--;
  }

  public function finish_undo(): void {
    $this->undo_index = -1;
  }
}
