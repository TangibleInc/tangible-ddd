# Modeling rules

**Status:** CURRENT. Check host-specific registration and enforcement against the installed adapter.

This is the checkable list of rules a Tangible DDD consumer follows. Each rule
has a stable ID, the reason it exists, and how it is enforced. Humans read it
in review, coding agents read it before they write code, and static analysis
reports violations by the same IDs.

The [canonical agent skill](../.claude/skills/tangible-ddd/SKILL.md) explains
how to choose between the framework's constructs. This document states what
must hold once the choice is made. When they disagree, follow the source
order in the [documentation map](https://github.com/TangibleInc/tangible-ddd/blob/057472e173dc0f151f901efb98beb9b3fd8840c4/docs/README.md) and fix whichever is wrong.

## How to read a rule

| Field | Meaning |
| --- | --- |
| ID | Stable identifier, cited by tools and reviews. Never reused. |
| Rule | What must hold. |
| Why | The failure the rule prevents. |
| Enforced by | Where a violation is caught, from the list below. |

Enforcement, strongest first:

- **Runtime**: the framework refuses at runtime, whatever the consumer does.
- **Phan**: a plugin in `tangible/phan-ddd-plugins` reports it during static
  analysis. *Planned* means the rule is specified here but the check does not
  exist yet.
- **Conformance**: a framework test helper that a consumer runs in CI, such as
  `IntegrationConformance`.
- **Review**: judgment; checked by a human or a review agent using this
  document as the rubric.

A consumer adopting a new Phan rule fixes its existing violations. Where a fix
needs planning of its own, the violation goes into a Phan baseline with the
reason recorded next to it, and is fixed from there. New code never adds to a
baseline.

## Layers

A consumer's code sits under its namespace root (for example `Acme\Orders`)
in these layers:

| Layer | Namespace | Contains |
| --- | --- | --- |
| Domain | `<root>\Domain` | Aggregates, entities, value objects, domain events, domain services, repository interfaces |
| Application | `<root>\Application` | Commands, queries, their handlers, event handlers, integration listeners, long processes, application services |
| Infra | `<root>\Infra` | Repository implementations, persistence mapping, framework wiring |
| Adapters | everything else | The ways in: REST endpoints, admin screens, CLI commands, WordPress hook callbacks |

The framework fixes the first three names. A consumer names its adapter
namespaces in its local overlay (see [Consumer overlays](#consumer-overlays)).

A class is a **domain service** when it implements
`TangibleDDD\Domain\Services\IDomainService`. Where it lives inside the Domain
layer does not matter.

### DDD-L1: The domain depends on nothing outside itself

Code in the Domain layer references only the consumer's own Domain code, the
`TangibleDDD\Domain` contracts, `TangibleDDD\IncorrectUsage` (the programming
error any layer may throw, [ADR 0018](https://github.com/TangibleInc/tangible-ddd/blob/057472e173dc0f151f901efb98beb9b3fd8840c4/docs/adr/0018-incorrect-usage-is-an-error.md)),
PHP itself, and the pure libraries the consumer lists. It does not reference the consumer's Application, Infra, or
adapter code, WordPress functions or classes, or persistence libraries.

A **pure library** does its work in memory: it has no WordPress, I/O, or
persistence dependencies of its own (a rule evaluator or a validation
library, for example). The consumer lists the ones its domain uses in its
overlay and its layer configuration, so each one is a visible decision.

One exception: a **DTO factory**. A domain class may build itself from an
Application DTO in a static factory, `from_dto()` (with `from_dto_list()` or
`from_dto_collection()` for a list), as declared by `IDTOConstructible`. The
factory reads the DTO's fields and calls the class's own constructors or other
DTO factories; it calls no service, repository, handler, or WordPress
function. Application types appear in the domain only in these factories and
their `use` statements ([ADR 0020](https://github.com/TangibleInc/tangible-ddd/blob/057472e173dc0f151f901efb98beb9b3fd8840c4/docs/adr/0020-domain-classes-build-themselves-from-dtos.md)).

- **Why:** domain rules must be testable without WordPress or a database, and
  every other layer depends on the domain. A domain that reaches outward
  couples the most stable code to the least stable. A pure library keeps
  both properties, so using one does not break the rule. A DTO factory keeps
  the first property, since a DTO does no I/O, and costs a little of the
  second: a change to the DTO's fields changes the factory that reads them.
  Keeping the mapping next to the invariants it feeds is worth that.
- **Enforced by:** Phan (planned): an Application reference outside a DTO
  factory.

### DDD-L2: Within the domain layer, only domain services may use repositories

Aggregates, entities, value objects, and domain events never depend on a
repository or on another service. Domain services, the classes implementing
`IDomainService`, may depend on repository interfaces.

- **Why:** an aggregate protects the invariants of one consistency boundary
  using the state it holds. Loading other state belongs to the command handler
  or a domain service, inside the command's unit of work.
- **Enforced by:** Phan (planned).

### DDD-L3: Repository interfaces are domain contracts

A repository interface lives in the Domain layer and its signatures use only
domain types, scalars, and framework domain types. Its implementation lives in
Infra.

State the consistency a decision requires. Infra implements lock acquisition,
ordering, refresh, mapping and conditional writes. A repository persisting
an event-recording root also satisfies DDD-E1. A direct read projection
need not load an aggregate.

- **Why:** an interface that names a persistence type makes the domain depend
  on how it is stored, which DDD-L1 exists to prevent.
- **Enforced by:** Review and repository tests for consistency. Phan checks for type dependencies are planned.

### DDD-L4: The application layer does not depend on adapters

Application code references the Domain layer, the framework, and its own
layer. It does not reference adapter namespaces.

A query returns an application read model: a DTO defined in the Application
layer. Adapters serialize it or map it to their own format; they do not
define the types query handlers return.

- **Why:** the same use case must be reachable from REST, the CLI, a WordPress
  hook, or a test without dragging one transport's types into the others.
- **Enforced by:** Phan (planned).

### DDD-L5: Adapters go through the buses

Adapter code changes application state only by sending commands, and reads
it only by running queries. It never references a repository, and never calls
an aggregate's methods directly.

- **Why:** every application state change enters through the command bus,
  where correlation, audit, transactions, and event publication happen; a
  write that bypasses it bypasses all four. Reads go through queries so each
  use case has one entry point that every adapter shares and a test can call
  without a transport, and so adapters never hold the persistence objects
  that make a stray write one method call away.
- **Enforced by:** Phan (planned): no repository references in adapter code.

## Messages

### DDD-M1: One command, one intent

Review the actor, consent, authority and refusal for each branch. Starting
or resuming an attempt can serve one request. Registering an account under
new consent can require a separate intent even within one sign-in route.

A command handler, a self-handling command, and a synchronous domain event
handler never send a command. Same-transaction work is done directly through
aggregates, repositories, or domain services; later work starts from an
integration event.

- **Why:** a command that sends a command hides a second unit of work inside
  the first, and nests transactions and correlation in ways the middleware
  does not model.
- **Enforced by:** Runtime — `CorrelationMiddleware` throws
  `CommandDispatchedInsideCommand`, an `IncorrectUsage` (`\Error`), so a
  surrounding `catch (\Exception)` cannot hide it ([ADR 0018](https://github.com/TangibleInc/tangible-ddd/blob/057472e173dc0f151f901efb98beb9b3fd8840c4/docs/adr/0018-incorrect-usage-is-an-error.md)).
  `Intents::capture()` is a containment valve for our own entry points
  re-entered through foreign code, not a licence: a handler that sends a
  command itself is still a violation. A command such an entry point sends
  inside the window the act declares is captured as an intent, and the act must
  fulfil or reject each one before it ends
  ([captured intents](intents.md), [ADR 0019](https://github.com/TangibleInc/tangible-ddd/blob/057472e173dc0f151f901efb98beb9b3fd8840c4/docs/adr/0019-captured-intents.md)).
  Phan (planned) for the static case.

### DDD-M2: Queries only read

Query handlers and self-handling queries never send commands, record domain
events, or call repository write methods.

- **Why:** the query bus deliberately has no transaction, audit, or event
  publication. A write through it is invisible to all of them.
- **Enforced by:** Phan (planned) for commands and events; Review for
  repository writes, until repositories separate read and write methods.

### DDD-M3: Integration listeners translate, they do not decide

An `IntegrationListener` defines `get_event_class()` and `get_command()`, and
`get_command()` builds a command from the event's fields or returns `null`.
The listener has no other dependencies.

- **Why:** a listener runs outside any command's unit of work. A decision it
  makes from repository state is made without a transaction and without a
  trace step of its own. Put the decision in the command's handler, where the
  same data is read inside the unit of work.
- **Enforced by:** Phan (planned): no constructor dependencies.

### DDD-M4: A command's result is never domain state

`ICommandHandler::handle()` returns `void`. A paired handler implementing
`IReturningCommandHandler` may return a scalar or DTO receipt. Verify the
host propagates it. The receipt precedes synchronous reactions. Use a query
for state they produce. A self-handling command returns
`void`, or a scalar or DTO verdict used only to steer its transport. It never
returns a domain object, and no later domain step depends on its result.

- **Why:** a command is an intent, not a query. A result that domain code
  depends on couples two units of work that should be independent.
- **Enforced by:** the void interface, review of receipts and host tests for result propagation.

### DDD-M5: Atomic writes opt in to a transaction

A command whose aggregate writes and integration events must commit together
implements `ITransactionalCommand` with the stock wpdb or portable transaction middleware.

For a contested invariant identify every writer, including imports and
workers. Specify the constraint, conditional write or lock that prevents
two simultaneous acceptances. Check the connection, ordering and lifetime
through commit. Test competing writers at the point of contention.
See [consistency and recovery](consistency-and-recovery.md).

- **Why:** being on the command bus does not open a transaction. Without the
  marker, the aggregate can commit while its outbox record does not, or the
  other way round.
- **Enforced by:** Review. A consumer using custom transaction middleware
  tests its own opt-in rule.

### DDD-M6: Long processes coordinate, they do not publish

A `LongProcess` step returns commands, awaits, schedules, or checkpoints. It
never calls `ProcessRunner::start()`, and it never publishes an integration
event directly.

A later process begins instead when a step's command is handled, its domain
work announces a fact, and a process declaring `#[StartsOn]` on that fact
ignites. Processes therefore nest only implicitly, through facts; see DDD-J4.

- **Why:** a process is a lifecycle that waits and resumes. Events it
  published directly would bypass the commands whose domain work is meant to
  announce them, and a direct spawn would make the child's birth an
  un-audited side effect of a step. Routing through command and fact keeps
  every hop recorded and replay-safe via `ignited_by` dedup.
- **Enforced by:** Runtime for direct spawns — `ProcessRunner::start()` throws
  `ProcessStartedInsideProcess` when the ambient cause is a trajectory, and
  `ProcessStartedInsideCommand` when it is an act. Phan (planned): no
  references to `IIntegrationEventBus` in a `LongProcess`.

## Events

### DDD-E1: Aggregates record, repositories collect

Aggregates record domain events with `event()`. A repository method that
persists an aggregate hands its events to `EventsUnitOfWork::collect_from()`,
and a repository that persists aggregates receives `EventsUnitOfWork` in its
constructor.

Review [eventing lanes](eventing-lanes.md) for exceptions. A coordinator
without an aggregate owner may use `RaisesEvents` with a reviewed allowlist
entry. Reserve direct publication for transport fan-out. Review raw unit of
work recording separately. A class scan cannot establish ownership.

- **Why:** an event that is recorded but never collected is silently lost.
- **Enforced by:** `DDDAggregateEventCollectionPlugin` for collection,
  `IntegrationConformance::handler_raised_events()` and review for exceptions.

### DDD-E2: The events unit of work is never cached

`EventsUnitOfWork` is injected or resolved from the live container. It is
never stored in a static property or a static facade.

- **Why:** the middleware resets, seals, and drains one instance per command.
  A cached copy records into an instance nobody drains.
- **Enforced by:** Phan (planned).

### DDD-E3: A sealed unit of work admits only integration announcements

While synchronous handlers drain, only events implementing
`IAnnouncesIntegration` may be newly recorded.

- **Why:** prevents an unbounded cascade of plain domain events inside one
  command.
- **Enforced by:** Runtime.

### DDD-E4: An integration event's constructor is its wire schema

Constructor parameter names are payload keys, and values round-trip through
`integration_payload()` and `from_payload()`. Action names, parameter names,
and payload types are cross-plugin API: change them deliberately, in both
directions, with publisher and subscriber tests.

- **Why:** another plugin may be decoding the payload with an older or newer
  copy of the class.
- **Enforced by:** Conformance: `IntegrationConformance`.

### DDD-E5: Touches belong on the published record

`#[Touches]` goes on the integration record that is actually published, using
class references. An aggregate with recorded touches that is renamed overrides
`canonical_name()` to keep its historical name.

- **Why:** the router publishes the scalar twin and does not copy attributes
  from the source event, so touches on the wrong class never reach the
  Biography.
- **Enforced by:** Conformance: `IntegrationConformance`.

### DDD-E6: The receiving context owns its response

Publish a change the producer has authority to assert. Each independent
receiver translates the integration event into its own intent (DDD-M3).
Keep policy and retry decisions with the receiver. Preserve pending
deliveries when migrating producers. See [eventing lanes](eventing-lanes.md).

- **Why** — A license can expire while a second grant still permits access.
- **Enforced by** — Review and receiver tests with overlapping grants.

## Naming

These rules hold in every consumer. Formatting (indentation, spacing, brace
placement) is not among them: each project sets its own, in its overlay or a
formatter it runs.

Code written before these rules is renamed when it is next changed for another
reason, not in a sweep.

### DDD-N1: The model is snake_case

In the Domain and Application layers, methods, properties, parameters, and
variables are `snake_case`, private ones included. Classes, enums, and
interfaces are `PascalCase`, and interfaces start with `I`
(`IRenewalTrackerRepository`). Boolean questions are `is_*` or `has_*`.

Names are short and chosen with care. These are preferences, applied in
review:

- An accessor is a bare noun where the meaning is clear without `get_`:
  `status()`, `event_id()`, `last_error()`. Keep `get_` where the bare noun
  would be ambiguous, would read like a verb, or would break a family of
  existing names (`get_id()`, `get_by_*()`).
- A state change is named for its intent (`suspend()`, `roll_over()`) rather
  than `set_*`.
- Lookups are `find()` or `find_*()`; a keyed lookup ends in `_of()`
  (`version_of()`, `event_class_of()`).

- **Why:** the model is where the project's vocabulary lives, and the code an
  agent reads before writing more. One casing keeps it consistent; private
  helpers are where a second casing usually creeps back in. `snake_case` keeps
  the code in PHP's own idiom, and together with dropping prefixes that add
  nothing, it pushes toward fewer, shorter, more deliberate names.
- **Enforced by:** Review.

### DDD-N2: Infra and adapters follow the library they wrap

Code in the Infra layer and in adapters that implements or extends a
library's API uses that library's naming: a Doctrine connection or a Symfony
normalizer is `camelCase`, as its library is. Code there that wraps no
`camelCase` library (for example around `wpdb`) uses DDD-N1.

- **Why:** forcing the model's casing onto a library contract breaks the
  contract; forcing a library's casing onto everything else spreads it into
  code that has no reason for it.
- **Enforced by:** Review.

### DDD-N3: Inherited names are kept

A method that implements or overrides a signature from PHP or a library keeps
that name, in any layer: `offsetGet()`, `jsonSerialize()`, `getIterator()`,
Tactician's `getClassName()`.

- **Why:** the name is part of a contract the project does not own.
- **Enforced by:** PHP (a renamed method no longer implements the interface).

### DDD-N4: Handlers are found by name

A command is named `<Name>Command` in a namespace containing a `Commands`
segment, and its handler is `<Name>Handler` at the same path under
`CommandHandlers`. Queries follow the same pattern with `Query`, `Queries`,
and `QueryHandlers`. So
`Acme\Orders\Application\Commands\Billing\IssueInvoiceCommand` is handled by
`Acme\Orders\Application\CommandHandlers\Billing\IssueInvoiceHandler`.
Self-handling commands and queries have no separate handler.

- **Why:** `HandlerClassNameInflector` derives the handler's class name from
  the message's. A message outside that pattern has no handler the bus can
  find.
- **Enforced by:** Runtime, when the message is first dispatched.

## Judgment

These rules cannot be checked mechanically. Reviews apply them.

### DDD-J1: The construct matches the lifecycle

A handler can own the decision specific to its intent and use several
repositories. Keep shared invariants with their aggregate. Extract a
domain service when multiple intents need the same business operation
and no aggregate owns it. Dependency count alone proves nothing.

Choose between aggregate method, domain service, command, query, domain event,
integration event, behaviour routine, and long process by the table in the
[agent skill](../.claude/skills/tangible-ddd/SKILL.md#choose-the-construct).

- **Enforced by:** Review.

### DDD-J2: No abstraction only to rename

A new construct must change ownership, lifecycle, persistence, or execution
semantics. One that only renames a handler is removed.

- **Enforced by:** Review.

### DDD-J3: Unclear boundaries are settled before code

When authority, invariants, transaction scope, time boundaries, retry,
orchestration, or ownership is unclear, the model is agreed through the
[consumer design interview](consumer-design-interview.md) before
implementation starts.

- **Enforced by:** Review.

### DDD-J4: Implicit process nesting is reviewed, not assumed

Because a process can only begin from a fact (DDD-M6), a chain of processes
can form without any one of them naming another: a step's command announces a
fact, a second process ignites on it, and its own steps do the same. The
framework permits this and the trace records it faithfully.

Whether a given chain is sound composition or an accidental lifecycle is a
modeling judgment. Read it in the dashboard trace: depth nobody designed,
processes whose lifetimes overlap without a stated reason, or a chain no
single consumer can explain, are the signals to re-examine. Decomposition
across consumer boundaries is normally fine; depth accumulating inside one
consumer usually means one `LongProcess` is doing what one process should.

- **Enforced by:** Review.

### DDD-J5: Identify the decision owner

For a new or disputed boundary name the bounded context, its invariant,
the upstream information it accepts and who may change the decision.
Check what happens if a downstream system is unavailable.

- **Why** — Two contexts can share storage yet have different authority.
- **Enforced by** — Review of callers and competing writers.

### DDD-J6: Preserve the basis for consequential decisions

Distinguish a commitment, reported evidence and a revisable interpretation.
Keep source and time where material. Specify how stale, ambiguous or
contradictory evidence can change a decision. Choose storage to suit the
domain.

- **Why** — Receiving a notification proves receipt. Its claims can be stale.
- **Enforced by** — Review and tests with conflicting evidence.

### DDD-J7: Preserve historical scope and check current authority

Retain or recover the targets of earlier work when reversal is possible.
Recheck eligibility for a new action at delivery. Preserve the original
occurrence when recording history.

- **Why** — Today's policy may omit a resource that still needs cleanup.
- **Enforced by** — Review and tests for removed targets and later grants.

### DDD-J8: Establish retry safety at each failure boundary

For each retry identify the owner, work identity, proof of prior completion,
safe part to repeat and stop condition. Distinguish database rollback,
command replay, event redelivery and unknown external outcomes. Use the
[recovery guide](consistency-and-recovery.md) to choose failure tests.

- **Why** — Rolling back a local write cannot undo a remote operation.
- **Enforced by** — Review and failure tests at the applicable boundaries.

## Consumer overlays

A consumer may add rules for its own conventions (formatting, spelling,
folder layout, a persistence stack, its API format) in a thin local document.
It does not copy this one.

- Local rules use the consumer's own ID prefix, for example `LMS-A1`, so a
  report shows which document a rule comes from.
- The overlay names the consumer's adapter namespaces for DDD-L4 and DDD-L5,
  and the pure libraries its domain uses under DDD-L1. Listing a pure library
  applies DDD-L1 as written; it does not relax it.
- An overlay may make a rule here stricter. It never relaxes one; a consumer
  that cannot follow a rule records the violations in its Phan baseline and
  says why.
