# Tangible DDD

A WordPress framework for domain-driven plugins: commands, events, an
integration outbox, long-running processes, and a trace that makes every unit
of work accountable. Decisions behind these terms live in
[docs/adr/](docs/adr/); rules that use them live in
[docs/modeling-rules.md](docs/modeling-rules.md).

The first sections are the public vocabulary: use them in consumer-facing
docs, code and reviews. The last section is the trace's own vocabulary, used
inside the framework, its trace and its dashboard; consumer-facing docs use it
only when explaining the `Kind` API or a causal-storage field
([ADR 0013](docs/adr/0013-public-docs-speak-conventional-terms.md)).

## Decision authority

A **bounded context** is the scope within which a model and its terms have
one agreed meaning. Identify which context owns each decision even when
several contexts share a deployment.

A **commitment** records an authoritative decision. **Evidence** records
what a source reported and when. An **interpretation** is the conclusion
currently drawn from evidence under a stated rule. These distinctions
describe meaning. They impose no particular storage layout.

## Integration events

**Announce**:
To declare, through a hand-written `IAnnouncesIntegration::to_integration()`, the integration record a domain event will produce; the router publishes it.
_Avoid_: convert, integration source, contract

**Self-publisher**:
A born-scalar domain event that announces itself as its own integration event.

**Twin**:
The scalar `Integration\` record a rich domain event returns from `to_integration()`; derived, never raised.

**Raising lane**:
One of the three ways an event is raised: aggregate diary, handler-level raise, direct bus.

**Seal**:
The drain-time state of the events unit of work, in which only integration announcements may be recorded.

**IntegrationListener**:
A stateless policy: an integration event in, a command (or `null`) out. It makes no decisions and does no work.
_Avoid_: fat handler, async handler

**IntegrationEnvelope**:
The transport wrapper an integration event rides in through the outbox.
_Avoid_: FactEnvelope

**Replay**:
Re-delivering an integration event's outbox row. The remedy for a lost or unheard event.
_Avoid_: splice

## Processes

**Long-running process**:
A `LongProcess`: a named lifecycle that sequences commands across time, recorded in `long_processes`.

**Ignition**:
Starting a long-running process from an integration event via `#[StartsOn]`.
_Avoid_: spawn

**AwaitAll**:
A durable fan-in await on a set of expected integration events, with a required wall-clock timeout.
_Avoid_: Gatherable

## Behaviour workflows

**Vocabulary**:
The finite set of behaviours one workflow handler promises to execute, as a list of stored type and config class; the handler names it with `#[Honours]`.
_Avoid_: registry (the process-wide type map every vocabulary is registered into), plan

**Behaviour contract**:
A handler's vocabulary matched to the methods that execute it, checked by `BehaviourContract::compile()` without building the handler.

**Saga**:
The ordered phases of one multi-phase behaviour inside a run. The run stores the phase number, so the order is part of the stored data.
_Avoid_: using it for a Long-running process

**Saga plan**:
The saved order of stable phase identifiers for one configured occurrence in a run. A planned behaviour resolves the run's phase number against this order and supplies current code for each identifier.

**Wait**:
What one run of a workflow is waiting for, stored beside the run: the awaited events or a time, the saga phase that decides, and the time limit. A run has one wait at a time; with an open wait it is parked.
_Avoid_: suspension (what a long-running process does), await (the mechanism inside a wait)

**Waiting phase**:
The saga phase that decides whether a wait is over, from the current state. It is asked again on every wake, so it has no effects.
_Avoid_: gate, condition

**Wake**:
One reason to ask a waiting phase again: an awaited event arrived, the time limit passed, or the wait was just opened. It belongs to one wait and decides nothing itself.
_Avoid_: release, resume (a long-running process resumes)

**Look**:
The wake scheduled when a wait opens. It finds a change made before the wait existed.

## External effects

**External effect**:
A command's call to a system outside the database, performed outside the transaction and then recorded inside it. Each has an idempotency key that names the work, not the attempt.
_Avoid_: side effect (any change a command makes)

**Effect journal**:
The stored results of performed effects, by idempotency key. An entry is performed, then recorded once the domain has committed it.

**Failure command**:
The command an effect names for when its listener has no attempts left. It compensates; it does not retry.

**Invalidate**:
To make the journal forget a result, so that the effect performs again. For an effect that was undone at the provider, never as a way to retry.

## Outbox

**Hold**:
A relay-lifecycle pause `{holder, selector, until}` that keeps matching rows out of the feed without changing them.
_Avoid_: paused (as a row status)

**Settle**:
To run, now, the async work already due across every consumer (outbox rows and their consumers' due Action Scheduler actions), pass after pass, until nothing is left: `wp ddd settle`, `POST tangible-ddd/v1/settle`. Work scheduled for later and held rows stay put.
_Avoid_: drain, flush (drain is the unit of work's seal-time bracket)

## Write accounting

**Touches**:
Declared write-set entries, `#[Touches(Op, Aggregate, id)]`, on the record that is actually published.
_Avoid_: Declares, Writes, Changes, Lifecycle

**Biography**:
The per-aggregate view over touches rows: everything that ever wrote to one aggregate. A view name; the API stays Touches and Footprint.

**Footprint**:
The canonical-name-keyed write manifest of one command execution.

**Verdict**:
The scalar or DTO a self-handling command may return, used only to steer its transport.

**Receipt**:
The shelved `{verdict, footprint}` value a command execution could return. Not built.
_Avoid_: CommandReceipt, ActReceipt, Outcome

## Wiring

**Consumer**:
A plugin that owns its own set of DDD tables through its `IDDDConfig` prefix.

**Consumer module**:
Separately deployed code under a consumer's namespace with its own container, sharing the host's config, tables, runner and dashboard entry; a sidecar is one way to package one.
_Avoid_: child consumer, sidecar consumer

**Ledger**:
The per-version list of what each release demands of consumers: [docs/migration-0.2-to-0.3.md](docs/migration-0.2-to-0.3.md).

**DTO factory**:
A domain class's static `from_dto()` (or its list forms) that builds the class from an Application DTO by reading fields and calling constructors, the one Application reference DDD-L1 allows.
_Avoid_: mapper, hydrator (hydration is a repository rebuilding an aggregate from storage)

## Intents

How an act handles a command that one of our own entry points sends when foreign code re-enters it inside the act ([ADR 0019](docs/adr/0019-captured-intents.md), [docs/intents.md](docs/intents.md)).

**Intent**:
A command held as a value instead of being run, together with the trace context it was sent under.
_Avoid_: receipt, proposal, held command

**Captured intent**:
An intent captured inside a window, which also carries its origin: the `file:line` it was sent from.

**Window**:
The span an act declares with `Intents::capture()` around a call into foreign code. A command sent inside it is captured as an intent instead of throwing `CommandDispatchedInsideCommand`. A containment valve for our own entry points re-entered through foreign code, not a licence to send from a handler.

**Decision**:
What the act does with a captured intent; every intent needs one before the act ends. **Fulfil**: the act does the work in-band, itself. **Reject**: the act decides against it, with a reason. **Defer** (it becomes its own act later) is planned, not built.

## Errors

**Incorrect usage**:
A programming error: code wired or used in a way the framework forbids. Thrown as `IncorrectUsage`, an `\Error`, so `catch (\Exception)` cannot swallow it ([ADR 0018](docs/adr/0018-incorrect-usage-is-an-error.md)).
_Avoid_: LogicException, misuse exception

**Invariant violation**:
A domain rule that failed, thrown as `InvariantException`. Recoverable at the edge of the operation, unlike incorrect usage.

**UndecidedIntents**:
Incorrect usage: an act ended with a captured intent nobody decided. Its message names each command class and origin.

**CaptureOutsideAct**:
Incorrect usage: `Intents::capture()` called with no act open.

**IntentsMiddlewareMissing**:
Incorrect usage: `Intents::capture()` called in an act whose command bus lacks `IntentsMiddleware`.

**IntentsMiddlewareMisplaced**:
Incorrect usage: `IntentsMiddleware` ran with no act open, because it is not inside `CorrelationMiddleware` on its bus.

**IntentAlreadyDecided**:
Incorrect usage: fulfilling or rejecting an intent that already has a decision.

## Trace vocabulary (framework-internal)

**Kind**:
The closed set of trace node types: Act, Fact, Trajectory. A fourth kind is a ruling, never drift.
_Avoid_: work kind, node type

**Act**:
One command execution as the trace sees it: the atomic, audited unit of work, recorded in `command_audit`.
_Avoid_: work record, span

**Fact**:
An integration event once it has been published: recorded, immutable, part of a story.
_Avoid_: message, broadcast

**Moment**:
A domain event that never publishes; an event that never became a fact.

**Trajectory**:
A long-running process as the trace sees it: a lifecycle that leaps between Acts across time.
_Avoid_: work

**Overlay**:
Something drawn over a trajectory without being a kind of its own; a BehaviourWorkflow is an overlay.

**Pass**:
What one Act did to one workflow run: the steps it worked on and how each item came out. Recorded with the Act, never inferred, and never needed by the run.
_Avoid_: execution window, history entry

**Story**:
Everything sharing one `correlation_id`. A prose and ops word only; support says "case".
_Avoid_: StoryContext, journey

**Cause**:
The `(id, kind)` pair of the node currently executing, which every node born inside it records as its parent.
_Avoid_: Span

**Agent**:
Who started a story. An annotation on the root (`source`/`source_id`), never a node.

**Bracket**:
One of the three scope mechanisms (act, drain, wake) that set the Cause for work done inside them.

**TraceContext**:
The immutable propagated value `{correlation_id, ?Cause, sequence}`; named letter-for-letter after the W3C standard.
_Avoid_: TracedContext, TraceSlice

**Correlation**:
The runtime facade: static access, scope brackets, the sequence counter. Write-side word.
_Avoid_: CorrelationContext (the retired god-class), Journey

**Trace**:
The assembled read-side artifact: causation tree plus warnings.

**Tracer**:
The read service that assembles a Trace from the projections.
_Avoid_: CorrelationTimeline
