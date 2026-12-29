# Declared behaviours

**Status:** CURRENT from 0.9.5.

A `WorkflowHandler` executes whatever behaviour configs a run holds. This page
shows how a handler says which ones it executes, how a test proves it has a
method for each, how a phase waits for something, and how a multi-phase
behaviour names its phases. The decision and its limits are in ADR 0024 in the
source checkout.

## Declare and execute

```php
final class Reporting {
  public const TYPES = [
    ['notification', NotificationConfig::class],
    ['retry', RetryConfig::class],
  ];
}

#[Honours(Reporting::class)]
final class ReportingHandler extends AttributedWorkflowHandler {

  #[Behaviour]
  protected function notify(NotificationConfig $config, WorkItem $item): BehaviourExecutionResult {
    // ...
  }

  #[Behaviour]
  protected function retry(RetryConfig $config, WorkItem $item, ?BehaviourExecutionResult $previous): Saga {
    return Saga::sequence(
      fn() => $this->close_attempt($config, $item),
      fn() => $this->resend($config, $item, $previous),
    );
  }

  // get_workflows(), generate_work_items() and reschedule() as in any handler.
}
```

- The first element of each pair is the stored `type`, the value the config's
  `get_behaviour_type()` returns.
- A behaviour method is protected, takes the exact config class, then
  optionally the `WorkItem`, then optionally the nullable previous result.
- A config that implements `ISagaBehaviour` returns a `Saga` with exactly
  `no_phases()` closures; any other returns a `BehaviourExecutionResult` or a
  `Result` (from 0.9.6).
- `Result` is the short form: `completed()`, `skipped($reason)`,
  `failed($reason)` or `cancelled($reason)`. The framework fills in the
  config, the phase and the time. A phase of a saga may answer either way too.
- Building the sequence must do nothing else. Only the phase the run stands
  at is called.
- A phase can wait for an event or a time: see [Wait in a saga](#wait-in-a-saga).
- A subclass keeps its parent's `#[Honours]` unless it names its own. An
  override repeats `#[Behaviour]`.

## Register and test

On Symfony the bundle discovers config types. Elsewhere, register them where
the consumer boots:

```php
$contract = BehaviourContract::compile(ReportingHandler::class);
foreach( BehaviourContract::bindings($contract) as $type => $class ) {
  BaseBehaviourConfig::register_type($type, $class);
}
```

`bindings()` takes several contracts and refuses two classes for one type
among them. It cannot see another plugin's `register_type()` call, which
silently replaces a binding; `assert_registered()` compares with the registry
as it is, and the handler does that on every run.

```php
public function test_reporting_is_complete(): void {
  $contract = BehaviourContract::compile(ReportingHandler::class); // builds no handler
  self::assertCount(2, $contract->methods);
  $contract->assert_registered(); // after the consumer has booted
}
```

Reflection cannot see everything. Also test:

- each config with populated values through `to_json()` and `from_json()`,
  including the type it writes;
- one stored run per phase, resumed by a new handler instance. Two phases in
  swapped order can pass the positional checks and do the wrong thing.

## When an item fails

This applies to every `WorkflowHandler`, declared or not.

A behaviour reports `failed` when trying again could work, and `skipped` when
it could not. A skipped item is finished and the run goes on; put the reason
in its payload.

- When every item of a step failed, or the run is already a fork, the run is
  rescheduled and its failed items run again. The others keep their result.
- When some items of a batch failed and others did not, the failed ones move
  to a child run and start over there. A child never forks.
- An item runs at most `$max_retries` times in one phase, 3 by default and
  counting the first run. The count is the item's `attempts`; reporting
  `waiting` adds nothing to it. A fork starts it again. After that the item
  stays `failed` and so does its run.

A retry repeats the whole behaviour for that item, including any part that
worked the first time. Its first command keeps its id, so a handler that
recognises command ids does not repeat that one. If an item cannot be repeated
safely, declare `public static int $max_retries = 0;` in that handler: a step
whose items all failed then fails the run at once. A partial failure still
forks, and the child runs each failed item once more. Declare it, don't assign
it: without its own declaration a handler shares the property with every other.

Up to 0.9.5 the run was rescheduled but its failed items were not run again,
so only a fork gave an item a second try.

## What a run remembers

A run stores the latest result of each behaviour, and a handler receives it as
`$previous`: that of the phase before, or of an earlier try. It is not a
history. What a later phase needs from an earlier one belongs in the payload of
the work item or in the consumer's own data.

Which command ran which items is in the audit, and the dashboard shows it as
the passes of the run. No run depends on it: with audit off, or for a run from
before 0.9.7, the dashboard shows the items and no passes. The decision is in
ADR 0030 in the source checkout.

`BehaviourExecutionResult::$history`, the methods that read it and
`BehaviourWorkflow::maybe_advance()` are deprecated. They remain for a consumer
that drives its runs itself.

## Wait in a saga

From 0.9.6. WordPress needs schema version 12, Symfony its script `012`; the
plain PHP host has no waits and refuses them. The decision and its limits are
in ADR 0027 and ADR 0028 in the source checkout.

A phase in `Saga::wait()` answers one question: is this wait over? The
framework stores the wait, parks the run, and asks the phase again whenever
there is a reason to.

```php
#[Awaits(ProfileFieldChanged::class)]
#[Awaits(ReportSent::class)]
#[Honours(Reporting::class)]
final class ReportingHandler extends AttributedWorkflowHandler implements IWakesByCommand {

  public static function wake_command(WorkflowWake $wake): ICommand&ICarriesWorkflowWake {
    return new ContinueReport($wake->workflow_id, $wake);
  }

  #[Behaviour]
  protected function correct(CorrectionConfig $config, WorkItem $item): Saga {
    return Saga::sequence(
      fn() => $this->invite($config, $item),
      Saga::wait(fn(?IIntegrationEvent $event) => $this->corrected_yet()),
      fn() => $this->resend($config, $item),
    );
  }

  private function corrected_yet(): Result {
    if( $this->report->is_finished() || $this->a_newer_attempt_was_sent() ) {
      return Result::cancelled('A newer attempt was sent, or the report is finished');
    }
    if( $this->profile_differs_from_the_rejected_report() ) {
      return Result::completed();
    }
    return Result::await(
      AwaitAny::of(
        AwaitEvent::keyed(ProfileFieldChanged::class, "learner:{$this->report->learner_id()}"),
        new AwaitEvent(ReportSent::class, ['report_id' => $this->report->id()]),
      ),
      WaitLimit::leave_after(30 * 86400),
    );
  }
}

final class ContinueReport implements ICommand, ICarriesWorkflowWake {
  use CommandBusAware;

  public function __construct(
    public readonly int $workflow_id,
    private readonly ?WorkflowWake $wake = null,
  ) {}

  public function workflow_wake(): ?WorkflowWake { return $this->wake; }
}
```

**The phase must have no effects.** It is asked when the run reaches it, once
more right after the wait opened, for every event it waits for, and at the time
limit. What has to happen once goes in the phase before it.

**An event is a reason to look, not an answer.** It can arrive late, twice, or
about a change made before the wait began. Decide from the current state. The
event is passed in for the rare phase that needs a value from it, and is `null`
when nothing arrived.

| The phase answers | What happens |
| --- | --- |
| `Result::completed()`, `skipped($reason)` | The wait is over; the run goes on with the next phase in the same dispatch |
| `Result::cancelled($reason)` | The wait and the saga are over; the run goes on with its next behaviour |
| `Result::await($on, $limit)` | Still waiting; nothing is saved |
| `Result::failed($reason)`, or any exception but the next one | It cannot tell yet: the run stays parked and the wake is tried again |
| `InvariantException` | The run fails, as in any phase |

The first time the run reaches the phase nothing is parked yet, so `failed` or
an exception there is an [ordinary failure](#when-an-item-fails).

| `Result::await()` takes | Asked again |
| --- | --- |
| `new AwaitEvent($class, $match)`, `AwaitEvent::keyed($class, $key)` | when a matching event arrives |
| `AwaitAny::of(...)` | when any of them arrives |
| `AwaitAlarm::after($seconds)`, `AwaitAlarm::at($instant)` | at that time, and then the wait is over; it takes no limit |

With an event, say how long: `WaitLimit::none()`, `go_on_after($seconds)` (the
saga goes on with its next phase) or `leave_after($seconds)` (the saga ends).
At the limit the phase is asked one last time, so a change whose event is late
still counts. The limit is wall-clock time from the moment the wait opened; a
later answer with another limit or other events does not change it.

Name every event class in `#[Awaits]` on the handler. An event that many
subjects publish should be keyed (`Domain\Events\IAwaitKeyed` on the event, `keyed()` here),
so an arrival is matched by an index and not by looking at every waiting run.
On WordPress an event is heard under its own class only: name the class that is
published, not a parent or an interface of it.

Before a bulk import announces thousands of events, ask whether any run waits
for them: `WorkflowWaits::of_host($config)?->is_awaited($class, $key)`, or the
injected `WorkflowWaits` service on Symfony. Ask after the change is committed,
never before. A wait that opens later then finds the change itself; asked too
early, a wait can open and look between the question and the change, and
nothing wakes it.

### What the consumer provides

- `wake_command()` is static, because no handler exists yet. The command loads
  what the handler needs, like any other command, and `get_workflows()` returns
  the run it names. If it returns no such run, the wake is tried again.
- A waiting step has exactly one work item. Subjects that should wait
  independently get a run each.
- On WordPress, tag the handler ([wiring](wiring-a-consumer.md#workflows-that-wait))
  and pass `IDDDConfig` to the parent constructor. On Symfony both are
  automatic. A handler that has nowhere to store its wait, or was not tagged,
  refuses with `IncorrectUsage` before the first phase of the saga runs, so
  nobody is invited to a wait that cannot open. An event of a plugin that is
  not active is no reason to refuse, except where a wait for it alone has no
  time limit: that one would never end, and it is refused when it opens.
  A run that waits already is never refused.
- The wake command need not be transactional, and should not be when a phase
  behind the wait sends mail or calls another system. If such a command fails,
  its transaction takes the end of the wait back while the mail is out. The run
  then waits again, and its wake is listed for the operator.

### Every other dispatch, and failures

While a wait is open, a dispatch of that run that is not its wake does
nothing: a redelivered start, a bare workflow id, a continuation. Once the wait
is over, such a dispatch takes the run over, as it always did. The framework
cannot tell whether the wake that ended the wait is still at work, so do not
dispatch a run yourself while one may be.

A wake that fails while the wait is open is retried with a growing delay and
after ten attempts listed for the operator. Once the wait is over the run goes
on like any other, and a wake that stops there is **not** retried, because the
phase behind the wait may have done its work. It is listed at once. Look at the
run, then re-arm the wake: the run goes on from where it stands, which repeats
the phase that stopped. Each re-arm counts once; if the run stops again, the
wake is listed again.

| | List | Re-arm |
| --- | --- | --- |
| WordPress | `wp ddd ops --layer=wakeup` | `wp ddd ops --consumer=<prefix> --rearm=<key>` |
| Symfony | `bin/console ddd:ops:list --layer=wakeup` | `bin/console ddd:ops:stranded --rearm=<key>` |

An open wait keeps the events it was opened with. When a deploy changes what a
phase waits for, runs already waiting are still asked by the old events and the
old limit. When a phase stops being a waiting one while runs are parked at it,
their wakes fail and are listed.

### Replacing a wait of your own

Runs that an earlier release parked, by returning a `waiting` result, have no
stored wait. When their consumer releases them the way it did before, the phase
counts as completed without being asked, which is what used to happen. Keep the
old release path until those runs are gone, then remove it.

Test each wait with the event before, during and after opening, twice, and not
at all until the limit. In the source checkout, `SagaWaitTest` in ddd-core
shows how with `InMemoryWorkflowWaitStore`.

## What a refused run does

Everything the run still has to do is checked before its next save, schedule
or effect, so a foreign behaviour at the end stops the ones in front of it
too. The handler checks only remaining behaviours. Storage still needs
decoders for the entire row.

One mistake shows only when the run gets there: a `Saga` with another number
of closures than `no_phases()`. The behaviours in front of it have run by then,
and other runs of the same dispatch have not been scheduled. If the dispatch
rolls back its transaction, the record that those behaviours ran is rolled
back too, and the next dispatch repeats them. The test with one stored run per
phase catches this before a deploy.

- `IncorrectUsage`: the declaration, the registry or a sequence's length is
  wrong. Fix the code.
- `InvariantException`: the stored run holds a behaviour or phase this handler
  does not have. Fix the row, or deploy a handler that has it.

Either way the row stays as it was and still active. The wake that hit it is
usually spent, so after the fix someone has to dispatch the run again:

- WordPress gives an integration listener one attempt by default. The failure
  is in the delivery ledger with its error; nothing retries it.
- Symfony does not retry these exceptions. The wakeup is kept for the
  operator.
- A fact that starts a workflow is redelivered within its own budget.

A handler that dispatches another workflow synchronously from inside a
behaviour sees the inner refusal as its own `InvariantException`, which marks
the outer run failed. Reschedule the inner run instead.

Before a rollout, compare the behaviours and phases of the active runs with
the new contract. That is cheaper than finding the spent wakes afterwards.

Code that writes before the handler does must check first: call
`$this->validate_workflow($run)` before saving a run inside `get_workflows()`,
and before releasing the waiting items of a run that is being resumed.

## Moving an existing handler

For positional sequences, keep the handler's class name, constructor and lifecycle methods. Replace
`execute_one()` with one method per config and move each phase's case into a
private method. Stored types, phase numbers and results have to mean the same
as before; then runs that are waiting resume under the new handler, and under
the old one after a rollback. There is no need to move a handler with a single
behaviour.

## Keep the original phase order across deployments

Use `Saga::sequence()` when every active run can continue using the deployed
order. Use `Saga::named()` when an outstanding run owes a specific sequence.
This opt-in extends ADR 0024. See ADR 0025 in the source checkout.

The administrator chooses behaviours and settings. Application code creates
a fresh config for each occurrence when it builds the run, including those
that have yet to start. Choose the plan there. Never accept the phase list
from an editor. The following example assumes all old unplanned runs used V1.

```php
final class Correction extends BaseBehaviourConfig implements IPlannedSagaBehaviour {
  public const V1 = ['invite', 'await', 'resend'];
  public const V2 = ['invite', 'await', 'review', 'resend'];

  public function __construct(
    public readonly array $fields,
    private readonly SagaPlan $saga_plan,
  ) {
    parent::__construct();
  }

  public function get_behaviour_type(): string { return 'correction'; }
  public function saga_plan(): SagaPlan { return $this->saga_plan; }
  public function no_phases(): int { return count($this->saga_plan->names); }

  protected static function from_json_instance(\stdClass|array $rendered_data, ...$params): static {
    $data = (array) $rendered_data;
    return new static($data['fields'], SagaPlan::restore($data, self::V1));
  }
}

$config = new Correction(['email'], new SagaPlan(Correction::V2));
```

Import `SagaPlan` and `IPlannedSagaBehaviour` from
`TangibleDDD\Domain\ValueObjects\Behaviours`. For a new tag with no legacy
rows use `SagaPlan::restore($data)` so absence is an error. A present null,
empty list or repeated identifier is always invalid. Each identifier starts
with a lowercase ASCII letter and contains only lowercase letters, digits
and underscores. Give repeated operations distinct identifiers.

In the handler that honours this config, declare every supported order.
Keep all phase methods side-effect free until the chosen closure runs.
Each private operation below returns a Result; `await` is a phase that waits.

```php
#[Behaviour(plans: [Correction::V1, Correction::V2])]
protected function correct(Correction $config, WorkItem $item): Saga {
  return Saga::named(
    invite: fn() => $this->invite($config, $item),
    await: Saga::wait(fn() => $this->corrected_yet($config)),
    review: fn() => $this->review($config, $item),
    resend: fn() => $this->submit_again($config, $item),
  );
}
```

At phase three a V1 run resends and a V2 run reviews. Both use today's code.
The run still owns advancement. The stored order supplies the length and
the mapping from one-based ledger phases to operations. A mandatory rule
for **every** resend belongs inside the resend decision even for V1.

Compilation checks the declaration. Before work, the handler checks the
remaining orders against it. Closures are dynamic. An implementation
missing from the returned Saga is detected when that behaviour is reached,
before any of its phase closures runs. Test every retained order and wake.
In the source checkout see `PlannedSagaTest` in ddd-core and the
`DeclaredReport` fixture in ddd-conformance.

### Storage and rollback

WordPress, PDO and Symfony store `saga_plan` inside each planned run config.
The slot is reserved. Custom repositories should use
`TangibleDDD\Infra\Persistence\Shared\WorkflowJson::encode_configs($configs)`,
`WorkflowJson::configs($id, $json)` and `WorkflowJson::results($id, $json)`.
These readers reject unreadable list entries with their workflow and index.
The general array decoder can silently drop an unknown type. With a positional
cursor this can execute the next behaviour in its place. Keep config decoders
registered even for steps that have finished if their rows still need reading.

1. Audit existing rows and custom readers. Recover ambiguous legacy orders
   explicitly. Preserve a plan when cloning a config for another batch.
2. Deploy readers supporting both orders to **all** workers and repair tools
   before enabling new writes. Test old rows, forks and refusal of a reordered
   plan before releasing a waiting item.
3. Enable the new order only for new runs. Keep the compatible reader during
   rollback. A pre-upgrade worker can ignore a saved plan or skip an unknown
   tag. Drain or explicitly migrate affected runs before reverting readers.
