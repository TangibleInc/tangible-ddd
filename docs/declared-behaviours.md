# Declared behaviours

**Status:** CURRENT from 0.9.5.

A `WorkflowHandler` executes whatever behaviour configs a run holds. This page
shows how a handler says which ones it executes, how a test proves it has a
method for each, and how a multi-phase behaviour names its phases. The
decision and its limits are in
ADR 0024 in the source checkout.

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
      fn() => $this->wait_for_interval($config, $item, $previous),
      fn() => $this->resend($config, $item),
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
  `no_phases()` closures; any other returns a `BehaviourExecutionResult`.
- Building the sequence must do nothing else. Only the phase the run stands
  at is called.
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
  counting the first run. A fork starts that count again. After that the item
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
Each private operation below returns a BehaviourExecutionResult.

```php
#[Behaviour(plans: [Correction::V1, Correction::V2])]
protected function correct(Correction $config, WorkItem $item, ?BehaviourExecutionResult $previous): Saga {
  return Saga::named(
    invite: fn() => $this->invite($config, $item),
    await: fn() => $this->await_correction($config, $item, $previous),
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
