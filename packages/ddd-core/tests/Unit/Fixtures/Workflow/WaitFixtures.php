<?php

declare(strict_types=1);

namespace TangibleDDD\Core\Tests\Unit\Fixtures\Workflow;

use TangibleDDD\Application\BehaviourWorkflows\AttributedWorkflowHandler;
use TangibleDDD\Application\BehaviourWorkflows\Behaviour;
use TangibleDDD\Application\BehaviourWorkflows\Honours;
use TangibleDDD\Application\BehaviourWorkflows\ICarriesWorkflowWake;
use TangibleDDD\Application\BehaviourWorkflows\IWakesByCommand;
use TangibleDDD\Application\BehaviourWorkflows\IWorkflowWaitStore;
use TangibleDDD\Application\BehaviourWorkflows\Result;
use TangibleDDD\Application\BehaviourWorkflows\RunInterrupted;
use TangibleDDD\Application\BehaviourWorkflows\Saga;
use TangibleDDD\Application\BehaviourWorkflows\WaitLimit;
use TangibleDDD\Application\BehaviourWorkflows\WakeNotAnswered;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowWaits;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowWake;
use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Application\Correlation\Correlation;
use TangibleDDD\Application\Correlation\TraceContext;
use TangibleDDD\Application\Process\AwaitAlarm;
use TangibleDDD\Application\Process\AwaitAny;
use TangibleDDD\Application\Process\AwaitEvent;
use TangibleDDD\Application\Process\Awaits;
use TangibleDDD\Core\Tests\Unit\Fixtures\AcmeConfig;
use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\Events\IAwaitKeyed;
use TangibleDDD\Domain\Events\IIntegrationEvent;
use TangibleDDD\Domain\Events\IntegrationEvent;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItem;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemList;
use TangibleDDD\Runtime\FrozenClock;
use TangibleDDD\Runtime\HostDefaults;
use TangibleDDD\Runtime\IClock;
use TangibleDDD\Runtime\ITransactionBoundary;
use TangibleDDD\Runtime\Scheduling\IWakeupScheduler;
use TangibleDDD\Runtime\Scheduling\WakeupIntent;
use TangibleDDD\Testing\InMemoryParkingScheduler;
use TangibleDDD\Testing\InMemoryTransactionBoundary;
use TangibleDDD\Testing\InMemoryWorkflowWaitStore;

/** An ordinary behaviour that returns the short Result; item 'skip' is skipped and item 'wait' tries to wait. */
#[Honours(NoticeVocabulary::class)]
final class BriefReporting extends AttributedWorkflowHandler {
  use ReportingSteps;

  #[Behaviour]
  protected function notice(NoticeConfig $config, WorkItem $item): Result {
    $this->journal->add('notice:' . $item->item_key);
    return match($item->item_key) {
      'skip' => Result::skipped('nobody to tell'),
      'wait' => Result::await(AwaitAlarm::after(60)),
      default => in_array($item->item_key, $this->failing, true) ? Result::failed('mail server down') : Result::completed('sent'),
    };
  }
}

/** A learner's profile field changed. It names the learner and the field, never the value. */
final class FieldChanged extends IntegrationEvent implements IAwaitKeyed {

  public function __construct(
    public readonly int $learner_id = 5,
    public readonly string $field = 'email',
  ) {}

  public function await_key(): ?string {
    return self::key($this->learner_id);
  }

  public static function key(int $learner_id): string {
    return "learner:$learner_id";
  }

  protected static function prefix(): string {
    return 'acme';
  }
}

/** A report was sent, the first time or again. The first one starts the run that may wait for the next. */
final class ReportSent extends IntegrationEvent {

  public function __construct(public readonly int $request_id = 1) {}

  protected static function prefix(): string {
    return 'acme';
  }
}

/** The consumer's command. A null wake is any ordinary dispatch of the run. */
final class ContinueReport implements ICommand, ICarriesWorkflowWake {

  public function __construct(
    public readonly int $workflow_id,
    public readonly ?WorkflowWake $wake = null,
  ) {}

  public function workflow_wake(): ?WorkflowWake {
    return $this->wake;
  }

  public function send(): mixed {
    return WaitBench::$current->dispatch($this);
  }
}

/**
 * Cred's reporting handler, reduced: retry waits for a timer, a correction
 * waits until the learner's data differs from what the rejected report held.
 * No phase looks at $previous.
 */
#[Awaits(FieldChanged::class)]
#[Awaits(ReportSent::class)]
#[Honours(ReportingVocabulary::class)]
class WaitingReporting extends AttributedWorkflowHandler implements IWakesByCommand {
  use ReportingSteps {
    generate_work_items as private one_item;
  }

  public WaitBench $bench;

  protected function generate_work_items(BehaviourWorkflow $workflow, BaseBehaviourConfig $config): WorkItemList {
    if($workflow->get_current_phase() === 3) {
      $this->bench->run_hook('generating');
    }
    return $this->one_item($workflow, $config);
  }

  public static function wake_command(WorkflowWake $wake): ICommand&ICarriesWorkflowWake {
    return new ContinueReport($wake->workflow_id, $wake);
  }

  #[Behaviour]
  protected function notice(NoticeConfig $config, WorkItem $item): BehaviourExecutionResult {
    return $this->send_notice($config, $item);
  }

  #[Behaviour]
  protected function retry(ResendConfig $config, WorkItem $item): Saga {
    return Saga::sequence(
      Saga::wait(fn() => $this->bench->has_newer($this->request()) ? Result::cancelled('superseded') : Result::await(AwaitAlarm::after($config->delay))),
      fn() => $this->send_again(),
    );
  }

  #[Behaviour]
  protected function correct(CorrectionConfig $config, WorkItem $item): Saga {
    return Saga::sequence(
      fn() => $this->ask($config, $item),
      Saga::wait(fn(?IIntegrationEvent $event) => $this->corrected_yet($event)),
      fn() => $this->send_again(),
      fn() => $this->tell($config, $item),
    );
  }

  private function corrected_yet(?IIntegrationEvent $event): Result {
    $this->bench->asked($event);
    if($this->bench->has_newer($this->request())) {
      return Result::cancelled('superseded');
    }
    $sent = $this->bench->sent[$this->request()];
    if($sent === null ? $event instanceof FieldChanged : $sent !== $this->bench->email) {
      return Result::completed('corrected');
    }
    return Result::await(
      AwaitAny::of(
        AwaitEvent::keyed(FieldChanged::class, FieldChanged::key($this->bench->learner_of($this->request()))),
        new AwaitEvent(ReportSent::class, ['request_id' => $this->request()]),
      ),
      $this->bench->limit,
    );
  }

  private function send_again(): Result {
    $this->journal->add("send({$this->bench->email})");
    $this->bench->run_hook('sending');
    return Result::completed();
  }

  private function request(): int {
    return $this->current_workflow->get_ref_id();
  }
}

/** Everything around the handler: the world it looks at, a host with durable stores, and a worker that runs due wakes. */
final class WaitBench {

  public static ?self $current = null;

  public string $email = 'wrong';

  /** @var array<int, ?string> request => the email its rejected report held; null: sent before that was kept */
  public array $sent = [];

  /** @var array<int, true> */
  public array $newer = [];

  /** @var array<int, int> request => learner */
  public array $learners = [];

  public WaitLimit $limit;

  /** @var list<?IIntegrationEvent> what each question to the correction phase came with */
  public array $asked = [];

  /** @var array<string, \Closure> 'dispatching', 'asking', 'generating' (phase 3's item), 'sending': runs once, then is gone */
  public array $hooks = [];

  /** @var list<array{?string, ?string}> per dispatched command: its correlation and its cause */
  public array $traces = [];

  /** @var array<string, WakeupIntent> wakes no retry can help, by key */
  public array $for_operator = [];

  /** @var class-string<WaitingReporting> */
  public string $handler = WaitingReporting::class;

  /** @var ?\Closure(ContinueReport, \Closure): mixed what a command goes through before its handler, as on a bus */
  public ?\Closure $bus = null;

  /** The consumer's get_workflows() answers nothing. */
  public bool $returns_no_run = false;

  public readonly FrozenClock $clock;
  public readonly InMemoryTransactionBoundary $boundary;
  public readonly InMemoryParkingScheduler $wakeups;
  public readonly InMemoryWorkflowWaitStore $waits;
  public readonly Journal $journal;
  public readonly JournaledRuns $runs;
  public readonly JournaledItems $items;

  public function __construct() {
    self::$current = $this;
    $this->limit = WaitLimit::none();
    $this->clock = new FrozenClock(new \DateTimeImmutable('2026-12-29T10:00:00Z'));
    $this->boundary = new InMemoryTransactionBoundary();
    $this->wakeups = new InMemoryParkingScheduler($this->boundary);
    $this->waits = new InMemoryWorkflowWaitStore();
    $this->journal = new Journal();
    $this->runs = new JournaledRuns($this->journal);
    $this->items = new JournaledItems();
    foreach([$this->wakeups, $this->waits, $this->runs, $this->items] as $store) {
      $this->boundary->enlist($store);
    }
    HostDefaults::provide(IClock::class, $this->clock);
    HostDefaults::provide(ITransactionBoundary::class, $this->boundary);
    HostDefaults::provide(IWakeupScheduler::class, $this->wakeups);
    HostDefaults::provide(IWorkflowWaitStore::class, $this->waits);
  }

  public function service(): WorkflowWaits {
    return WorkflowWaits::of_host(new AcmeConfig());
  }

  public function fresh(): WaitingReporting {
    $handler = new ($this->handler)($this->runs, $this->items, new AcmeConfig());
    $handler->journal = $this->journal;
    $handler->bench = $this;
    return $handler;
  }

  /** A report was rejected: its run starts. Returns the run's id. */
  public function start(BaseBehaviourConfig ...$configs): int {
    $request = count($this->runs->rows) + 1;
    $this->sent += [$request => $this->email];
    $id = $this->runs->seed(new BehaviourWorkflow(null, $request, 'request', $configs));
    Correlation::within(new TraceContext("story-$id"), fn() => (new ContinueReport($id))->send());
    return $id;
  }

  public function dispatch(ContinueReport $command): mixed {
    $trace = Correlation::peek();
    $this->traces[] = [$trace?->correlation_id, $trace?->cause?->id];
    $this->run_hook('dispatching');
    $handler = $this->fresh();
    $handler->answer = $this->returns_no_run ? [] : [$this->runs->get_by_id($command->workflow_id)];
    $handle = static fn () => $handler->handle($command);
    return $this->bus === null ? $handle() : ($this->bus)($command, $handle);
  }

  /** An event is delivered. */
  public function arrives(IIntegrationEvent $event, string $event_id = 'e1'): int {
    return $this->service()->notice($event, $event_id);
  }

  /**
   * Run every wake that is due, as a worker does.
   *
   * @return list<\Throwable> what the wakes threw
   */
  public function work(): array {
    $errors = [];
    foreach($this->wakeups->claim_due($this->clock->now(), 50, 60) as $claim) {
      try {
        $this->service()->wake($claim->intent);
        $this->wakeups->complete($claim);
      } catch(WakeNotAnswered $e) {
        $errors[] = $e;
        $this->wakeups->retry_later($claim, $e->getMessage(), $this->clock->now()->modify('+2 seconds'));
      } catch(RunInterrupted $e) {
        $errors[] = $e;
        $this->for_operator[$claim->intent->key] = $claim->intent;
        $this->wakeups->complete($claim);
      }
    }
    return $errors;
  }

  /** The operator re-arms every wake on their list; the next work() runs them. */
  public function rearm(): void {
    foreach($this->for_operator as $key => $intent) {
      $this->boundary->run(function() use ($key, $intent): void {
        WorkflowWaits::rearm($this->waits, $key);
        $this->wakeups->schedule($intent);
      });
    }
    $this->for_operator = [];
  }

  public function later(int $seconds): void {
    $this->clock->advance("$seconds seconds");
  }

  /** @return list<string> pending wakes, without the wait's id */
  public function scheduled(): array {
    return array_map(static fn(WakeupIntent $i) => preg_replace('/^wait:[0-9a-f]{32}:/', '', $i->key), $this->wakeups->pending());
  }

  /** @return list<string> what the run did for the outside world */
  public function effects(): array {
    return $this->journal->only('ask', 'send', 'tell', 'notice');
  }

  /** Everything that is stored. */
  public function state(): array {
    return [$this->runs->rows, $this->items->rows, $this->waits->snapshot(), $this->wakeups->pending()];
  }

  public function run(int $id): BehaviourWorkflow {
    return $this->runs->get_by_id($id);
  }

  public function has_newer(int $request): bool {
    return isset($this->newer[$request]);
  }

  public function learner_of(int $request): int {
    return $this->learners[$request] ?? 5;
  }

  public function asked(?IIntegrationEvent $event): void {
    $this->asked[] = $event;
    $this->run_hook('asking');
  }

  public function run_hook(string $name): void {
    $hook = $this->hooks[$name] ?? null;
    unset($this->hooks[$name]);
    if($hook !== null) {
      $hook();
    }
  }
}
