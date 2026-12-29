# Saga waits

**Status:** DRAFT, awaiting approval. 2026-12-29.

A saga phase can say what it is waiting for. The framework stores that, wakes
the run when something relevant happens or time is up, and ignores every other
wake.

## Why

A phase can already return `waiting`, and the run stops there. The framework
does nothing more. It does not know what the run waits for, cannot wake it, and
cannot tell one wake from another, so each consumer builds that itself.

tangible-cred is the one that did. When a report is rejected it asks the
learner to correct their profile and waits for the edit. To do so it keeps an
option, a user meta registry, a global array and a `shutdown` hook, flips work
items back to `pending` by hand, and has every waiting phase inspect
`$previous`. What goes wrong today:

- Any dispatch with the run's id releases whatever the run is waiting for. A
  retry timer delivered twice releases the correction that follows it.
- An edit made between the invitation and the wait is missed.
- The wake runs as the logged-in user. With nobody logged in it is lost.
- A newer attempt does not end the wait, so a later edit resends a report that
  was already accepted.

**Done** means Cred's retry timer and its correction run on this, the four
problems above are gone, and Cred can delete that machinery once its old runs
have drained.

## Goals

- A waiting phase is short, declares its time limit, and never sees
  `$previous`.
- A wake is for one wait. A late, repeated or unrelated wake changes nothing.
- A wake that fails is retried and, if it keeps failing, shown to an operator.
- Runs parked by 0.9.5 finish as they would have.

## Not in this version

- Waits outside a saga. An ordinary behaviour keeps returning `waiting` and is
  released by its consumer.
- More than one wait per run. Subjects that should move on independently get a
  run each.
- `AwaitAll`, and any wait that gathers several events.
- The plain-PHP (PDO) host. Opening a wait there is refused.
- Changes to `LongProcess` or `ProcessRunner`.
- Removing `behaviour_results`, or changing how the dashboard draws past
  passes. Both follow later; nothing here depends on them.
- Recovering a run whose PHP process died in a pass that no wake started.

It has failed, even if it works, when a consumer still needs its own registry
of who waits for what, or has to know that events can arrive late or twice.

## Decided by the owner

1. Only saga phases wait.
2. A run has one wait at a time.
3. A wake enters through the consumer's own command, on every host.
4. Waits reuse the await types of `LongProcess`, not its runner.
5. The author always states a time limit, or states that there is none.
6. When a wait is cancelled the saga ends and the run goes on with its next
   behaviour.
7. `Saga` and `LongProcess` stay separate, and `BehaviourWorkflow` stays final
   and mechanical.
8. For Cred: a correction is released only when a watched value differs from the
   one in the rejected report; any newer attempt cancels it; it has no time
   limit; for reports sent before values were saved, any edit releases it.

## Approaches

**A. The event ends the wait**, as in `LongProcess`. Familiar, and right when
the event carries the answer. For Cred it is wrong: an edit made before the
report was sent can be delivered after the wait opens and would release it. That
needs recording times on every event and a cut-off per wait, and still does not
find an edit whose event was delivered before the wait opened.

**B. A second runner beside the current one**, selected by a mode stored on each
run, with waits, saved evidence and history-free runs in one step. It gets rid
of `behaviour_results` soonest. It also makes waits depend on new tracing and
dashboard readers, and leaves two runners to keep in step.

**C. The phase is asked again (proposed).** An event is only a reason to ask.
On every wake the framework runs the waiting phase again, and the phase answers
from the current state: finished, cancelled, or still waiting. Late, repeated
and early events all come to the same question. The current runner stays. The
price is a rule for authors: a waiting phase must be safe to run many times.

A throwaway version of C on the unmodified 0.9.5 runner behaved as described
here in 17 cases, including the two kinds of old run. It ran in memory, with no
database and no concurrent workers, so storage and races are still unproven.

## What an author writes

```php
#[Awaits(ProfileFieldChanged::class)]
#[Awaits(EndpointRequestSent::class)]
#[Honours(ReportingBehaviours::class)]
final class ReportingHandler extends AttributedWorkflowHandler implements IWakesByCommand {

  public static function wake_command(WorkflowWake $wake): ICommand {
    return new ProcessEndpointResponseBehaviourCommand($wake->workflow_id, wake: $wake);
  }

  #[Behaviour]
  protected function correct(CorrectionConfig $config, WorkItem $item): Saga {
    return Saga::sequence(
      fn() => $this->invite($config, $item),
      Saga::wait(fn(?IIntegrationEvent $event) => $this->corrected_yet($config, $event)),
      fn() => $this->resend_corrected($config, $item),
      fn() => $this->tell_outcome($config, $item),
    );
  }

  private function corrected_yet(CorrectionConfig $config, ?IIntegrationEvent $event): Result {
    if( $this->request->is_finished() || !$this->attempt_is_last() ) {
      return Result::cancelled('A newer attempt was sent, or the request is finished');
    }
    if( $this->differs_from_rejected_report($config, $event) ) {
      return Result::completed();
    }
    return Result::await(
      AwaitAny::of(
        AwaitEvent::keyed(ProfileFieldChanged::class, "learner:{$this->learner_id()}"),
        new AwaitEvent(EndpointRequestSent::class, ['request_id' => $this->request->get_id()]),
      ),
      WaitLimit::none(),
    );
  }
}
```

A timer is the same with no event:

```php
Saga::wait(fn() => $this->superseded()
  ? Result::cancelled('A newer attempt was sent')
  : Result::await(AwaitAlarm::after($seconds)));
```

Names are proposals. Their meaning is not.

### `Saga::wait($phase)`

Marks a phase as one that waits. It works in `Saga::sequence()` and
`Saga::named()`. The closure receives the event that caused the wake, or `null`
when there is none. It must have no effects: put the invitation in the phase
before it.

Only a phase marked this way may return `Result::await()`. Anywhere else that is
`IncorrectUsage`, with a message that says to give the wait its own phase.

### `Result`

A small, final value in `Application\BehaviourWorkflows` that any `#[Behaviour]`
method or phase may return: `completed()`, `skipped($reason)`,
`failed($reason)`, `cancelled($reason)` and `await($on, $limit)`. The runner
turns it into the `BehaviourExecutionResult` it already stores. Returning a
`BehaviourExecutionResult` directly keeps working.

### What can be awaited

| `$on` | Meaning |
| --- | --- |
| `AwaitEvent` | Ask again when a matching event arrives |
| `AwaitAny::of(...)` | Ask again when any of them arrives |
| `AwaitAlarm::after()`, `::at()` | Go on when the time comes; takes no limit |

Refused as `IncorrectUsage`, before anything is saved:

- `AwaitAll`, and other implementations of `IAwaitMechanism`;
- a mechanism with its own timeout (`timeout_seconds`, `within()`, `until()`),
  because the limit belongs in `WaitLimit`;
- `cancelled_by()`, because the phase returns `Result::cancelled()` itself;
- an event class the handler does not declare with `#[Awaits]`, because it
  would never wake the run.

### `WaitLimit`

`none()`, `go_on_after($seconds)` and `leave_after($seconds)`. Required for
events. At the limit the phase is asked one last time, so an edit whose event is
late still counts. If it is still waiting, `go_on_after` completes the phase and
`leave_after` ends the saga. The due time is fixed when the wait opens and
counts wall-clock time, as in ADR 0006.

### `IWakesByCommand` and `WorkflowWake`

`wake_command()` turns a wake into the consumer's command. `WorkflowWake` is a
readonly value with the workflow id, the wait id and the event, if any. The
command implements `ICarriesWorkflowWake` (`workflow_wake(): ?WorkflowWake`),
which is how `WorkflowHandler::handle()` learns that a dispatch is a wake. The
consumer overrides nothing for that.

A handler with a waiting phase and no `IWakesByCommand` is refused when the saga
is built, before its first phase runs. One with `#[Awaits]` and no
`IWakesByCommand` is refused by `BehaviourContract::compile()`.

## How it behaves

### Opening

When a waiting phase returns `Result::await()`, one transaction:

- saves the work item as `waiting` and the run where it stands;
- stores the wait with a new random id;
- schedules the due wake, if there is a limit or an alarm;
- schedules one *look*: a wake that is due at once and carries no event. It
  finds a change made before the wait existed. A plain alarm needs none.

The runner opens this transaction itself, or joins one that is already open. The
consumer's command does not have to be transactional, and Cred's must not be,
because it makes an HTTP call.

Before it commits, the runner reads the run and the item back and rolls back
when they are not what it saved. The WordPress repositories ignore a failed
write, and consumers bring their own repositories, so a save that returns is no
proof. Closing a wait does the same.

Refused as `IncorrectUsage`: a waiting step with any number of work items other
than one. A host or schema without wait storage is refused earlier, when the
saga is built, so no invitation goes out for a wait that cannot open.

### An event arrives

For each declared event class the framework has one subscriber per consumer. It
finds open waits by event class and await key, checks each with `accepts()`, and
stores one wake per wait, carrying the event. It runs no consumer code. One
event can wake any number of runs, and an event nobody waits for does nothing.

### A wake is due

1. Load the wait by its id. If it is gone, stop: the wake is late or repeated.
2. Build the consumer's command with `wake_command()` and send it.
3. The consumer loads what it needs and returns the run from `get_workflows()`.
4. The framework checks that the run still stands at that phase. If the run has
   ended or stands elsewhere, it deletes the wait.
5. It runs the phase again.
   - **Still waiting:** nothing is saved. At the limit, `WaitLimit` decides.
   - **Completed, skipped or cancelled:** one transaction marks the wait
     *settled* by this wake, settles the item, stores the phase's own result and
     moves the run on. Marking is the gate: of two wakes that get this far, only
     the one that changes the row goes on.
   - **`InvariantException`:** as in any phase, the run fails. The wait is
     deleted with it.
6. The run continues in the same dispatch, like any other. When the dispatch
   returns, the settled wait is deleted.

**While the wait is open, a wake that fails is safe to repeat,** because asking
has no effects. That covers anything thrown, a consumer that returns no run, and
`failed` from the phase, which here means "cannot tell yet": the wait stays open
and keeps its due time. Such a wake is retried with the existing backoff and,
once its attempts are spent, listed for an operator. Being asked again is not an
attempt of the item.

**Once the wait is settled, a repeat could do something twice,** so it follows
the rule for long processes: continue what has not started, report what has.

- The process died before the next phase began: the retried wake goes on.
- It died later, or something was thrown: the wait is marked *interrupted* and
  the wake goes to the operator list at once, without further tries. Re-arming
  it goes on from where the run stands.

Only the wake that settled a wait may go on from it. Any other finds nothing to
do.

### Any other dispatch

While a wait is open, a dispatch that is not a wake for it returns before it
saves anything. That covers a bare workflow id, a redelivered start and a
Symfony continuation. Once the wait is settled or interrupted, such a dispatch
takes the run over and deletes the wait.

### Runs parked by 0.9.5

Such a run's last result is `waiting` and it has no stored wait. When its
consumer releases it as before, the waiting phase completes without being asked,
which is what the old code did. An old retry timer therefore resends at once
instead of waiting a second time. Runs that rest one phase past their wait are
untouched.

### Trace

A wake's command keeps the run's correlation. If an event caused it, that event
is the command's cause. A look or a due wake has no cause, as with process
alarms today. This does not settle ADR 0011.

## Storage

Two tables per consumer, on the connection that holds the runs. That connection
must also hold the work items and the wakeups.

- `behaviour_workflow_waits`: id, workflow id, state (open, settled,
  interrupted), the wake that settled it, handler class, behaviour index, phase,
  the mechanism as JSON, limit policy, due time, opened time, the run's
  correlation, and the blog id on WordPress. The database allows one open wait
  per run.
- `behaviour_workflow_wait_routes`: wait id, event class, await key; indexed by
  class and key.

What happened stays in the run's results, with the reason the phase gave.

Wakes are `IWakeupScheduler` intents of the existing kind `continue`, with no
process id and the keys `wait:{id}:due`, `wait:{id}:look` and
`wait:{id}:event:{event id}`. A new kind would be tidier, but an older copy
fails on a kind it does not know while it reads the whole batch, and stops
waking long processes too. Wakes for events need a scheduler that carries them
(`ICarriesFacts`). On WordPress they fire on a hook of their own.

Repository interfaces gain no methods. Cred has its own workflow repository, and
it must keep working unchanged. The wait store is a new port. A handler gets it
through `HostDefaults` on WordPress and by setter injection on Symfony, as
workflow continuations are there.

The port also answers `is_awaited($event_class, $await_key)`. A consumer that
would publish one event per imported user can ask first. An edit skipped that
way is still found, because the look runs after the wait opens.

## Hosts

- **WordPress:** schema version 12 adds the tables. A site whose migration has
  not run refuses to open a wait. Handlers are registered with a container tag
  and a compiled catalogue, like long processes.
- **Symfony:** a new schema script adds the tables. Handlers are found by
  interface, and their subscribers join the compiled subscription map. Its
  wakeup handler learns that a wake for an open wait may always be retried and
  one for an interrupted run may not.
- **In memory:** a store for tests and conformance.

**Rolling back** the framework while waits are open leaves those runs parked,
because an older copy cannot run their wakes. Long processes are not affected.
The upgrade notes say to stop starting new runs and let waits drain first.

## Operators

The dashboard's workflow page shows an open wait: event classes, when it opened,
when it is due. It shows no event contents. Exhausted wakes appear in the
existing operator list and are re-armed the existing way.

## Proving it

Unit tests, for a positional and a named saga:

- every row of "How it behaves", and every refusal;
- the four problems under "Why", each reproduced first;
- an event delivered before, during and after opening, twice, and late;
- one event waking several runs, with one of them failing;
- the limit, with and without a change whose event has not arrived;
- both kinds of old run.

Conformance scenarios on the in-memory, WordPress and Symfony hosts:

- open, wake and finish across fresh processes;
- a rollback at every write of opening and of closing;
- two real connections racing: event against event, event against due wake;
- a wake that throws while the wait is open: still open, listed for an operator
  once its attempts are spent, and finished after a re-arm;
- a process killed after opening and before the look, after settling and before
  the next phase, and in the middle of the next phase.

Then Cred, on a branch against this one, before the release:

- the retry timer, and a correction released by a real profile edit through
  WordPress hooks, with mail and HTTP faked;
- an edit by an administrator, one with nobody logged in, and a newer attempt.

## Rollout

1. PR #108 (failed items run again) goes in first. The retry rules above assume
   it.
2. The framework, in reviewable steps: `Result`; the store and its hosts; the
   runner; the wakes; the dashboard line.
3. Cred adopts it in its own repository. It needs a saved copy of the watched
   values with each attempt, and an event for a changed profile field that names
   the learner and the field but not the value. It keeps its old hooks until
   corrections parked by the old version have drained.

Before the last framework PR merges, this document becomes an ADR ("a waiting
phase is asked again; an event never releases it"), glossary entries for *wait*,
*wake* and *look*, and a section in `docs/declared-behaviours.md`, and is then
deleted.

## Left to the builder

- Final names, and how the runner hands an await from the phase to the opening
  transaction.
- Whether a per-run lock is worth adding to the delete gate.
- What to do when a deploy changes the events a phase waits for. Proposed: an
  open wait keeps the events it was opened with.
- Column types, index names and the split into PRs.
