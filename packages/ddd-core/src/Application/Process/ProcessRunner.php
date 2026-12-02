<?php

namespace TangibleDDD\Application\Process;

use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;
use TangibleDDD\Application\Correlation\Correlation;
use TangibleDDD\Application\Correlation\Kind;
use TangibleDDD\Application\Correlation\TraceContext;
use TangibleDDD\Application\Infrastructure\ProcessFailed;
use TangibleDDD\Domain\Events\IIntegrationEvent;
use TangibleDDD\Infra\Consumers\IntegrationHookName;
use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\Infra\IProcessRepository;
use TangibleDDD\Runtime\Delivery\ISubscriptionRegistry;
use TangibleDDD\Runtime\Delivery\Subscriber;
use TangibleDDD\Runtime\HostDefaults;
use TangibleDDD\Runtime\IClock;
use TangibleDDD\Runtime\Ids\DeterministicCommandId;
use TangibleDDD\Runtime\ITransactionBoundary;
use TangibleDDD\Runtime\Lock\IProcessLock;
use TangibleDDD\Runtime\Lock\LockKey;
use TangibleDDD\Runtime\Lock\LockNotAcquired;
use TangibleDDD\Runtime\Lock\ReentrantProcessLock;
use TangibleDDD\Runtime\Process\AwaitRoute;
use TangibleDDD\Runtime\Process\ConcurrentProcessModification;
use TangibleDDD\Runtime\Process\IgnitionResult;
use TangibleDDD\Runtime\Process\IMatchesFactAncestry;
use TangibleDDD\Runtime\Process\IProcessEntry;
use TangibleDDD\Runtime\Process\IProcessStore;
use TangibleDDD\Runtime\Process\IStrandedScanner;
use TangibleDDD\Runtime\Process\QuarantinedProcess;
use TangibleDDD\Runtime\Process\StrandedScanReport;
use TangibleDDD\Runtime\Scheduling\ICarriesFacts;
use TangibleDDD\Runtime\Scheduling\IWakeHandler;
use TangibleDDD\Runtime\Scheduling\IWakeupScheduler;
use TangibleDDD\Runtime\Scheduling\WakeKind;
use TangibleDDD\Runtime\Scheduling\WakeRetryPolicy;
use TangibleDDD\Runtime\Scheduling\WakeupIntent;
use TangibleDDD\Runtime\Support\Log;
use TangibleDDD\Runtime\SystemClock;
use Throwable;

/**
 * Executes long-running processes step by step.
 *
 * Responsibilities:
 * - Register event types for process resume, and #[StartsOn] ignitions
 * - Discover steps via reflection (methods in declaration order)
 * - Execute steps and dispatch returned commands
 * - Suspend on an await mechanism and persist state
 * - Resume when a matching integration event is delivered
 * - Reschedule (a durable Continue intent) when resources are exhausted or
 *   on an #[Async] step
 * - Run compensations in reverse on failure
 *
 * Every host interaction goes through a port (register 1.4, 3.6-3.8, 5.3):
 *
 *   IProcessStore          persistence, ignition dedup, version fence
 *   IProcessLock           the per-wake lock (wrapped in ReentrantProcessLock)
 *   IWakeupScheduler       durable timeouts, continuations and retries
 *   ISubscriptionRegistry  where register_event()/register_start() subscribe
 *   ITransactionBoundary   "save + intents" as one state change
 *   IClock                 absolute UTC due times
 *
 * Wave 3 contract (register section 8, 3.7, 3.8, 5.3; section 6 extraction
 * variants):
 *
 * - Re-read under the lock (C6, C7, E F1). Every wake (resume, timeout,
 *   continuation, retry) acquires the process lock, then re-reads the row
 *   and checks it is still in the state the wake expects (stale-safe:
 *   `suspended` + accepts the fact; `suspended` at the step index for a
 *   timeout; `scheduled` (+ step index) for a continuation). A stale wake is
 *   a quiet no-op.
 * - Await before dispatch (D3, C10, E F2). A suspending step's await, its
 *   timeout intent and the checkpoint commit in ONE transaction before the
 *   step's commands dispatch, so a fact those commands cause synchronously
 *   finds the process suspended. A non-suspending step does a fenced
 *   version touch (IProcessStore::touch) right before its commands
 *   dispatch; 0 rows (ConcurrentProcessModification) aborts the wake before
 *   any command runs. A resumed await cancels its timeout intent in the
 *   resuming save's transaction.
 * - One transaction per state change: process save + wakeup intents in one
 *   ITransactionBoundary::run (joined when the caller already has one open).
 * - ResumeRetry on contention (bug 1, extraction variant). Only a definite
 *   lock acquisition enters. When a direct wake entry (start, ignite's first
 *   step, continue_scheduled, handle_timeout: what Action Scheduler and
 *   in-band callers invoke) cannot take the lock, the runner writes a
 *   ResumeRetry intent (due after the wake backoff, 2 s) and THEN throws
 *   ProcessLockUnavailable, so the wake is re-queued, never lost and never
 *   run unlocked. Inside wake() (a drain item) it only throws: the drain
 *   re-queues its claimed intent. A fact resume that cannot lock is parked
 *   (wave 5, AW2): a ResumeRetry intent carrying the fact
 *   (WakeupIntent::resume_fact()) on a scheduler that implements
 *   ICarriesFacts, and the resume subscriber succeeds, so the answer never
 *   spends its delivery budget. On any other scheduler it throws as in
 *   wave 3: the delivery invoker records a failed attempt for the resume
 *   subscriber and re-delivers the fact to it with backoff.
 * - The resuming fact's event id (wave 5, AW1, D13):
 *   LongProcess::resumed_by_event_id() in the post-await step, persisted
 *   with the resuming save (ProcessSteps::$resumed_by).
 * - Ignition (X7, bug 2): #[StartsOn] facts go through
 *   IProcessStore::insert_ignited() (ignition_key = uuid5(event_id,
 *   process_class) under UNIQUE (process_class, ignition_key)); the loser
 *   returns without a step. Manual start() never dedups.
 * - Stranded scan (5.3 step 5): scan_stranded() re-queues `scheduled` rows
 *   with no live intent and reports `running` ones.
 * - Start mode: StartMode::InBand (0.6, default) runs the first step in the
 *   request; StartMode::Deferred persists the process `scheduled` plus a
 *   Continue intent in the caller's transaction and takes no lock (sf
 *   default; legal inside a command because no step runs there).
 * - Step commands carry deterministic ids (DeterministicCommandId::for_step):
 *   a step re-run after a crash dispatches the same command ids.
 *
 * Wave 4 (register section 8 wave 4 core; D1, D3, D7, D13):
 *
 * - D3 keyed awaits: AwaitEvent::keyed() / AwaitAll::keyed() on refs the
 *   process mints (LongProcess::step_ref()); the suspending step's
 *   checkpoint commits with its await. resume_with_outcome() looks up
 *   (class, key) and (class, '') (plus the fact's IIntegrationEvent
 *   ancestors on a store without IMatchesFactAncestry). Keyed awaits and
 *   AwaitAny take the fact in every accepting process; 0.6-shaped awaits
 *   (unkeyed AwaitEvent, extractor AwaitAll, consumer mechanisms) keep
 *   first-wins (R1). AwaitAny: the first accepted branch resumes, a
 *   cancellation branch compensates. An AwaitAll over an empty key set does
 *   not suspend. IPrecheckAwait: register-then-check after the await
 *   committed and the step dispatched.
 * - D7 alarms: the Timeout intent is due at an absolute UTC instant fixed
 *   once at suspension (IHasDeadline, else now + timeout_seconds), stored
 *   as LongProcess::await_deadline(); AwaitAlarm waits for no fact.
 * - D1 inside steps: #[RetryStep] re-runs a failed step through a durable
 *   Continue intent before compensating (default 0 retries). A resumed
 *   step's argument (the fact, the gather, the precheck value) is persisted
 *   with the retry, and with an #[Async] post-await step's continuation
 *   (ProcessSteps::$resume, ResumeSource), so the re-run receives it.
 *
 * Constructor (R2): the 0.6.5 `(IDDDConfig, IProcessRepository)` call stays
 * valid; the repository became optional and the ports, the start mode and
 * the logger are optional trailing parameters. The config stays typed
 * IDDDConfig (consumers' runtime-compiled containers autowire this class).
 * A null port resolves from HostDefaults on first use (per-consumer ones
 * through HostDefaults::for(), the store adapting the given repository); a
 * port that cannot be resolved when it is needed throws IncorrectUsage.
 *
 * Errors: lock failures surface as ProcessLockUnavailable (a 0.6
 * LockingException carrying the port's LockNotAcquired); a version-fence
 * failure (ConcurrentProcessModification) aborts the wake without failing
 * or compensating the process, because another holder owns it.
 */
final class ProcessRunner implements IProcessEntry, IWakeHandler, IStrandedScanner {
  use RescheduleAware;

  /** Seconds a wake waits for its process lock (0.6: GET_LOCK(…, 5)). */
  private const LOCK_TIMEOUT_SECONDS = 5.0;

  /** @var array<string, bool> Tracks which events have resume subscriptions */
  private array $registered_events = [];

  /** @var array<string, array<string, bool>> process class → event class → ignition subscribed */
  private array $registered_starts = [];

  /** @var mixed Transient - resume_argument() output from the mechanism that woke the process */
  private mixed $resume_argument = null;

  /**
   * The persistable source of $resume_argument (ResumeSource shape), or
   * ['kind' => 'unpersistable'] when it cannot cross a wake; null when there
   * is no resume argument. Persisted with a RetryStep retry or an #[Async]
   * continuation of the resumed step, restored by continue_scheduled().
   */
  private ?array $resume_source = null;

  /** @var array<int, int> process id → last version this runner read or wrote */
  private array $versions = [];

  /** >0 while inside wake(): contention propagates and the caller re-queues its intent. */
  private int $wake_depth = 0;

  /** Set by a continuation: the step it resumes at runs even if it is #[Async]. */
  private bool $skip_async_once = false;

  private ?IProcessStore $resolved_store = null;
  private ?IProcessLock $resolved_lock = null;
  private ?IWakeupScheduler $resolved_wakeups = null;
  private ?ISubscriptionRegistry $resolved_subscriptions = null;
  private ?IClock $resolved_clock = null;
  private bool $boundary_resolved = false;
  private ?ITransactionBoundary $resolved_boundary = null;

  public function __construct(
    private readonly IDDDConfig $config,
    private readonly ?IProcessRepository $repository = null,
    private readonly ?IProcessLock $lock = null,
    private readonly ?IProcessStore $store = null,
    private readonly ?IWakeupScheduler $wakeups = null,
    private readonly ?ISubscriptionRegistry $subscriptions = null,
    private readonly ?ITransactionBoundary $boundary = null,
    private readonly ?IClock $clock = null,
    private readonly ?StartMode $start_mode = null,
    private readonly ?LoggerInterface $logger = null,
  ) {}

  // ─────────────────────────────────────────────────────────────────────────
  // Public API
  // ─────────────────────────────────────────────────────────────────────────

  /**
   * Register an event type for process resume.
   *
   * Call this for each event type that processes may await. The resume
   * subscription goes to the ISubscriptionRegistry at Subscriber::RESUME
   * (99, after listeners and ignitions). An event no registered consumer
   * owns is skipped with a note (its plugin is inactive), as in 0.6.
   *
   * @return $this For fluent chaining
   */
  public function register_event(string $event_class): self {
    if (isset($this->registered_events[$event_class])) {
      return $this;
    }

    if (!is_a($event_class, IIntegrationEvent::class, true)) {
      throw new \InvalidArgumentException("$event_class must implement IIntegrationEvent");
    }

    if (IntegrationHookName::resolve($event_class) === null) {
      IntegrationHookName::note_absent($event_class, 'process resume');
      return $this;
    }

    $this->registered_events[$event_class] = true;

    $this->subscriptions()->add(new Subscriber(
      $this->config->prefix() . '/resume:' . $event_class,
      Subscriber::RESUME,
      $event_class,
      function (IIntegrationEvent $event, string $event_id = ''): void {
        $this->resume_on_event($event, $event_id);
      },
    ));

    return $this;
  }

  /**
   * Register an ignition: integration event → new process, via #[StartsOn].
   *
   * A degenerate-in-reverse IntegrationListener: identical drain trigger and
   * unwrap/hydrate/stamp preamble, identical right to decline (from_event
   * returns null — the policy filter), but the reaction persists and stays
   * alive. Ignition does NOT ride the bus: starting a saga is not an act,
   * so no synthetic command pollutes the moment ledger — the process row
   * (with ignited_by_event_id as the causation edge) is the birth record,
   * and the first audit rows of the saga's life are its step commands.
   *
   * Priority 50 (Subscriber::IGNITION): after plain listeners (10), before
   * resumes (99) — so an event may ignite saga B before it wakes saga A,
   * deterministically, and a saga that both StartsOn and Awaits one event
   * class has its igniting instance consumed by ignition (the await sees
   * only later arrivals).
   *
   * @return $this For fluent chaining
   */
  public function register_start(string $process_class, string $event_class): self {
    if (isset($this->registered_starts[$process_class][$event_class])) {
      return $this;
    }

    if (!is_subclass_of($process_class, LongProcess::class)) {
      throw new \InvalidArgumentException("$process_class must extend LongProcess");
    }
    if (!is_a($event_class, IIntegrationEvent::class, true)) {
      throw new \InvalidArgumentException("$event_class must implement IIntegrationEvent");
    }
    if (!method_exists($process_class, 'from_event')) {
      throw new \InvalidArgumentException(
        "$process_class declares #[StartsOn] but has no static from_event() — the ignition projection is required."
      );
    }

    if (IntegrationHookName::resolve($event_class) === null) {
      IntegrationHookName::note_absent($event_class, 'process ignition');
      return $this;
    }

    $this->registered_starts[$process_class][$event_class] = true;

    $this->subscriptions()->add(new Subscriber(
      $this->config->prefix() . '/ignition:' . $process_class . '@' . $event_class,
      Subscriber::IGNITION,
      $event_class,
      function (IIntegrationEvent $event, string $event_id = '') use ($process_class): void {
        $this->ignite($process_class, $event, $event_id);
      },
    ));

    return $this;
  }

  /**
   * Start a new process — the EDGE door.
   *
   * Legal from flat contexts only: REST controllers, CLI, hook closures,
   * the fact drain. Inside a process it throws. Inside a command it throws
   * in the in-band mode (running the first step there would nest the step's
   * dispatched commands inside the caller's bus pass; handlers announce an
   * integration event instead and let #[StartsOn] react); in the deferred
   * mode no step runs, so a command may start a process atomically with its
   * own writes.
   *
   * In-band (default): insert, then run the first step under the process
   * lock. Deferred: insert as `scheduled` + a Continue intent in one
   * (joined) transaction; a worker's drain runs the first step.
   *
   * @throws ProcessStartedInsideCommand
   * @throws ProcessStartedInsideProcess
   * @throws ProcessLockUnavailable (in-band, after re-queueing a ResumeRetry)
   */
  public function start(LongProcess $process): void {
    $deferred = $this->start_mode() === StartMode::Deferred;
    $this->prepare_start($process, allow_inside_act: $deferred);

    if ($deferred) {
      $process->advance(status: 'scheduled', payload: $process->payload());
      $this->atomically(function () use ($process): void {
        $id = $this->store()->insert($process);
        $this->versions[$id] = 1;
        $this->wakeups()->schedule(WakeupIntent::continuation(
          $this->config->prefix(), $id, $process->current_step_index(), $this->clock()->now()
        ));
      });
      return;
    }

    $this->atomically(fn () => $this->versions[$this->store()->insert($process)] = 1);
    $this->run_started($process);
  }

  /**
   * IProcessEntry: the #[StartsOn] ignition door. Exactly one ignited process
   * per (process_class, event_id), however many deliveries or workers:
   * IProcessStore::insert_ignited() is the gate (X7). The loser returns
   * quietly without running a step. The first step runs after the insert,
   * under the per-process lock like every other wake; if that lock is
   * contended, a ResumeRetry runs it later (a redelivery of the fact finds
   * the ignition already done). Manual start() calls never pass through here
   * and are never deduped.
   *
   * An empty $eventId (an id-less legacy payload) cannot be deduped: the
   * process starts as 0.6 did, sourced 'event', without the ignition gate.
   *
   * @param class-string<LongProcess> $processClass
   * @throws ProcessLockUnavailable when the ignition or process lock is not acquired
   */
  public function ignite(string $processClass, IIntegrationEvent $event, string $eventId): void {
    $process = $processClass::from_event($event);
    if ($process === null) {
      return; // not my business — the policy declined
    }

    if ($eventId === '') {
      $process->mark_source('event');
      $this->start($process);
      return;
    }

    $process->mark_ignited_by($eventId);
    $process->mark_source('event');
    $this->prepare_start($process);

    // One INSERT against UNIQUE (process_class, ignition_key) on SQL hosts;
    // a store that gates with a named lock (LegacyProcessStore, wp) may throw
    // LockNotAcquired, and nothing was persisted then.
    $result = $this->locked(fn () => $this->store()->insert_ignited($process, $processClass, $eventId));
    if ($result === IgnitionResult::AlreadyIgnited) {
      return; // redelivery / concurrent worker: this fact already ignited its saga
    }

    $this->versions[(int) $process->get_id()] = $this->store()->version_of((int) $process->get_id()) ?? 1;
    $this->run_started($process);
  }

  /** IProcessEntry: wake the processes suspended on this fact. */
  public function resume(IIntegrationEvent $event): void {
    $this->resume_on_event($event);
  }

  /**
   * IWakeHandler: run one due wakeup (a drain item). Stale = no-op;
   * contention throws without scheduling a ResumeRetry (the caller
   * re-queues the claimed intent).
   */
  public function wake(WakeupIntent $intent): void {
    if ($intent->kind === WakeKind::Deliver) {
      throw new \TangibleDDD\IncorrectUsage("ProcessRunner does not run Deliver wakes ({$intent->key})");
    }
    if ($intent->process_id === null) {
      throw new \InvalidArgumentException("Wakeup {$intent->key} has no process id");
    }

    $this->wake_depth++;
    try {
      match ($intent->kind) {
        WakeKind::Continue => $this->continue_scheduled($intent->process_id, $intent->step_index),
        WakeKind::Timeout => $this->handle_timeout($intent->process_id, (int) $intent->step_index),
        WakeKind::ResumeRetry => $this->resume_retry($intent),
      };
    } finally {
      $this->wake_depth--;
    }
  }

  /**
   * IStrandedScanner (register 5.3 step 5): `scheduled` rows with no live
   * intent get a fresh Continue intent (stale-safe); `running` rows are
   * reported only.
   */
  public function scan_stranded(\DateTimeImmutable $now): StrandedScanReport {
    $requeued = [];
    $reported = [];
    foreach ($this->store()->find_stranded($now) as $stranded) {
      if ($stranded->status !== 'scheduled') {
        $reported[] = $stranded;
        continue;
      }
      $intent = WakeupIntent::continuation(
        $this->config->prefix(), $stranded->process_id, $stranded->step_index, $now,
        'stranded-' . $now->setTimezone(new \DateTimeZone('UTC'))->format('YmdHis'),
      );
      $this->atomically(fn () => $this->wakeups()->schedule($intent));
      $requeued[] = $stranded->process_id;
    }
    return new StrandedScanReport($requeued, $reported);
  }

  /**
   * Continue a scheduled process (the Continue wake: Action Scheduler's
   * `{prefix}_process_continue` on WordPress). Stale-safe: under the lock
   * the row must still be `scheduled` and, when $step_index is given, at
   * that step.
   */
  public function continue_scheduled(int $process_id, ?int $step_index = null): void {
    $this->with_process_lock(
      $process_id,
      function () use ($process_id, $step_index): void {
        $process = $this->find($process_id);
        if ($process === null || $process->status() !== 'scheduled') {
          return; // deleted, finished, or already continued
        }
        if ($step_index !== null && $process->current_step_index() !== $step_index) {
          return; // a continuation for a step already passed
        }

        $this->in_scope($process, function () use ($process): void {
          $process->advance(status: 'running', payload: $process->payload());
          $this->persist($process);
          $this->skip_async_once = true;
          $this->restore_resume($process);
          $this->run($process);
        });
      },
      fn () => $this->retry_intent($process_id, $step_index, 'scheduled', 0),
    );
  }

  /**
   * Resume suspended processes when an integration event fires. Each
   * candidate is pre-filtered without the lock, then re-read and re-checked
   * under it. Contention parks the fact (AW2, see resume_with_outcome());
   * when it cannot be parked it propagates and the delivery retries this
   * subscriber.
   *
   * @param string $event_id the fact's event id; '' = the ambient fact's
   *   (Correlation::current_fact()) when it is this fact's class
   */
  public function resume_on_event(IIntegrationEvent $event, string $event_id = ''): void {
    $this->resume_with_outcome($event, $event_id);
  }

  /**
   * resume_on_event() with what it did (D3). Candidates are tried in id
   * order. A keyed await or an AwaitAny takes the fact in every process
   * that accepts it: a cancellation fact (AwaitAny::cancelled_by) reaches
   * every process it cancels, and keyed awaits accept only their own key,
   * so a keyed answer reaches exactly the process that minted the key. A
   * 0.6-shaped await (unkeyed AwaitEvent, extractor-keyed AwaitAll, a
   * consumer mechanism) keeps 0.6's first-wins: once one of them took the
   * fact, the others do not (R1).
   *
   * Lookup: find_waiting_for(class) for an unkeyed fact; for a fact reporting
   * an await key (IAwaitKeyed), find_waiting_for(class, key) plus the unkeyed
   * rows find_waiting_for(class, ''), so a route-indexing store (sf) answers
   * from its index and a column store (mem, pdo, wp, which ignore the key)
   * returns its usual candidates. On a store without IMatchesFactAncestry
   * the fact's IIntegrationEvent ancestors are looked up too (an AwaitAny
   * row holds the branches' common ancestor); a row found only that way is
   * considered only when it is an AwaitAny, so a 0.6 await on a parent
   * class is not reached by a subclass fact there (R1, fix round 2).
   * accepts() is the final filter.
   *
   * Contention (AW2, wave 5): a candidate whose lock cannot be taken does not
   * fail the delivery. The fact is parked as a fact-carrying ResumeRetry
   * (WakeupIntent::resume_fact(), due after the wake backoff) and the next
   * candidate is tried; the resume subscriber then succeeds, so the answer
   * never spends its per-subscriber delivery budget and is never
   * dead-lettered while the process waits. The wakeup retries on its own
   * budget and is never dropped (Drain). A parked first-wins candidate counts
   * as having taken the fact. The fact is parked only when the scheduler
   * carries facts (ICarriesFacts), the event id is known and the fact
   * encodes; otherwise ProcessLockUnavailable propagates as in wave 3 (the
   * delivery invoker retries the subscriber).
   *
   * @param string $event_id the fact's event id; '' = the ambient fact's
   *   (Correlation::current_fact()) when it is this fact's class
   */
  public function resume_with_outcome(IIntegrationEvent $event, string $event_id = ''): ResumeReport {
    $event_id = $this->event_id_of($event, $event_id);
    $resumed = [];
    $accumulated = [];
    $cancelled = [];
    $deferred = [];
    $first_taken = false; // a 0.6-shaped await already took this fact

    foreach ($this->candidates($event) as $process_id => $exact) {
      try {
        $candidate = $this->store()->find($process_id);
      } catch (QuarantinedProcess) {
        continue; // undecodable row: quarantined by the store, the worker continues
      }
      $await = $candidate?->await_mechanism();
      if ($candidate === null || $candidate->status() !== 'suspended' || $await === null || !self::reachable($await, $exact) || !$await->accepts($event)) {
        continue;
      }
      if ($first_taken && self::first_wins($await)) {
        continue; // 0.6: only the first accepting process per fact (R1)
      }

      $entered = false;
      try {
        $this->with_process_lock($process_id, function () use ($process_id, $exact, $event, $event_id, &$entered, &$first_taken, &$resumed, &$accumulated, &$cancelled): void {
          $entered = true;
          $this->resume_locked($process_id, $exact, $event, $event_id, $first_taken, $resumed, $accumulated, $cancelled);
        });
      } catch (ProcessLockUnavailable $e) {
        // Only this candidate's own acquisition is parked; a lock failure
        // raised inside its step propagates as before.
        if ($entered || !$this->park($candidate, $event, $event_id)) {
          throw $e;
        }
        $deferred[] = $process_id;
        if (self::first_wins($await)) {
          $first_taken = true;
        }
      }
    }

    return new ResumeReport($resumed, $accumulated, $cancelled, $deferred);
  }

  /**
   * One candidate's resume, under its lock: re-read, re-check, then
   * accumulate, cancel or resume (see resume_with_outcome()).
   *
   * @param list<int> $resumed
   * @param list<int> $accumulated
   * @param list<int> $cancelled
   */
  private function resume_locked(int $process_id, bool $exact, IIntegrationEvent $event, string $event_id, bool &$first_taken, array &$resumed, array &$accumulated, array &$cancelled): void {
    $process = $this->find($process_id); // re-read under the lock (C6, C7)
    if ($process === null || $process->status() !== 'suspended') {
      return;
    }
    $mechanism = $process->await_mechanism();
    if ($mechanism === null || !self::reachable($mechanism, $exact) || !$mechanism->accepts($event)) {
      return;
    }
    if (self::first_wins($mechanism)) {
      if ($first_taken) {
        return;
      }
      $first_taken = true;
    }

    $this->in_scope($process, function () use ($process, $event, $event_id, $mechanism, &$resumed, &$accumulated, &$cancelled): void {
      $id = (int) $process->get_id();
      $updated = $mechanism->accumulate($event);

      if (!$updated->is_satisfied()) {
        // Partial arrival: persist the tally, stay suspended (the alarm stays).
        $process->update_await($updated);
        $this->persist($process);
        $accumulated[] = $id;
        return;
      }

      $suspended_at = $process->current_step_index();
      $alarm = $this->has_alarm($mechanism) ? WakeupIntent::timeout_key($id, $suspended_at) : null;

      $reason = $updated instanceof ICancellingAwait ? $updated->cancellation_reason($event) : null;
      if ($reason !== null) {
        // A cancellation branch: compensate, as a failed alarm does (see handle_timeout).
        $process->advance(status: 'running', payload: $process->payload());
        $process->begin_compensation($reason);
        $this->persist($process, null, $alarm);
        $cancelled[] = $id;
        $this->execute_compensation($process);
        return;
      }

      $process->advance_step();
      $this->take_resume($updated->resume_argument($event), ResumeSource::of_mechanism($updated, $event, $event_id));
      $this->stamp_resume($process);
      $process->steps()?->mark_resumed_by($event_id); // AW1: the post-await step's cause (D13)
      $process->advance(status: 'running', payload: $process->payload());
      $this->persist($process, null, $alarm);
      $resumed[] = $id;

      try {
        $this->run($process);
      } finally {
        $this->clear_resume();
      }
    });
  }

  /** The fact's event id: the given one, else the ambient fact's when it is this fact. */
  private function event_id_of(IIntegrationEvent $event, string $event_id): string {
    if ($event_id !== '') {
      return $event_id;
    }
    $fact = Correlation::current_fact();
    return $fact !== null && ($fact->event_class === '' || $fact->event_class === get_class($event)) ? $fact->event_id : '';
  }

  /**
   * AW2: write the fact-carrying ResumeRetry for a candidate whose lock was
   * taken. False when the fact cannot be parked (see resume_with_outcome());
   * the caller then lets the lock failure propagate.
   */
  private function park(LongProcess $candidate, IIntegrationEvent $event, string $event_id): bool {
    if ($event_id === '' || !$this->wakeups() instanceof ICarriesFacts) {
      return false;
    }
    $fact = ResumeSource::fact($event, $event_id);
    if ($fact === null) {
      return false;
    }

    $now = $this->clock()->now();
    $intent = WakeupIntent::resume_fact(
      $this->config->prefix(), (int) $candidate->get_id(), $candidate->current_step_index(), $fact,
      $now->modify('+' . WakeRetryPolicy::backoff_seconds(1) . ' seconds'),
    );
    try {
      $this->atomically(fn () => $this->wakeups()->schedule($intent));
    } catch (Throwable $e) {
      Log::write($this->logger, sprintf(
        '[%s process] fact %s for process #%d could not take its lock and could not be parked as %s: %s',
        $this->config->prefix(), $event_id, (int) $candidate->get_id(), $intent->key, $e->getMessage()
      ), 'error');
      return false;
    }
    return true;
  }

  /**
   * The parked fact's wake (AW2): resume the one process it was parked for,
   * stale-safe (still `suspended` at the step it was parked at, and still
   * accepting the fact). Contention propagates: the drain re-queues the
   * claimed intent on the wake budget. The R1 reachability guard is
   * re-applied with the exactness the candidate lookup gives now, so a
   * subclass fact still reaches only an AwaitAny on an exact-match store.
   */
  private function resume_parked(WakeupIntent $intent): void {
    $id = (int) $intent->process_id;
    $fact = (array) $intent->fact;
    $event = ResumeSource::event($fact);
    $event_id = (string) ($fact['event_id'] ?? '');

    $this->with_process_lock($id, function () use ($id, $intent, $event, $event_id): void {
      $process = $this->find($id);
      if ($process === null || $process->status() !== 'suspended' || $process->current_step_index() !== $intent->step_index) {
        return; // resumed, cancelled or timed out meanwhile
      }
      $exact = $this->candidates($event)[$id] ?? null;
      if ($exact === null) {
        return; // no longer waiting for this fact
      }
      $first_taken = false;
      $resumed = $accumulated = $cancelled = [];
      $this->resume_locked($id, $exact, $event, $event_id, $first_taken, $resumed, $accumulated, $cancelled);
    });
  }

  /**
   * Does this await keep 0.6's first-wins on a fact? Unkeyed AwaitEvent,
   * extractor-keyed AwaitAll and consumer mechanisms: yes (0.6 resumed only
   * the first accepting process; R1). Keyed awaits and AwaitAny (whose
   * cancellation facts must reach every process they cancel): no, every
   * accepting process takes the fact.
   */
  private static function first_wins(IAwaitMechanism $mechanism): bool {
    return match (true) {
      $mechanism instanceof AwaitAny => false,
      $mechanism instanceof AwaitEvent => $mechanism->await_key === null,
      $mechanism instanceof AwaitAll => !$mechanism->is_keyed(),
      default => true,
    };
  }

  /**
   * Candidate process ids for $event (see resume_with_outcome), in id
   * order, each mapped to whether the store matched it on the fact's own
   * class (true) or only through one of its ancestors (false).
   *
   * @return array<int, bool>
   */
  private function candidates(IIntegrationEvent $event): array {
    $store = $this->store();
    $class = get_class($event);
    $key = AwaitRoute::key_of($event);
    $ids = $key === null
      ? $store->find_waiting_for($class)
      : [...$store->find_waiting_for($class, $key), ...$store->find_waiting_for($class, '')];
    $found = array_fill_keys($ids, true);

    if (!$store instanceof IMatchesFactAncestry) {
      // An exact-match column store: an AwaitAny row holds the branches'
      // common ancestor in `waiting_for`, so ask for each ancestor as well.
      foreach ([...array_values(class_parents($event) ?: []), ...array_values(class_implements($event) ?: [])] as $ancestor) {
        if (is_a($ancestor, IIntegrationEvent::class, true)) {
          foreach ($store->find_waiting_for($ancestor) as $id) {
            $found[$id] ??= false;
          }
        }
      }
    }

    ksort($found);
    return $found;
  }

  /**
   * R1 on exact-match stores: a row found only through an ancestor of the
   * fact is a candidate when it is an AwaitAny (whose `waiting_for` holds
   * its branches' common ancestor). A 0.6-shaped await on a parent class
   * stays unreached by a subclass fact, as on 0.6.
   */
  private static function reachable(IAwaitMechanism $mechanism, bool $exact): bool {
    return $exact || $mechanism instanceof AwaitAny;
  }

  /**
   * Await-timeout alarm (wall clock — deliberately not pause-aware, see docs/adr/0006-awaitall-timeout-is-wall-clock.md).
   * Stale-timer guard: no-op unless still suspended at the SAME step index,
   * checked on the row re-read under the lock.
   */
  public function handle_timeout(int $process_id, int $step_index): void {
    // Wake entry point like continue_scheduled: arm the resource governor
    // here. The FAIL branch below runs execute_compensation() without
    // passing through run(), so without this, time_exceeded() sees null.
    $this->started_at = time();

    $this->with_process_lock(
      $process_id,
      function () use ($process_id, $step_index): void {
        $process = $this->find($process_id);

        if ($process === null || $process->status() !== 'suspended') {
          return;
        }
        if ($process->current_step_index() !== $step_index) {
          return; // stale alarm — the saga already woke and moved on
        }

        $mechanism = $process->await_mechanism();
        if ($mechanism === null) {
          return;
        }

        $this->in_scope($process, function () use ($process, $mechanism): void {
          if ($mechanism->on_timeout() === AwaitAll::TIMEOUT_PROCEED) {
            $process->advance_step();
            $this->take_resume($mechanism->resume_argument(null), ResumeSource::of_mechanism($mechanism, null));
            $this->stamp_resume($process);
            $process->advance(status: 'running', payload: $process->payload());
            $this->persist($process);
            try {
              $this->run($process);
            } finally {
              $this->clear_resume();
            }
            return;
          }

          // TIMEOUT_FAIL. Call execute_compensation() directly rather than run():
          // when the suspended step is the process's first step, begin_compensation()
          // leaves undo_index at -1 (nothing completed yet to undo), which is the
          // same value is_compensating() reports for "no compensation in progress" —
          // routing through run()'s is_compensating() gate would misfire back into
          // execute_forward().
          $missing = method_exists($mechanism, 'missing') ? implode(', ', $mechanism->missing()) : '';
          $process->advance(status: 'running', payload: $process->payload());
          $process->begin_compensation('Await timed out' . ($missing !== '' ? " — missing: $missing" : ''));
          $this->persist($process);
          $this->execute_compensation($process);
        });
      },
      fn () => $this->retry_intent($process_id, $step_index, 'suspended', 0),
    );
  }

  // ─────────────────────────────────────────────────────────────────────────
  // Start, brackets, persistence
  // ─────────────────────────────────────────────────────────────────────────

  /**
   * First half of start(): guards, ignition absorb, source and lifecycle.
   * Persists nothing and runs no step.
   */
  private function prepare_start(LongProcess $process, bool $allow_inside_act = false): void {
    // Guards read the facade: "what am I inside?" is the ambient cause's kind.
    $cause = Correlation::peek()?->cause;

    if ($cause?->kind === Kind::Act && !$allow_inside_act) {
      throw new ProcessStartedInsideCommand(get_class($process), $cause->label ?? $cause->id);
    }
    if ($cause?->kind === Kind::Trajectory) {
      throw new ProcessStartedInsideProcess(get_class($process), $cause->id);
    }

    // The absorb: a manual ->start() inside a drain is a legal-but-
    // dispreferred spelling of event ignition — the ambient fact IS the
    // igniter, so record the truth instead of a false cold root.
    // (#[StartsOn] stays the better door: it adds dedup and discovery.)
    if ($process->ignited_by_event_id() === null && $cause?->kind === Kind::Fact) {
      $process->mark_ignited_by($cause->id);
      $process->mark_source('event');
    }

    if ($process->source() === null) {
      // WP-CLI runs under the CLI SAPI, so this is the 0.6 rule.
      $process->mark_source(PHP_SAPI === 'cli' ? 'cli' : 'web');
    }

    // Story inheritance: an ignition drain's scope wins, else a fresh story —
    // minted WITHOUT touching the ambient (current() would persist a mint
    // into the worker and bleed into whatever runs next).
    $correlation = Correlation::peek()?->correlation_id
      ?? \TangibleDDD\Domain\Shared\Uuid::v4();

    $steps = $this->create_process_steps($process);
    $process->initialize_lifecycle($correlation, $steps);
  }

  /** Second half of an in-band start or ignition: the first step, under the lock. */
  private function run_started(LongProcess $process): void {
    $id = (int) $process->get_id();
    $this->with_process_lock(
      $id,
      fn () => $this->in_scope($process, fn () => $this->run($process)),
      fn () => $this->retry_intent($id, $process->current_step_index(), 'running', $this->version_of($id)),
    );
  }

  /** The ResumeRetry wake: repeat the wake its expected status names. */
  private function resume_retry(WakeupIntent $intent): void {
    if ($intent->fact !== null) {
      $this->resume_parked($intent);
      return;
    }
    $id = (int) $intent->process_id;
    match ($intent->expected_status) {
      'scheduled' => $this->continue_scheduled($id, $intent->step_index),
      'suspended' => $intent->step_index === null ? null : $this->handle_timeout($id, $intent->step_index),
      'running' => $this->resume_started($id, $intent->step_index, $intent->retry_version()),
      default => null,
    };
  }

  /**
   * Run the first step of a process whose in-band start could not take the
   * lock. Stale-safe: the row must still be `running` at the same step and
   * the same version (a holder that ran it bumped the version).
   */
  private function resume_started(int $process_id, ?int $step_index, int $version): void {
    $this->with_process_lock($process_id, function () use ($process_id, $step_index, $version): void {
      $process = $this->find($process_id);
      if ($process === null || $process->status() !== 'running') {
        return;
      }
      if (($step_index !== null && $process->current_step_index() !== $step_index) || $this->version_of($process_id) !== $version) {
        return;
      }
      $this->in_scope($process, function () use ($process): void {
        // A repaired post-await step (ResumeStrandedProcess) gets its argument back from the row.
        $this->restore_resume($process);
        $this->run($process);
      });
    });
  }

  /**
   * The sealed bracket's scope half — every saga wake executes inside it:
   * the correlation scope (dispatched commands stay in the saga's trace;
   * scope-exit is worker hygiene — one worker runs many wakes) and the
   * process frame (what makes command-inside-process-scope legible to the
   * guards). The lock half is with_process_lock(), taken BEFORE the row is
   * re-read.
   */
  private function in_scope(LongProcess $process, callable $work): void {
    $ctx = new TraceContext($process->correlation_id());
    Correlation::within($ctx->for_trajectory((string) $process->get_id(), get_class($process)), $work);
  }

  /**
   * Run $fn holding the per-process lock (IProcessLock; tenant '' in core).
   * Only a definite acquisition enters; otherwise nothing ran, no release is
   * issued for a lock never held, a direct entry ($retry given, outside
   * wake()) re-queues itself as a ResumeRetry intent, and
   * ProcessLockUnavailable propagates.
   *
   * @param null|\Closure(): WakeupIntent $retry
   */
  private function with_process_lock(int $process_id, callable $fn, ?\Closure $retry = null): void {
    $lock = $this->lock();
    try {
      $handle = $lock->acquire(new LockKey($this->config->prefix(), '', $process_id), self::LOCK_TIMEOUT_SECONDS);
    } catch (LockNotAcquired $e) {
      if ($retry !== null && $this->wake_depth === 0) {
        $this->requeue($retry(), $e);
      }
      throw new ProcessLockUnavailable($e->getMessage(), 0, $e);
    }

    try {
      $fn();
    } finally {
      $lock->release($handle);
    }
  }

  private function retry_intent(int $process_id, ?int $step_index, string $expected_status, int $version): WakeupIntent {
    $now = $this->clock()->now();
    return WakeupIntent::resume_retry(
      $this->config->prefix(), $process_id, $step_index, $expected_status, $version,
      $now->modify('+' . WakeRetryPolicy::backoff_seconds(1) . ' seconds'),
      $now->setTimezone(new \DateTimeZone('UTC'))->format('YmdHis.u'),
    );
  }

  /** Write the ResumeRetry; a scheduler that cannot take it is logged, never silent. */
  private function requeue(WakeupIntent $intent, LockNotAcquired $cause): void {
    try {
      $this->atomically(fn () => $this->wakeups()->schedule($intent));
    } catch (Throwable $e) {
      Log::write($this->logger, sprintf(
        '[%s process] wake of process #%d could not take its lock (%s) and could not be re-queued as %s: %s',
        $this->config->prefix(), (int) $intent->process_id, $cause->getMessage(), $intent->key, $e->getMessage()
      ), 'error');
    }
  }

  /**
   * Runs $fn, turning the port's LockNotAcquired into the 0.6-catchable
   * ProcessLockUnavailable (a LockingException).
   *
   * @template T
   * @param callable():T $fn
   * @return T
   */
  private function locked(callable $fn): mixed {
    try {
      return $fn();
    } catch (LockNotAcquired $e) {
      throw new ProcessLockUnavailable($e->getMessage(), 0, $e);
    }
  }

  /**
   * "save + intents" as one state change (register 5.3): inside the
   * boundary's transaction, or inside the caller's when one is already open
   * (joining it rather than nesting, which the Reject policy forbids). With
   * no boundary at all the work runs directly.
   *
   * @template T
   * @param callable():T $work
   * @return T
   */
  private function atomically(callable $work): mixed {
    $boundary = $this->boundary();
    if ($boundary === null || $boundary->is_active()) {
      return $work();
    }
    return $boundary->run($work);
  }

  /** A version-fenced save of the process's current state, with its intents, in one transaction. */
  private function persist(LongProcess $process, ?WakeupIntent $schedule = null, ?string $cancel = null): void {
    $this->atomically(function () use ($process, $schedule, $cancel): void {
      $id = (int) $process->get_id();
      $this->versions[$id] = $this->store()->save($process, $this->version_of($id));
      if ($cancel !== null) {
        $this->wakeups()->cancel($cancel);
      }
      if ($schedule !== null) {
        $this->wakeups()->schedule($schedule);
      }
    });
  }

  /**
   * The fenced version touch right before a step's commands dispatch
   * (register 3.7, CR-5): if another holder changed the row since this
   * runner read it, ConcurrentProcessModification aborts the wake before any
   * command runs.
   */
  private function fence(LongProcess $process): void {
    $id = (int) $process->get_id();
    $this->versions[$id] = $this->atomically(fn () => $this->store()->touch($id, $this->version_of($id)));
  }

  private function find(int $process_id): ?LongProcess {
    $process = $this->store()->find($process_id);
    if ($process !== null) {
      $this->versions[$process_id] = $this->store()->version_of($process_id) ?? 1;
    }
    return $process;
  }

  private function version_of(int $process_id): int {
    return $this->versions[$process_id] ??= ($this->store()->version_of($process_id) ?? 1);
  }

  // ─────────────────────────────────────────────────────────────────────────
  // Unified execution
  // ─────────────────────────────────────────────────────────────────────────

  /**
   * Run the process from its current state.
   *
   * This is the single entry point for all execution paths.
   * Handles both forward execution and compensation.
   */
  private function run(LongProcess $process): void {
    $this->started_at = time();

    try {
      // failure_message() is set only by begin_compensation() and never
      // cleared, so a process that has one but is not compensating has nothing
      // left to undo and is not failed yet: a continuation queued after its
      // last undo step (older code scheduled 'undo-end') or a first-step
      // failure. execute_compensation() then just finishes it.
      if ($process->is_compensating() || $process->failure_message() !== null) {
        $this->execute_compensation($process);
      } else {
        $this->execute_forward($process);
      }
    } catch (AwaitedEventNotRegistered|ConcurrentProcessModification $e) {
      // A wiring bug, or another holder owns the row: not a business
      // failure — don't mark the process failed or announce ProcessFailed.
      throw $e;
    } catch (Throwable $e) {
      // Ensure we don't leave process in inconsistent state
      if ($process->status() !== 'failed') {
        $process->fail($e->getMessage());
        $this->persist($process);
        (new ProcessFailed($process, $e->getMessage()))->dispatch($this->config);
      }
      throw $e;
    } finally {
      // A precheck or an empty gather sets it mid-run; never carry it into the next wake.
      $this->clear_resume();
    }
  }

  private function take_resume(mixed $argument, ?array $source): void {
    $this->resume_argument = $argument;
    $this->resume_source = $source ?? ['kind' => 'unpersistable'];
  }

  private function clear_resume(): void {
    $this->resume_argument = null;
    $this->resume_source = null;
  }

  /**
   * A continuation that re-runs a resumed step (a RetryStep retry, an
   * #[Async] post-await step) gets the step's argument back from the row. A
   * source that no longer decodes is logged; the step then runs without it
   * and fails or copes on its own.
   */
  private function restore_resume(LongProcess $process): void {
    $source = $process->is_compensating() ? null : $process->resume_source();
    if ($source === null) {
      return;
    }
    unset($source['step_index']);
    try {
      $this->take_resume(ResumeSource::restore($source), $source);
    } catch (Throwable $e) {
      Log::write($this->logger, sprintf(
        '[%s process] process #%d: the persisted argument of step %s cannot be restored: %s',
        $this->config->prefix(), (int) $process->get_id(), (string) $process->current_step_name(), $e->getMessage()
      ), 'error');
    }
  }

  /**
   * The resuming save (a fact, an alarm PROCEED, a precheck hit, an empty
   * gather) carries the post-await step's argument source, so a worker that
   * dies inside that step leaves a row ResumeStrandedProcess can re-run with
   * the same argument (WP8-10). The step's completion clears it. An
   * unpersistable argument leaves none: the repaired re-run then gets null.
   */
  private function stamp_resume(LongProcess $process): void {
    $persistable = $this->resume_source !== null && ($this->resume_source['kind'] ?? null) !== 'unpersistable';
    $process->set_resume_source($persistable ? $this->resume_source : null);
  }

  /**
   * Persist the in-memory resume source with the next save, for a re-run of
   * the current step in a later wake. False when the argument cannot be
   * persisted (the caller decides what that means).
   */
  private function keep_resume_for_rerun(LongProcess $process): bool {
    if ($this->resume_source === null) {
      $process->set_resume_source(null);
      return true;
    }
    if (($this->resume_source['kind'] ?? null) === 'unpersistable') {
      return false;
    }
    $process->set_resume_source($this->resume_source);
    return true;
  }

  /**
   * Execute forward steps until completion, suspension, or reschedule.
   */
  private function execute_forward(LongProcess $process): void {
    $reflection = new ReflectionClass($process);
    $skip_async = $this->skip_async_once;
    $this->skip_async_once = false;

    while (!$process->is_steps_complete()) {
      $step_name = $process->current_step_name();
      if ($step_name === null) {
        break;
      }

      $method = $reflection->getMethod($step_name);

      // #[Async] forces a reschedule before execution — once: the
      // continuation that resumes at this step runs it.
      if ($this->has_async_attribute($method) && !$skip_async) {
        $this->schedule_continuation($process);
        return;
      }
      $skip_async = false;
      $input_payload = $process->payload();

      try {
        $result = $this->execute_step($process, $method);

        if (!($result instanceof Result)) {
          throw new \RuntimeException(
            "Step {$step_name} must return a Result, got " . get_debug_type($result)
          );
        }

        if ($result->should_suspend()) {
          // F2: the await (and its timeout intent) commits before the
          // step's commands dispatch. True = the await was already
          // satisfied (an empty key set, or the precheck): carry on.
          if ($this->suspend_then_dispatch($process, $result, (string) $process->current_step_index(), false)) {
            continue;
          }
          return;
        }

        $this->fence($process);
        $this->dispatch_commands($result, $process, (string) $process->current_step_index(), false);

        // Record checkpoint for potential compensation
        $process->record_checkpoint($result->checkpoint);

        // Advance to next step
        $process->advance_step();
        $process->advance(status: 'running', payload: $result->payload);
        $this->clear_resume(); // Clear after first step post-resume
        $process->set_resume_source(null);
        $this->persist($process);

        // Check resources after each step
        if (!$process->is_steps_complete() && $this->resources_exceeded()) {
          $this->schedule_continuation($process);
          return;
        }

      } catch (AwaitedEventNotRegistered|ConcurrentProcessModification $e) {
        // Wiring bug / lost ownership, not a business failure — don't compensate.
        throw $e;
      } catch (Throwable $e) {
        // The step's retry policy first (D1; default 0 retries), then compensation.
        if ($this->retry_step($process, $method, $input_payload, $e)) {
          return;
        }
        $this->enter_compensation($process, $e->getMessage());
        $this->execute_compensation($process);
        return;
      }
    }

    // All steps completed
    $process->complete();
    $this->persist($process);
  }

  /**
   * Execute compensations in reverse order for completed steps.
   */
  private function execute_compensation(LongProcess $process): void {
    $reflection = new ReflectionClass($process);
    $skip_async = $this->skip_async_once;
    $this->skip_async_once = false;

    $cause = new \RuntimeException(
      $process->failure_message()
        ? "Process failed at {$process->failed_step()}: {$process->failure_message()}"
        : 'Process failed'
    );

    while (!$process->is_compensation_complete()) {
      $step_name = $process->current_undo_step();

      if ($step_name === null) {
        $process->advance_compensation();
        $this->persist($process);
        continue;
      }

      $comp_method_name = $process->compensation_for($step_name);

      // No compensation registered - skip
      if ($comp_method_name === null) {
        $process->advance_compensation();
        $this->persist($process);
        continue;
      }

      $method = $reflection->getMethod($comp_method_name);

      // #[Async] on compensation method (once; see execute_forward)
      if ($this->has_async_attribute($method) && !$skip_async) {
        $this->schedule_continuation($process, 'undo-' . $step_name);
        return;
      }
      $skip_async = false;

      try {
        $checkpoint = $process->checkpoint_for($step_name);
        $result = $method->invoke($process, $cause, $checkpoint);

        if ($result->should_suspend()) {
          $this->suspend_then_dispatch($process, $result, $step_name, true);
          return;
        }

        $this->fence($process);
        $this->dispatch_commands($result, $process, $step_name, true);

        $process->advance(status: 'running', payload: $result->payload);
        $process->advance_compensation();
        $this->persist($process);

        // Only yield while undo steps remain (as execute_forward() does with
        // is_steps_complete()). After the last one undo_index is -1, which also
        // reads as "not compensating": a continuation scheduled now would wake
        // into execute_forward() and re-run the failed step. Finish instead.
        if (!$process->is_compensation_complete() && $this->resources_exceeded()) {
          $this->schedule_continuation($process, 'undo-' . $process->current_undo_step());
          return;
        }

      } catch (AwaitedEventNotRegistered|ConcurrentProcessModification $e) {
        // Wiring bug / lost ownership, not a compensation failure — don't relabel.
        throw $e;
      } catch (Throwable $e) {
        // Compensation failed - mark as failed and re-throw
        $process->fail('Compensation failed: ' . $e->getMessage());
        $this->persist($process);
        (new ProcessFailed($process, 'Compensation failed: ' . $e->getMessage()))->dispatch($this->config);
        throw $e;
      }
    }

    // All compensations complete
    $process->finish_compensation();
    $this->persist($process);
  }

  /**
   * begin_compensation as one state change. A process that had already
   * persisted its suspension (a step's command failed after the await
   * committed) leaves `suspended` first, so no fact can resume it mid-
   * compensation, and its timeout intent is cancelled with the save.
   */
  private function enter_compensation(LongProcess $process, string $message): void {
    $cancel = $this->withdraw_await($process);
    $process->begin_compensation($message);
    $process->set_resume_source(null);
    $this->persist($process, null, $cancel);
  }

  /**
   * A process that had already persisted its suspension leaves `suspended`
   * (status running, await gone). Returns the alarm key to cancel with the
   * next save, if any.
   */
  private function withdraw_await(LongProcess $process): ?string {
    if ($process->status() !== 'suspended') {
      return null;
    }
    $mechanism = $process->await_mechanism();
    $cancel = $mechanism !== null && $this->has_alarm($mechanism)
      ? WakeupIntent::timeout_key((int) $process->get_id(), $process->current_step_index())
      : null;
    $process->advance(status: 'running', payload: $process->payload());
    return $cancel;
  }

  /** Does this await carry a Timeout intent (relative seconds or an absolute deadline)? */
  private function has_alarm(IAwaitMechanism $mechanism): bool {
    return $mechanism->timeout_seconds() > 0
      || ($mechanism instanceof IHasDeadline && $mechanism->deadline() !== null);
  }

  /**
   * RetryStep (D1 inside steps): when the failed step still has retries,
   * withdraw its await (if it had suspended), persist the process
   * `scheduled` at the same step with its input payload and, for a
   * post-await step, the source of the fact (or gather) it was resumed with
   * (ProcessSteps::$resume), and schedule the re-run as a Continue intent
   * after the policy backoff, in one state change. The continuation restores
   * the argument, so the retry receives what the first attempt received.
   * False = no retry left (or none declared), or a resume argument that
   * cannot be persisted (logged): compensate.
   */
  private function retry_step(LongProcess $process, ReflectionMethod $method, ?\TangibleDDD\Domain\Shared\JsonLifecycleValue $input_payload, Throwable $error): bool {
    $attrs = $method->getAttributes(RetryStep::class);
    if ($attrs === []) {
      return false;
    }
    /** @var RetryStep $policy */
    $policy = $attrs[0]->newInstance();
    $step = $method->getName();
    $used = $process->step_attempts($step);
    if ($used >= $policy->attempts) {
      return false;
    }
    if (!$this->keep_resume_for_rerun($process)) {
      Log::write($this->logger, sprintf(
        '[%s process] step %s of process #%d failed (%s) and is not retried: the argument it was resumed with cannot be persisted',
        $this->config->prefix(), $step, (int) $process->get_id(), $error->getMessage()
      ), 'error');
      return false;
    }

    $cancel = $this->withdraw_await($process);
    $process->record_step_attempt($step);
    $process->advance(status: 'scheduled', payload: $input_payload);
    $this->persist(
      $process,
      WakeupIntent::continuation(
        $this->config->prefix(),
        (int) $process->get_id(),
        $process->current_step_index(),
        $this->clock()->now()->modify('+' . $policy->backoff_seconds . ' seconds'),
        'retry-' . ($used + 1),
      ),
      $cancel,
    );
    Log::write($this->logger, sprintf(
      '[%s process] step %s of process #%d failed (%s); retry %d of %d in %d s',
      $this->config->prefix(), $step, (int) $process->get_id(), $error->getMessage(), $used + 1, $policy->attempts, $policy->backoff_seconds
    ), 'warning');
    return true;
  }

  // ─────────────────────────────────────────────────────────────────────────
  // Step execution
  // ─────────────────────────────────────────────────────────────────────────

  /**
   * Execute a single step method.
   *
   * Supports three signatures:
   * - step(): Result - no params
   * - step($payload): Result - receives payload
   * - step($payload, $event): Result - receives payload + event (post-await)
   */
  private function execute_step(LongProcess $process, ReflectionMethod $step): mixed {
    $params = $step->getParameters();
    $param_count = count($params);

    if ($param_count === 0) {
      return $step->invoke($process);
    }

    if ($param_count === 1) {
      return $step->invoke($process, $process->payload());
    }

    // 2+ params: pass payload and the mechanism's resume argument
    return $step->invoke($process, $process->payload(), $this->resume_argument);
  }

  /**
   * Dispatch commands from a Result (fire-and-forget side effects), each
   * with its deterministic step command id.
   */
  private function dispatch_commands(Result $result, LongProcess $process, string $step, bool $compensation): void {
    // No arming loop (0.3): these sends run inside the wake bracket's
    // trajectory scope — the act bracket reads the ambient cause, so every
    // command parents on the saga by scope semantics.
    $ordinal = 0;
    foreach ($result->commands as $command) {
      $id = DeterministicCommandId::for_step($this->config->prefix(), (int) $process->get_id(), $step, $ordinal++, $compensation);
      DeterministicCommandId::within($id, static fn () => $command->send());
    }
  }

  /**
   * F2: persist the suspension (await + timeout intent, one transaction),
   * then dispatch the step's commands. If a command fails, the caller
   * compensates, unless a fact delivered during the dispatch already moved
   * the process on: this copy is then stale and must not be written over
   * the newer state (ConcurrentProcessModification, not a business failure).
   */
  private function suspend_then_dispatch(LongProcess $process, Result $result, string $step, bool $compensation): bool {
    $mechanism = $result->await;

    if (!$compensation && $mechanism instanceof AwaitAll && $mechanism->expected() === []) {
      // A dynamic key set that came out empty: nothing to wait for. Dispatch
      // as a plain step (fenced) and carry on with the empty gather.
      $this->fence($process);
      $this->dispatch_commands($result, $process, $step, $compensation);
      $process->record_checkpoint($result->checkpoint);
      $process->advance_step();
      $process->advance(status: 'running', payload: $result->payload);
      $this->take_resume($mechanism->resume_argument(null), ResumeSource::of_mechanism($mechanism, null));
      $this->stamp_resume($process);
      $this->persist($process);
      return true;
    }

    $this->suspend_for_event($process, $result, !$compensation);

    $id = (int) $process->get_id();
    $suspended_version = $this->versions[$id] ?? null;
    try {
      $this->dispatch_commands($result, $process, $step, $compensation);
    } catch (Throwable $e) {
      if ($suspended_version !== null && ($this->store()->version_of($id) ?? $suspended_version) !== $suspended_version) {
        throw new ConcurrentProcessModification(
          "Process #$id moved on while its step's commands dispatched; the failed dispatch does not compensate over the newer state: " . $e->getMessage(),
          0,
          $e
        );
      }
      throw $e;
    }

    if ($compensation || !$process instanceof IPrecheckAwait) {
      return false;
    }
    return $this->precheck($process, $mechanism, $suspended_version);
  }

  /**
   * Register-then-check (D3): the await, its alarm and the checkpoint have
   * committed and the step's commands have dispatched; if the process is
   * still exactly as suspended (no fact moved it on during the dispatch),
   * ask the process whether the awaited state already exists, and resume in
   * place when it does.
   */
  private function precheck(LongProcess&IPrecheckAwait $process, IAwaitMechanism $mechanism, ?int $suspended_version): bool {
    $id = (int) $process->get_id();
    if ($suspended_version === null || $this->store()->version_of($id) !== $suspended_version) {
      return false; // a fact delivered during the dispatch already took the await
    }

    $hit = $process->already_satisfied($mechanism);
    if ($hit === null) {
      return false;
    }

    $suspended_at = $process->current_step_index();
    $alarm = $this->has_alarm($mechanism) ? WakeupIntent::timeout_key($id, $suspended_at) : null;
    $process->advance_step();
    $process->advance(status: 'running', payload: $process->payload());
    if ($hit->use_mechanism_argument) {
      $this->take_resume($mechanism->resume_argument(null), ResumeSource::of_mechanism($mechanism, null));
    } else {
      $this->take_resume($hit->resume_argument, ResumeSource::of_value($hit->resume_argument));
    }
    $this->stamp_resume($process);
    $this->persist($process, null, $alarm);
    return true;
  }

  /**
   * Suspend process waiting for an integration event; an alarm becomes a
   * durable Timeout intent in the same state change, due at the absolute
   * instant fixed here (D7: the mechanism's deadline, else now + its
   * timeout), and a forward step's checkpoint commits with it (D3).
   */
  private function suspend_for_event(LongProcess $process, Result $result, bool $forward = true): void {
    $mechanism = $result->await;
    $event_class = $mechanism->event_class();

    if ($event_class !== '') {
      foreach ($this->awaited_classes($mechanism) as $class) {
        if (!$this->awaits_are_subscribed($class)) {
          throw new AwaitedEventNotRegistered($class, get_class($process));
        }
      }
    }

    if ($forward) {
      $process->record_checkpoint($result->checkpoint);
    }
    $process->set_resume_source(null); // a new await: the last resume is spent

    $process->advance(
      status: 'suspended',
      payload: $result->payload,
      waiting_for: $event_class === '' ? null : $event_class,
      await_mechanism: $mechanism,
    );

    $due = null;
    if ($mechanism instanceof IHasDeadline && $mechanism->deadline() !== null) {
      $due = $mechanism->deadline();
    } elseif ($mechanism->timeout_seconds() > 0) {
      $due = $this->clock()->now()->modify('+' . $mechanism->timeout_seconds() . ' seconds');
    }
    $process->set_await_deadline($due);

    $intent = $due !== null
      ? WakeupIntent::timeout($this->config->prefix(), (int) $process->get_id(), $process->current_step_index(), $due)
      : null;

    $this->persist($process, $intent);
  }

  /** @return list<string> every fact class the await can be woken by */
  private function awaited_classes(IAwaitMechanism $mechanism): array {
    if (!$mechanism instanceof IRoutedAwait) {
      return [$mechanism->event_class()];
    }
    $classes = array_map(static fn (AwaitRoute $r) => $r->event_class, $mechanism->routes());
    return $classes === [] ? [$mechanism->event_class()] : array_values(array_unique($classes));
  }

  /**
   * Schedule the process to continue later: status `scheduled` plus a
   * durable Continue intent due now, in one state change. Compensation
   * continuations carry a discriminator, because the step index does not
   * move while compensating.
   */
  private function schedule_continuation(LongProcess $process, ?string $discriminator = null): void {
    // An #[Async] post-await step runs in the continuation: it keeps its argument.
    if (!$process->is_compensating() && !$this->keep_resume_for_rerun($process)) {
      Log::write($this->logger, sprintf(
        '[%s process] process #%d: the argument of step %s cannot be persisted for its continuation; the step runs without it',
        $this->config->prefix(), (int) $process->get_id(), (string) $process->current_step_name()
      ), 'error');
    }
    $process->advance(status: 'scheduled', payload: $process->payload());

    $this->persist($process, WakeupIntent::continuation(
      $this->config->prefix(),
      (int) $process->get_id(),
      $process->current_step_index(),
      $this->clock()->now(),
      $discriminator,
    ));
  }

  /**
   * Is someone resuming processes on this fact? This runner's own
   * register_event(), or a SubscriptionRegistrar `resume:<class>` subscriber
   * in the same registry.
   */
  private function awaits_are_subscribed(string $event_class): bool {
    if (isset($this->registered_events[$event_class])) {
      return true;
    }
    $registry = $this->subscriptions ?? HostDefaults::get(ISubscriptionRegistry::class);
    if ($registry === null) {
      return false;
    }
    foreach ($registry->for($event_class) as $subscriber) {
      if ($subscriber->id === 'resume:' . $event_class) {
        return true;
      }
    }
    return false;
  }

  // ─────────────────────────────────────────────────────────────────────────
  // Port resolution (R2: explicit argument, else HostDefaults, else fail loudly)
  // ─────────────────────────────────────────────────────────────────────────

  private function store(): IProcessStore {
    return $this->resolved_store ??= $this->store
      ?? HostDefaults::for(IProcessStore::class, $this->config, $this->repository)
      ?? throw new \TangibleDDD\IncorrectUsage(
        'ProcessRunner has no ' . IProcessStore::class . ': pass one, or run on a host that provides one '
        . '(ddd-wp adapts the IProcessRepository at init).'
      );
  }

  private function lock(): IProcessLock {
    if ($this->resolved_lock === null) {
      $lock = $this->lock ?? HostDefaults::get(IProcessLock::class) ?? throw new \TangibleDDD\IncorrectUsage(
        'ProcessRunner has no ' . IProcessLock::class . ': pass one, or run on a host that provides one.'
      );
      $this->resolved_lock = $lock instanceof ReentrantProcessLock ? $lock : new ReentrantProcessLock($lock);
    }
    return $this->resolved_lock;
  }

  private function wakeups(): IWakeupScheduler {
    return $this->resolved_wakeups ??= $this->wakeups
      ?? HostDefaults::for(IWakeupScheduler::class, $this->config)
      ?? throw new \TangibleDDD\IncorrectUsage(
        'ProcessRunner has no ' . IWakeupScheduler::class . ' for timeouts and continuations: pass one, or run on a host that provides one.'
      );
  }

  private function subscriptions(): ISubscriptionRegistry {
    return $this->resolved_subscriptions ??= $this->subscriptions
      ?? HostDefaults::get(ISubscriptionRegistry::class)
      ?? throw new \TangibleDDD\IncorrectUsage(
        'ProcessRunner has no ' . ISubscriptionRegistry::class . ' to register resumes and ignitions in: pass one, or run on a host that provides one.'
      );
  }

  private function boundary(): ?ITransactionBoundary {
    if (!$this->boundary_resolved) {
      $this->resolved_boundary = $this->boundary ?? HostDefaults::get(ITransactionBoundary::class);
      $this->boundary_resolved = true;
    }
    return $this->resolved_boundary;
  }

  private function clock(): IClock {
    return $this->resolved_clock ??= $this->clock ?? HostDefaults::get(IClock::class) ?? new SystemClock();
  }

  /** The constructor's mode, else a host-wide HostDefaults::provide(StartMode::class, StartMode::X), else InBand. */
  private function start_mode(): StartMode {
    if ($this->start_mode !== null) {
      return $this->start_mode;
    }
    $host = HostDefaults::get(StartMode::class);
    return $host instanceof StartMode ? $host : StartMode::InBand;
  }

  // ─────────────────────────────────────────────────────────────────────────
  // Reflection helpers
  // ─────────────────────────────────────────────────────────────────────────

  /**
   * Create ProcessSteps VO from reflection.
   */
  private function create_process_steps(LongProcess $process): ProcessSteps {
    $step_methods = $this->reflect_steps($process);
    $compensations = $this->reflect_compensations(get_class($process));

    return ProcessSteps::from_reflection($step_methods, $compensations);
  }

  /**
   * Reflect step methods from a process class.
   *
   * Steps are protected methods that return Result, excluding compensation methods.
   *
   * @return ReflectionMethod[]
   */
  private function reflect_steps(LongProcess $process): array {
    $reflection = new ReflectionClass($process);
    $methods = [];

    $compensations = $this->reflect_compensations($reflection->getName());

    foreach ($reflection->getMethods(ReflectionMethod::IS_PROTECTED) as $method) {
      // Skip methods from base class
      if ($method->getDeclaringClass()->getName() === LongProcess::class) {
        continue;
      }

      // Skip compensation methods
      if (in_array($method->getName(), $compensations, true)) {
        continue;
      }

      // Must return Result
      $return_type = $method->getReturnType();
      if ($return_type === null || $return_type->getName() !== Result::class) {
        continue;
      }

      $methods[] = $method;
    }

    // Sort by line number (declaration order)
    usort($methods, fn($a, $b) => $a->getStartLine() <=> $b->getStartLine());

    return $methods;
  }

  /**
   * Build compensation map: forward step name => compensation method name.
   *
   * @return array<string, string>
   */
  private function reflect_compensations(string $process_class): array {
    $reflection = new ReflectionClass($process_class);
    $map = [];

    foreach ($reflection->getMethods(ReflectionMethod::IS_PROTECTED) as $method) {
      if ($method->getDeclaringClass()->getName() === LongProcess::class) {
        continue;
      }

      $attrs = $method->getAttributes(Compensates::class);
      if (empty($attrs)) {
        continue;
      }

      /** @var Compensates $attr */
      $attr = $attrs[0]->newInstance();

      $return_type = $method->getReturnType();
      if ($return_type === null || $return_type->getName() !== Result::class) {
        throw new \RuntimeException(
          "Compensation method {$process_class}::{$method->getName()} must return Result"
        );
      }

      $map[$attr->step] = $method->getName();
    }

    return $map;
  }

  /**
   * Check if a method has the #[Async] attribute.
   */
  private function has_async_attribute(ReflectionMethod $method): bool {
    return !empty($method->getAttributes(Async::class));
  }

}
