# Declared behaviours

**Status:** CURRENT from the release after 0.9.4.

A `WorkflowHandler` executes whatever behaviour configs a run holds. This page
shows how a handler says which ones it executes, how a test proves it has a
method for each, and how a multi-phase behaviour names its phases. The
decision and its limits are in
[ADR 0023](adr/0023-a-handler-declares-the-behaviours-it-executes.md).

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
- A subclass repeats `#[Honours]`, and an override repeats `#[Behaviour]`.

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
  swapped order pass every check and do the wrong thing.

## What a refused run does

The whole run is checked before its first save, schedule or effect, so a
foreign behaviour at the end stops the ones in front of it too.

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

Before a rollout, compare the behaviours and phases of the active runs with
the new contract. That is cheaper than finding the spent wakes afterwards.

Code that writes before the handler does must check first: call
`$this->validate_workflow($run)` before saving a run inside `get_workflows()`,
and before releasing the waiting items of a run that is being resumed.

## Moving an existing handler

Keep the handler's class name, constructor and lifecycle methods. Replace
`execute_one()` with one method per config and move each phase's case into a
private method. Stored types, phase numbers and results have to mean the same
as before; then runs that are waiting resume under the new handler, and under
the old one after a rollback. There is no need to move a handler with a single
behaviour.
