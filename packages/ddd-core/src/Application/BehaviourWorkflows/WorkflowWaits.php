<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

use Psr\Log\LoggerInterface;
use TangibleDDD\Application\Correlation\Correlation;
use TangibleDDD\Application\Correlation\TraceContext;
use TangibleDDD\Application\Process\AwaitAlarm;
use TangibleDDD\Application\Process\Awaits;
use TangibleDDD\Application\Process\ResumeSource;
use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\Events\IIntegrationEvent;
use TangibleDDD\Domain\Shared\Uuid;
use TangibleDDD\IncorrectUsage;
use TangibleDDD\Infra\Consumers\IntegrationHookName;
use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\Runtime\Delivery\ISubscriptionRegistry;
use TangibleDDD\Runtime\Delivery\Subscriber;
use TangibleDDD\Runtime\HostDefaults;
use TangibleDDD\Runtime\IClock;
use TangibleDDD\Runtime\ITransactionBoundary;
use TangibleDDD\Runtime\Process\AwaitRoute;
use TangibleDDD\Runtime\Scheduling\ICarriesFacts;
use TangibleDDD\Runtime\Scheduling\IWakeupScheduler;
use TangibleDDD\Runtime\Scheduling\WakeKind;
use TangibleDDD\Runtime\Scheduling\WakeupIntent;
use TangibleDDD\Runtime\Support\Log;
use TangibleDDD\Runtime\SystemClock;

/**
 * The waits of one consumer's parked workflow runs: opening them, noticing the
 * events they wait for, and waking the runs.
 *
 * Every wake is a durable intent, so it survives the process that asked for
 * it. Three kinds, told apart by their key:
 *
 *   wait:{wait id}:look              once, right after opening: finds a change
 *                                    made before the wait existed
 *   wait:{wait id}:event:{event id}  an awaited event arrived
 *   wait:{wait id}:due               the time is up
 *
 * They are `continue` intents without a process id. A kind of their own would
 * make an older copy of the framework fail while it reads a batch of intents,
 * and stop waking long processes too.
 *
 * No wake decides anything. It has the consumer's command run the handler,
 * which asks the waiting phase (WorkflowHandler).
 */
final class WorkflowWaits {

  /** Every wake's key starts with it, and no other intent's does. */
  public const KEY_PREFIX = 'wait:';

  public function __construct(
    private readonly string $consumer,
    private readonly IWorkflowWaitStore $store,
    private readonly IWakeupScheduler $scheduler,
    private readonly ITransactionBoundary $boundary,
    private readonly ?IClock $clock = null,
    private readonly ?LoggerInterface $logger = null,
    /** Where register() subscribed, on a host that has to be asked whether it did. */
    private readonly ?ISubscriptionRegistry $subscriptions = null,
  ) {}

  /** The host's waits for this consumer, or null when it has nowhere to keep them. */
  public static function of_host(IDDDConfig $config): ?self {
    $store = HostDefaults::for(IWorkflowWaitStore::class, $config);
    $scheduler = HostDefaults::for(IWakeupScheduler::class, $config);
    $boundary = HostDefaults::for(ITransactionBoundary::class, $config);
    if( $store === null || $scheduler === null || $boundary === null ) {
      return null;
    }
    return new self($config->prefix(), $store, $scheduler, $boundary, subscriptions: HostDefaults::get(ISubscriptionRegistry::class));
  }

  /** @return list<class-string<IIntegrationEvent>> what #[Awaits] on the handler, or on a class it extends, names */
  public static function events_of(string $handler): array {
    $events = [];
    for( $class = new \ReflectionClass($handler); $class; $class = $class->getParentClass() ) {
      foreach( $class->getAttributes(Awaits::class) as $attribute ) {
        $events[] = ltrim($attribute->newInstance()->event_class, '\\');
      }
    }
    return array_values(array_unique($events));
  }

  // ── Events ───────────────────────────────────────────────────────────────

  /**
   * One subscriber per awaited event class, whatever the number of handlers
   * that wait for it.
   *
   * @param class-string<IWakesByCommand> ...$handlers
   */
  public function register(ISubscriptionRegistry $registry, string ...$handlers): void {
    foreach( array_unique(array_merge([], ...array_map(self::events_of(...), $handlers))) as $event ) {
      if( !is_a($event, IIntegrationEvent::class, true) ) {
        throw new IncorrectUsage("#[Awaits($event)]: $event must implement IIntegrationEvent");
      }
      $registry->add(new Subscriber(
        self::subscriber_id($this->consumer, $event),
        Subscriber::RESUME,
        $event,
        function(IIntegrationEvent $arrived, string $event_id = ''): void {
          $this->notice($arrived, $event_id);
        },
      ));
    }
  }

  public static function subscriber_id(string $consumer, string $event_class): string {
    return $consumer . '/workflow-wait@' . $event_class;
  }

  /**
   * An event arrived: schedule a wake for every wait it matches. It runs no
   * consumer code, so one run cannot get in the way of another.
   *
   * @return int how many runs will be asked
   */
  public function notice(IIntegrationEvent $event, string $event_id = ''): int {
    $waits = array_filter(
      $this->store->awaiting(self::classes_of($event), AwaitRoute::key_of($event)),
      static fn(WorkflowWait $wait) => $wait->accepts($event)
    );
    if( $waits === [] ) {
      return 0;
    }
    $event_id = $event_id ?: (Correlation::current_fact()?->event_id ?: bin2hex(random_bytes(16)));
    $fact = ResumeSource::fact($event, $event_id);
    if( $fact === null ) {
      Log::write($this->logger, sprintf('[ddd-workflow] %s cannot be stored with a wake; the waiting runs are asked without it', $event::class), 'warning');
    }
    $this->atomically(function() use ($waits, $event_id, $fact): void {
      foreach( $waits as $wait ) {
        $this->schedule($wait->id, "event:$event_id", $this->now(), $fact);
      }
    });
    return count($waits);
  }

  /**
   * Does any run wait for this event under this key? One lookup, for a
   * publisher that would otherwise announce a whole import.
   *
   * Ask after the change is committed. A wait that opens later finds the
   * change with its look; asked before, a wait can open and look in between.
   */
  public function is_awaited(string $event_class, ?string $await_key): bool {
    return $this->store->awaiting([$event_class], $await_key) !== [];
  }

  // ── Wakes ────────────────────────────────────────────────────────────────

  public static function is_wake(WakeupIntent $intent): bool {
    return $intent->process_id === null && str_starts_with($intent->key, self::KEY_PREFIX);
  }

  /**
   * Run one due wake.
   *
   * @throws WakeNotAnswered when it failed and may always be tried again
   * @throws RunInterrupted when it failed behind the wait and may not
   */
  public function wake(WakeupIntent $intent): void {
    if( !self::is_wake($intent) || !preg_match('/^wait:([0-9a-f]{32}):(due|look|event:.+)$/', $intent->key, $key) ) {
      throw new IncorrectUsage("{$intent->key} is not the wake of a workflow wait");
    }
    [, $id, $reason] = $key;
    $wait = $this->store->find($id);
    if( $wait === null || !self::is_for($wait, $intent->key) ) {
      return; // late or repeated: that wait is over
    }

    $wake = new WorkflowWake(
      $wait->workflow_id, $id, $intent->key, $reason === 'due',
      $intent->fact === null ? null : ResumeSource::event($intent->fact),
    );
    try {
      $this->send($wait, $wake, $intent);
      if( !$wake->is_answered() ) {
        throw new \RuntimeException("{$wait->handler}'s command returned without reaching workflow #{$wait->workflow_id}: get_workflows() has to return the run the wake names");
      }
    } catch( \Throwable $e ) {
      $this->failed($wake, $e);
      return;
    }
    // Only the try that ran the run on: another worker with the same wake may still be behind the wait.
    if( $wake->went_on() && $this->store->find($id)?->settled_by === $intent->key ) {
      $this->store->delete($id); // the run went on; nothing is left to pick up
    }
  }

  /**
   * An operator re-armed this wake: if its run was interrupted, it may go on
   * once more. Called by whatever re-arms an intent, in the same transaction.
   * Another wake of the same wait, or any other key, changes nothing.
   */
  public static function rearm(IWorkflowWaitStore $store, string $wake_key): void {
    if( preg_match('/^wait:([0-9a-f]{32}):/', $wake_key, $key) && $store->find($key[1])?->settled_by === $wake_key ) {
      $store->move($key[1], WaitState::Interrupted, WaitState::Rearmed);
    }
  }

  /** An open wait is any wake's; a finished one only the wake's that finished it. */
  private static function is_for(WorkflowWait $wait, string $wake_key): bool {
    return $wait->state === WaitState::Open || $wait->settled_by === $wake_key;
  }

  private function send(WorkflowWait $wait, WorkflowWake $wake, WakeupIntent $intent): void {
    if( !is_subclass_of($wait->handler, IWakesByCommand::class) ) {
      throw new IncorrectUsage("Workflow #{$wait->workflow_id} waits for {$wait->handler}, which no longer exists or does not implement IWakesByCommand");
    }
    $command = $wait->handler::wake_command($wake);
    if( $command->workflow_wake() !== $wake ) {
      throw new IncorrectUsage("{$wait->handler}::wake_command() must return a command that carries the wake it was given");
    }
    // The run's own story. The event, when there is one, is what caused this.
    $trace = new TraceContext($wait->correlation_id ?? Uuid::v4());
    $event_id = (string) ($intent->fact['event_id'] ?? '');
    Correlation::within(
      $event_id === '' ? $trace : $trace->for_fact($event_id, $intent->fact['class'] ?? null),
      static fn() => $command->send()
    );
  }

  /**
   * A try that did not run the run on has changed nothing, so it may be
   * repeated. One that did may have done anything.
   *
   * The wait can be open again behind such a try: a command that is one
   * transaction takes the end of the wait back when it fails. The run then
   * waits as before, but what the phases did outside the database stays done.
   */
  private function failed(WorkflowWake $wake, \Throwable $e): void {
    $wait = $this->store->find($wake->wait_id);
    if( $wait === null || !self::is_for($wait, $wake->key) ) {
      // The wait is over without this wake: its run is another dispatch's now.
      Log::write($this->logger, "[ddd-workflow] {$wake->key} failed after its wait was over: {$e->getMessage()}", 'warning');
      return;
    }
    if( !$wake->went_on() && !$e instanceof RunInterrupted ) {
      throw new WakeNotAnswered("The wake of workflow #{$wait->workflow_id} failed: {$e->getMessage()}", 0, $e);
    }
    $this->store->move($wait->id, WaitState::Settled, WaitState::Interrupted);
    throw $e instanceof RunInterrupted ? $e : new RunInterrupted(
      "Workflow #{$wait->workflow_id} went on after its wait and stopped: {$e->getMessage()}", 0, $e
    );
  }

  // ── The runner's side ────────────────────────────────────────────────────

  /**
   * Can the events this handler waits for reach it here? Asked before a saga
   * starts, so that a missing tag shows at once and not as a run nothing ever
   * wakes.
   *
   * An event that no active plugin publishes does not count: register() has
   * nothing to subscribe to, and the saga may not even wait for that one.
   *
   * @param class-string<IWakesByCommand> $handler
   * @throws IncorrectUsage
   */
  public function assert_registered(string $handler): void {
    $events = self::events_of($handler);
    if( $events !== [] && !$this->scheduler instanceof ICarriesFacts ) {
      throw new IncorrectUsage(sprintf('A workflow cannot wait for an event here: %s does not store events with a wakeup', $this->scheduler::class));
    }
    foreach( $events as $event ) {
      if( $this->hears($event) || (!interface_exists($event) && IntegrationHookName::resolve($event) === null) ) {
        continue;
      }
      throw new IncorrectUsage(sprintf(
        'Nothing listens for %s on behalf of %s, so it would never wake a run. Tag the handler %s; on WordPress name the class that is published, not an interface',
        $event, $handler, WaitingWorkflowCatalog::TAG
      ));
    }
  }

  /**
   * Can this wait end? With a time limit it does in any case.
   *
   * @param list<class-string<IIntegrationEvent>> $events what it waits for
   * @throws IncorrectUsage
   */
  public function assert_can_end(array $events, WaitLimit $limit): void {
    if( $limit->seconds === null && array_filter($events, $this->hears(...)) === [] ) {
      throw new IncorrectUsage(sprintf(
        'A wait without a time limit would never end: nothing listens for %s. Is the plugin that publishes it active?',
        implode(' or ', $events)
      ));
    }
  }

  private function hears(string $event): bool {
    return $this->subscriptions === null // subscribed when the container was compiled
      || in_array(self::subscriber_id($this->consumer, $event), array_column($this->subscriptions->for($event), 'id'), true);
  }

  public function find(string $id): ?WorkflowWait {
    return $this->store->find($id);
  }

  public function open_wait_of(int $workflow_id): ?WorkflowWait {
    return $this->store->open_wait_of($workflow_id);
  }

  /** An ordinary dispatch runs this run now; what earlier wakes left behind is no longer theirs to pick up. */
  public function forget_finished(int $workflow_id): void {
    $this->store->forget_finished($workflow_id);
  }

  /**
   * Park the run: $save stores the run and its item in the same transaction.
   *
   * @param class-string<IWakesByCommand> $handler
   */
  public function open(string $handler, BehaviourWorkflow $run, Result $answer, callable $save): WorkflowWait {
    $on = $answer->on ?? throw new IncorrectUsage('Only Result::await() opens a wait');
    $now = $this->now();
    $seconds = $on instanceof AwaitAlarm ? $on->seconds : $answer->limit?->seconds;
    $due = ($on instanceof AwaitAlarm ? $on->deadline() : null) ?? ($seconds === null ? null : $now->modify("+$seconds seconds"));

    $wait = new WorkflowWait(
      bin2hex(random_bytes(16)), (int) $run->get_id(), $handler, $run->get_current_idx(), $run->get_current_phase(),
      $on, $on instanceof AwaitAlarm || $answer->limit?->goes_on === true, $due, $now, Correlation::peek()?->correlation_id,
    );
    $this->atomically(function() use ($wait, $save): void {
      $save();
      $this->store->open($wait);
      if( $wait->due_at !== null ) {
        $this->schedule($wait->id, 'due', $wait->due_at);
      }
      if( !$wait->on instanceof AwaitAlarm ) {
        $this->schedule($wait->id, 'look', $wait->opened_at);
      }
    });
    return $wait;
  }

  /**
   * End the wait for this wake, with whatever $save stores.
   *
   * @return bool false when another wake ended it first; then $save did not run
   */
  public function settle(WorkflowWait $wait, WorkflowWake $wake, callable $save): bool {
    return $this->atomically(function() use ($wait, $wake, $save): bool {
      if( !$this->store->settle($wait->id, $wake->key) ) {
        return false;
      }
      $save();
      $this->cancel_limit($wait, $wake);
      return true;
    });
  }

  /**
   * The operator's decision is used: this try runs the run on.
   *
   * @return bool false when another try of the same wake was first
   */
  public function take_up(WorkflowWait $wait): bool {
    return $this->store->move($wait->id, WaitState::Rearmed, WaitState::Settled);
  }

  /**
   * Drop a wait whose run has ended or stands elsewhere, or ends now ($save).
   * It passes the same gate as settle(): a wait that another wake ended in the
   * meantime, and the run behind it, are not this wake's to touch.
   */
  public function discard(WorkflowWait $wait, WorkflowWake $wake, ?callable $save = null): void {
    $this->atomically(function() use ($wait, $wake, $save): void {
      if( !$this->store->settle($wait->id, $wake->key) ) {
        return;
      }
      $this->store->delete($wait->id);
      if( $save !== null ) {
        $save();
      }
      $this->cancel_limit($wait, $wake);
    });
  }

  private function cancel_limit(WorkflowWait $wait, WorkflowWake $wake): void {
    if( $wait->due_at !== null && !$wake->at_limit ) {
      $this->scheduler->cancel(self::KEY_PREFIX . $wait->id . ':due');
    }
  }

  /** @param array{class: string, payload: array<string, mixed>, event_id: string}|null $fact */
  private function schedule(string $wait_id, string $reason, \DateTimeImmutable $due, ?array $fact = null): void {
    $this->scheduler->schedule(new WakeupIntent(WakeKind::Continue, $this->consumer, null, null, null, $due, self::KEY_PREFIX . "$wait_id:$reason", $fact));
  }

  /** @return list<class-string> the event's class, and every parent and interface of it that is an integration event */
  private static function classes_of(IIntegrationEvent $event): array {
    $ancestors = [...array_values(class_parents($event) ?: []), ...array_values(class_implements($event) ?: [])];
    return [$event::class, ...array_values(array_filter($ancestors, static fn(string $class) => is_a($class, IIntegrationEvent::class, true)))];
  }

  /**
   * @template T
   * @param callable(): T $work
   * @return T
   */
  private function atomically(callable $work): mixed {
    return $this->boundary->is_active() ? $work() : $this->boundary->run($work);
  }

  private function now(): \DateTimeImmutable {
    return ($this->clock ?? HostDefaults::get(IClock::class) ?? new SystemClock())->now();
  }
}
