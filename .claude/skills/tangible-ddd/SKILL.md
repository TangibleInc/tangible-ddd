---
name: tangible-ddd
description: Use when implementing or reviewing domain models, commands, queries, events, behaviour workflows, long processes, Tangible DDD containers, or consumer modules with tangible-ddd in WordPress or Symfony.
---

# Tangible DDD

Use the installed framework as the source of truth. Tangible DDD evolves
quickly, and examples copied from another consumer may describe a different
release or persistence stack.

## Establish the installed contract

Read the project's rules and identify the installed source before copying an
example. The decision questions below apply to both hosts.

- **Symfony** — follow the application's pinned checkout and its
  `examples/symfony/README.md`. Use its bundle registration, transaction
  middleware, integration translators and effect handlers. Skip the WordPress
  wiring, naming conventions and plugin lifecycle instructions below.
- **WordPress** — locate the package with `composer show --path tangible/ddd`.
  On multi-plugin sites check `Tangible_DDD_Versions::instance()->winner()`.
  For configuration use the [wiring guide](../../../docs/wiring-a-consumer.md).
  Read the release ledger at the installed revision when upgrading.

## Before choosing classes

Trace one request or delivery in the consumer. Reuse answers from code and
tests for settled changes. Ask only about unresolved business decisions.

1. **Intent.** Who wants which outcome? Name a success and a meaningful
   refusal. Independent consent, authority or success guarantees may reveal
   a second intent. Several possible outcomes can still serve one request.
2. **Ownership.** Which bounded context can assert the change? Find the
   state needed to decide and every writer that could break the invariant.
3. **Decision.** Keep one-intent logic in the handler. Protect invariants on
   the aggregate that owns the state. If another intent needs the same
   business operation, extract a named domain service when no aggregate owns it.
4. **Commit.** Identify the writes and announcements that must survive together,
   the actual transaction, the repository operation that obtains current state
   and the mechanism that defeats a racing writer. What must a refusal commit?
5. **Consequences.** Which failure must abort this decision? For independent
   work name the producer's contract, consumer's intent and retry owner.
   Omit an event when there is no reason to deliver one.
6. **Proof.** Test the boundary most likely to fail. Try a second writer,
   competing request, failing reaction or repeated delivery. Check the
   precedent against these answers before copying it.

Use the [design interview](../../../docs/consumer-design-interview.md) for
unclear boundaries. Summarize disputed decisions and failure cases in the
existing review. A settled change needs no interview transcript.

## Hard invariants

The complete checkable list, with stable IDs and how each rule is enforced, is
[modeling rules](../../../docs/modeling-rules.md). Cite rule IDs in reviews.

- Every application state change enters through the command bus. A command
  handler may call aggregates, repositories, and domain services; those are
  collaborators inside the command's unit of work, not alternate write doors.
- One command represents one intent. A command or synchronous domain-event
  handler never sends another command. Do synchronous work directly or announce
  an integration event for a later unit of work.
- Queries do not mutate state. Their bus deliberately has no correlation/audit,
  transaction, or domain-event publication middleware.
- Domain events are synchronous. They share a database transaction only when
  the originating command and configured middleware open one; the stock wpdb
  middleware requires `ITransactionalCommand`. Integration events cross a
  consistency or time boundary through the outbox.
- Integration listeners translate an integration event into a command or
  return `null`. They contain no domain work.
- A `LongProcess` coordinates commands across time. Its steps do not start
  another process or publish integration events directly.
- Consumer identity comes from an explicit prefix and namespace root. Never
  infer ownership from a broad namespace, plugin activation, or table names.

## Choose the construct

| Need | Construct |
| --- | --- |
| Protect invariants for one consistency boundary | Aggregate method |
| Decide one intent using several repositories | Command handler |
| Share a named business policy across intents when no aggregate owns it | Domain service invoked by the handlers |
| Express one state-changing intention | Command |
| Read and return data without mutation | Query |
| React synchronously inside the same transaction | Domain event handler |
| React later, across a boundary, with retry and causation | Integration event plus host translator |
| Run a stored/configurable sequence over work items | `BehaviourWorkflow` routine |
| Model a well-named business process that spans time (waits, resumes, schedules, or compensates) and belongs in one place | `LongProcess` |

Do not introduce an abstraction only to rename a handler. The distinction must
change ownership, lifecycle, persistence, or execution semantics.

## Naming

New tangible-ddd API (and consumers that adopt the house style) uses
snake_case methods and properties, `I`-prefixed interfaces, and `is_`/`has_`
predicates. Prefer short, well-chosen names.

Accessors prefer a bare noun (`status()`, `event_id()`, `last_error()`):
drop `get_` where the name reads fine without it. This is a preference, not a
rule. Keep `get_` where the bare noun would be ambiguous, would read like a
verb, or would break a family of existing names (the 0.6 `get_id()`,
`get_event_class()`, `get_by_*()`).

## Commands and queries

Both handler shapes are supported.

### Separate handler

- A command implements `ICommand` and normally uses `CommandBusAware` so
  `send()` resolves the owning consumer's command bus.
- Its convention-named handler implements `ICommandHandler`; `handle()` is
  `void`. For a receipt use `IReturningCommandHandler` on hosts that pass
  results through. Return scalars or a DTO. The receipt precedes synchronous
  reactions and cannot contain values they create.
- A query implements `IQuery`, normally uses `QueryBusAware`, and resolves its
  convention-named `IQueryHandler` on `tactician.query_bus`.

Keep this shape when the message is a stable contract, the handler has several
dependencies, or the separation improves testing and naming.

### Self-handling

- Extend `SelfHandlingCommand` and define a protected `handle()` method.
- Extend `SelfHandlingQuery` for the read-side equivalent.
- Dependencies are method-injected from the owning consumer container by
  `SelfExecutingCommandMiddleware`.

Self-handling removes a thin one-message/one-handler pair; it does not bypass
middleware. A command normally returns `void`. A scalar or DTO verdict may be
returned for transport steering, but never a domain object, and downstream
domain behavior must not depend on it. A query returns its read result.

For atomic writes and outbox records, implement `ITransactionalCommand`
with stock middleware. Check the actual transaction gate, shared connection
and result propagation on custom hosts. WordPress consumers should verify
the [bus order](../../../docs/wiring-a-consumer.md#command-and-query-buses)
and [captured intents](../../../docs/intents.md) when foreign hooks re-enter.
A command that calls an external system is an effect command
(`IEffectCommand`); check that the installed version has `EffectMiddleware` on
this host's bus (WordPress: from schema version 14), and its journal behavior
on a crash between provider success and local recording. A replay key alone
cannot guarantee exactly one remote call. On WordPress give its listener
`#[Retries]`, or the first failure sends the failure command.

## Event boundary

### Domain event

Extend `DomainEvent`, implement `payload()`, and record the event on an
aggregate with `event()`. The aggregate repository collects it into
`EventsUnitOfWork`; the middleware publishes synchronously.
Atomicity requires the transaction described above.

Use a synchronous event handler only when the reaction must commit atomically
with the raising command. It may call repositories or domain services directly,
but it may not dispatch a command.

`EventsUnitOfWork` is container-managed state owned by the command middleware.
Inject it or resolve the live container service; never cache it in a static
consumer facade. The middleware must reset, seal, and drain the same instance
repositories record into. During the sealed transitive drain, only an event
implementing `IAnnouncesIntegration` may be newly recorded; both scalar
self-publishers and rich events with a scalar twin satisfy that contract.

### Integration event

An integration record implements `IIntegrationEvent`. Its constructor is its
wire schema: parameter names are payload keys, and values must round-trip
through `integration_payload()` and `from_payload()`.

Choose the owner before the wire format. See [eventing lanes](../../../docs/eventing-lanes.md).

- Default to the aggregate and repository above. Keep essential parts of
  the transition explicit. Test that a failed local reaction rolls back the
  writes and outbox together when atomicity is required.
- A coordinator may use `RaisesEvents` with the live unit of work for a
  reschedule or process start that belongs to no aggregate. Justify and
  allowlist it. Review direct `EventsUnitOfWork::record()` calls too.
  Bypassing the aggregate in a writer cannot justify the exception.
- Reserve direct `IIntegrationEventBus::publish()` for transport fan-out
  such as capture relays and backfills. Identify the source and replay key.

An announcing domain event has two forms.

1. A scalar domain event that also implements `IIntegrationEvent` and
   `IAnnouncesIntegration`, using `IntegrationBehaviour` to announce itself.
2. A rich domain event implementing `IAnnouncesIntegration` whose
   `to_integration()` returns a separate scalar twin, normally under an
   `Integration` subnamespace.

Treat published action names, constructor parameter names, and payload types as
cross-plugin contracts. Freeze or deliberately evolve both serialization
directions when another plugin subscribes.

WordPress consumers react with subclasses of
`TangibleDDD\Application\EventHandlers\IntegrationListener` registered under
their `Application\IntegrationListeners` service namespace. Its only policy is
`get_event_class()` plus `get_command()`.

## Read only the relevant details

- **Time and retries.** Decide [who owns the lifecycle](../../../docs/consumer-design-interview.md#choose-no-orchestrator-a-routine-or-a-longprocess).
  Keep a configurable routine's cursor in durable state. Give a long
  process one business story and steps named for business actions.
  Use the framework's timeouts, retries and compensation mechanisms.
  For WordPress check [process discovery](../../../docs/wiring-a-consumer.md#long-process-discovery).
- **Tracing.** Read [trace and Biography guidance](../../../docs/consumer-design-interview.md#plan-biography-and-trace-visibility).
  Use `Correlation::current()` inside a known scope and `peek()` when
  observing outside one. Reserve `within()` for a boundary restoring
  propagated context. Keep `#[Touches]` on the published integration
  record. Preserve historical `canonical_name()` on rename.
- **WordPress modules.** Follow the [module guide](../../../docs/consumer-modules.md)
  for service identity, boot order, process discovery and removal. Keep
  stateful services shared with the host and terminal resolution local.
- **Upgrades.** Check the target version's source, migration ledger and
  [modeling rules](../../../docs/modeling-rules.md) before adapting old
  examples. Never infer a current API from a historical plan.

## Workflow changes

Identify the intent, its supported behaviour configs, and who chooses their
order. Use a LongProcess when the steps commission separate commands.
Keep imperative handlers working. Where the installed version supports
[declared behaviours](../../../docs/declared-behaviours.md), test coverage
with BehaviourContract. Use a saved Saga plan when a run must retain its
original phase order. Test one old wait and one new run across the deployment.
Keep compatible readers on all workers.

When a phase waits for something, use
[`Saga::wait()`](../../../docs/declared-behaviours.md#wait-in-a-saga) where the
installed version has it. Do not keep a registry of who waits for what, and do
not release work items by hand. The waiting phase answers from the current
state and has no effects; an event is only a reason to ask it. State the time
limit, or `WaitLimit::none()`. In an older version, verify the wake belongs to
this wait before releasing items: a waiting status alone cannot prove what
changed.

## Before approving a write path

- Can another writer bypass the invariant?
- Does the producer decide a downstream consumer's policy?
- Could competing requests both succeed?
- Could replay repeat an irreversible operation?
- Would reloading current state lose a target needed for reversal?
- Is a provider report being treated as an authoritative decision?

For a risk that applies, use [consistency and recovery](../../../docs/consistency-and-recovery.md)
to choose a failure test.

## Finish checklist

- Confirm the installed version, host and actual middleware.
- Explain the decision owner, independent intent and most revealing failure test.
- Check every writer, transaction and event exception touched by the change.
- Verify wire compatibility at both ends, including pending deliveries.
- Run the applicable consumer tests and conformance checks. For wiring
  changes test the production container. Report what ran and any gaps.
