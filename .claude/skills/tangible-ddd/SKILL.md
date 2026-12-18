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

The WordPress command chain is shown below.

```text
CorrelationMiddleware
  -> TransactionMiddleware
  -> IntentsMiddleware
  -> DomainEventsPublishMiddleware
  -> SelfExecutingCommandMiddleware
  -> CommandHandlerMiddleware
```

`IntentsMiddleware` (0.6.13) lets a handler wrap a call into foreign code in
`Intents::capture()` and fails the act if it leaves a captured command
undecided; see `docs/intents.md`.

The stock `TransactionMiddleware` opens a wpdb transaction only for a command
implementing `ITransactionalCommand`. A plain or self-handling command must add
that marker when its aggregate and outbox writes need atomic commit. For custom
Doctrine/PDO middleware, inspect and test the consumer's actual opt-in rule.

The query chain contains only the self-executing terminal followed by the
normal query-handler terminal.

## Event boundary

### Domain event

Extend `DomainEvent`, implement `payload()`, and record the event on an
aggregate with `event()`. The aggregate repository collects it into
`EventsUnitOfWork`; publication remains inside the command transaction.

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

## Correlation and tracing

`Correlation` is the runtime facade. `TraceContext` is the immutable propagated
value containing the correlation ID, current cause, and story sequence.

- Inside a guaranteed command/event/process scope, read
  `Correlation::current()`.
- When flat execution is legitimate, use `Correlation::peek()` to avoid
  minting a root merely by observing it.
- Use `Correlation::within($context, $work)` only when implementing a real
  boundary adapter that restores a propagated context. The framework's normal
  buses, outbox, listeners, and process runner already establish scopes.
- Do not store mutable global correlation state or manually copy IDs between
  ordinary handlers. Preserve the integration envelope instead.

Commands, integration publications, process starts/wakes, and workflow work
write causation edges into consumer-scoped records. The current dashboard trace
is scoped to one selected consumer. The v2 unified-trace direction can stitch
participants because correlation travels with integration events; it does not
require one shared audit table.

## Behaviour workflow routines

Use `BehaviourWorkflow` for a configurable sequence whose behaviour kinds,
work items, batching, retry, waiting, or forking are persisted. The current
runtime is deliberately paired with a consumer `WorkflowHandler` command
handler:

- `get_workflows()` selects persisted workflow aggregates for the command.
- `generate_work_items()` deterministically creates the step ledger.
- `execute_one()` enacts one configured behaviour, directly or through a
  domain service.
- `reschedule()` chooses the consumer's continuation mechanism.

Workflow state belongs in `BehaviourWorkflow` and its repositories. Handler
properties are request-local convenience, not durable session state. Do not
turn every retry, mail send, or internal behaviour into a nested command merely
because commands are the outer write boundary. The driving command owns one
workflow pass; the paired policy enactor performs the routine inside it.

Use a `LongProcess` instead when the lifecycle itself is developer-authored and
its purpose is to coordinate distinct commands over time.

## Long processes

A `LongProcess` is persistent lifecycle state, never a service resolved for
execution from the container. Protected step methods return `Result` values
containing typed lifecycle payload, commands, an await mechanism, scheduling,
or checkpoints.

- `#[StartsOn(Event::class)]` plus `from_event()` is the normal reactive start.
- `#[Awaits(Event::class)]` registers wake routes.
- `#[Compensates('step_name')]` associates compensation.
- Use `AwaitEvent` for one arrival and `AwaitAll` for durable fan-in.
- A process may return commands because coordinating separate units of work is
  its purpose. The resulting domain work announces any further integration
  events.

**When to use one.** A `LongProcess` is reserved for a flow that is a business
process you can give a good name, may span time (awaits, alarms, waits), and
makes sense to have all in one place, which is the `LongProcess` row of the
selection table above. Anything else is a single command, a listener, or a
behaviour workflow.

**Why a process, and why its step names matter.** A `LongProcess` keeps a
multi-step flow in one class, in order, instead of hiding it in an integration
event dance, where each listener works out from state where the flow is and the
story exists nowhere in the code. Having the flow in one place pays off even
when the step names are technical. Naming the steps in the business's words
makes it pay off more, because that one place then reads as the business story:

- **Steps are verbs in the domain's words**, and the method list reads as the
  story. Not `push_target` / `probe_target` / `settle_target`, but
  `add_app_to_annual_subscription`, `remove_app_from_monthly_subscription`,
  `grant_the_new_entitlement`, with
  `#[Compensates('add_app_to_annual_subscription')] take_app_back_off_annual`.
- **One process per business story.** A generic process covering subscribe,
  release, reversal, same-cycle plan change and cycle change is what forces
  generic "target/source leg" vocabulary. Split it.
- **Engine concerns are not steps** where the library has a mechanism:
  timeouts on the await (`timeout_seconds` and `on_timeout`; `within()` /
  `until()` on `AwaitAny`), retries on `#[RetryStep]`, idempotent external
  calls on an effect command, undo on `#[Compensates]`.

For retained and dumped Symfony containers, register process classes as
private discovery definitions tagged `ddd.long_process`. Call
`DDDCompilerPasses::register($container_builder)` after loading all service
resources and before `compile()` in development, tests, and production builds.
The pass materializes `LongProcessCatalog`; runtime registration reads the
catalog without constructing process objects or querying tags from a dumped
container.

## Touches and Biography

Annotate the integration record that is actually published with repeatable
`#[Touches(Op::Created|Updated|Deleted, AggregateClass::class, id: '...')]`.
The outbox/event bookkeeping projects these declarations into the consumer's
touches table. The dashboard Biography is a read model over those rows, not an
event store or write authority.

For a rich domain event that announces a separate scalar integration twin,
place `#[Touches]` on the twin. `EventRouter` publishes `to_integration()` and
does not copy attributes from the source event.

Use class references in code. If an aggregate with recorded touches is renamed,
override `canonical_name()` to preserve its historical at-rest name. Run
`IntegrationConformance` so invalid aggregate references or unresolved IDs fail
in CI rather than disappearing from Biography.

## Top-level consumers and modules

A top-level consumer owns a prefix, config, tables, container, workers,
migrations, and dashboard entry. It calls `TangibleDDD\WordPress\boot()` after
the winning framework initializes, normally at `plugins_loaded:10`.

A consumer module contributes a strict descendant namespace through a separate
compiled container while sharing its host's exact runtime identity. A sidecar
plugin is one packaging form. It calls `boot_module()` at
`plugins_loaded:30`, after the host is registered. Module runtime wiring runs
at `init:3`, after host hooks at `init:2`.

Module rules:

- Bind `IDDDConfig` with `ConsumerRegistry::config_for($host_prefix)`.
- Import the host's actual stateful middleware, outbox, unit of work, and
  `ProcessRunner` with `ConsumerRegistry::service_for()`. Do not construct
  lookalikes.
- Keep terminal command/query resolution and module dependencies in the module
  container.
- Compile the module's own `LongProcessCatalog`; `boot_module()` validates and
  registers its entries on the exact host runner.
- Never mutate a retained, compiled, or dumped host container.
- `ConsumerRegistry::all()` remains top-level only. Use `modules_for()` for the
  routing overlay.
- Before removing a module, drain, migrate, fail, or preserve compatibility for
  active process rows containing its class names.

Use the [consumer module guide](../../../docs/consumer-modules.md) for the exact
factory services, load order, failure modes, and dumped-container tests.

## Removed surfaces

Do not reintroduce old names found in historical plans:

| Removed surface | Current contract |
| --- | --- |
| `CorrelationContext` | `Correlation` facade plus immutable `TraceContext` |
| `CommandAuditMiddleware` | Audit is owned by `CorrelationMiddleware` |
| `AsyncWordPressActionHandler` | Integration event, listener, then command |
| `TransportEnvelope` | `IntegrationEnvelope` |
| WordPress-namespace consumer registry aliases | `TangibleDDD\Infra\Consumers` classes |
| Runtime tag scanning as the production path | Compiled `LongProcessCatalog` |

Historical docs may preserve these names as evidence. They are not migration
examples unless the current release ledger explicitly says so.

## Finish checklist

- Installed version and winning runtime copy verified.
- State-changing entry points use the command bus; query paths stay read-only.
- Commands that require the stock database transaction implement
  `ITransactionalCommand`; custom transaction gates are explicitly tested.
- Command, event, routine, and long-process boundaries match their lifecycles.
- Container YAML and every build path register the current middleware/catalog
  contracts.
- Integration wire changes have publisher and subscriber tests.
- Process discovery is tested against the actual dumped container, not only a
  `ContainerBuilder`.
- Consumer modules preserve host object identity and never appear as a second
  persistence consumer.
- Consumer suite, framework conformance, migrations, and dashboard smoke pass.
- No new violations of the [modeling rules](../../../docs/modeling-rules.md):
  the consumer's Phan baseline did not grow.
