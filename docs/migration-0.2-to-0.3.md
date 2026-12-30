# Consumer release and migration ledger — through 0.6.14

> **Status: CURRENT RELEASE LEDGER.** The filename is retained for inbound
> links. Read the entry for every version between the consumer's installed
> package and its target, then verify against the target source and tests.

The framework can move ahead of Cred, Datastream, LMS, and Quiz; each consumer
migrates on its own schedule, but WordPress loads one winning Tangible DDD copy
for the whole request. A newly bundled version must therefore remain compatible
with every plugin on the same site, not only the plugin that carries it.

The earliest entries preserve their contemporaneous migration language. In
particular, the old rule that 0.2.x changes were additive was true for that
release line; later flag-day and shim-purge entries supersede it.

---

## 0.6.1 correctness rider — seal keys on IAnnouncesIntegration

**Mandatory for consumers: NOTHING** — a correctness fix, fully additive.

The per-command seal (`EventsUnitOfWork::record()`) rejected any post-seal
event that wasn't an `IIntegrationEvent`. That was written pre-0.2.0, when
`IIntegrationEvent extended IDomainEvent` — so it meant "let integration-capable
domain events through the seal." The 0.2.0 taxonomy split **severed**
`IIntegrationEvent` from `IDomainEvent` and made `IAnnouncesIntegration` the
raisable "integrable" marker (`IIntegrationEvent` became the scalar twin/record
contract), but the seal condition was left testing `IIntegrationEvent` —
silently narrowing the exemption to self-publishers and wrongly rejecting
**twin-style announcers** (a fat domain event implementing `IAnnouncesIntegration`
whose `to_integration()` returns a separate scalar twin) raised in a sealed
context.

The seal now keys on **`IAnnouncesIntegration`** (the `IIntegrationEvent` clause
in the `AlreadyIntegrated`/`PublishedFacts` re-raise guard is unchanged — that's
a different concern). This mirrors `EventRouter`'s routing gate: **raised past
the seal ⟹ routed to the bus.** It vindicates the twin pattern — a fat
`IAnnouncesIntegration` domain event with a scalar twin is now first-class
raisable in a sealed drain, no self-publisher conversion required.

This correction ships in 0.6.1 alongside compiled `LongProcess` catalog
support. It is independent of the 0.6.2 consumer-module capability.

---

## 0.2.4 (shipped 2026-07-18)

**Mandatory, already done for cred + datastream** (master merges 8fa27f7 /
57f98e2):

- Handlers must not `runner->start()` (throws `ProcessStartedInsideCommand`)
  — announce a fact, give the saga `#[StartsOn]` + static `from_event()`.
- Commands must not dispatch commands in-band (`CommandDispatchedInsideCommand`).
- ⚠️ **lms/quiz still pinned at 0.2.1**: three sync handlers dispatch
  in-band (SeedDefaultMentorOnUserEnrolled, RevertEnrollmentOnProgressionReverted,
  CompleteEnrollmentOnProgressionCompleted) and would fatal on the throw.
  **No 0.2.4+-carrying deploy to any box hosting lms** — the version-manager
  loads the newest copy process-wide; composer pins do not protect shared
  installs. Their migration (each a real design decision, not mechanical) is
  the prerequisite for everything below reaching lms boxes.

## 0.2.5 (branch fix/0.2.5)

**Mandatory: nothing.** Suites verified green for cred (300) and datastream
(239 + known BootstrapTest) against the full branch on 2026-07-19.

**Behavioral (automatic, no consumer code):**

- Causation is scoped, not one-shot: every command a listener dispatches now
  records the draining event as causation (fat-listener hole closed).
- `ProcessRunner::start()` inside a drain absorbs the armed event as
  `ignited_by_event_id` (manual starts stop minting false roots).
- New throws: `ProcessStartedInsideProcess` (steps must not spawn — spell it
  step → Command → Fact → `#[StartsOn]` child) and
  `FactPublishedInsideProcess` (steps must not announce — return
  `Result(commands: [...])`). Both consumers verified clean.

**Optional modernizations (each independent; do them whenever a consumer is
next touched, or never — but ALL become mandatory at 0.3):**

1. `TransportEnvelope` → `IntegrationEnvelope` (datastream already migrated:
   1159afd; deprecated alias covers everyone else).
2. Old registry names `TangibleDDD\WordPress\ConsumerRegistry` /
   `ConsumerHandle` / `NoConsumerOwnsClass` → `TangibleDDD\Infra\Consumers\*`
   (alias stubs cover; no consumer references them directly today).
3. **Stamp collapse** — delete the eight stamped classes, in any order:
   - `Application/Commands/Command.php` + `Queries/Query.php`: delete the
     `container()` override first (trait default = registry), then the base
     itself once subclasses are repointed — or hollow-shim and leave.
   - `Domain/Events/DomainEvent.php` + `IntegrationEvent.php`: same recipe;
     `Event::prefix()` now defaults to `owner_of(static::class)->prefix()`.
   - `Domain/Shared/JsonLifecycleValue.php` + `DirectJsonLifecycleValue.php`:
     repoint VOs to the framework classes; the renderer resolves from the
     owning consumer's container automatically (never load-bearing).
   - `di/HandlerClassNameInflector.php`: delete; bind
     `tactician.class_name_inflector` to
     `TangibleDDD\Application\CQRS\HandlerClassNameInflector` (byte-identical
     convention).
   - `Infra/Config.php`: optionally replace with
     `new TangibleDDD\Infra\DDDConfig(prefix:, namespace_root:, version:)`
     in the boot declaration + a parameterized `DDDConfig` service in
     services.yaml (see the scaffolder's current templates for the exact
     shape). Keeping a hand-written config stays legal forever.
   - **Boot with an explicit `namespace_root`** (DDDConfig ctor arg or
     boot() param). Until then the root derives from the stamped Config
     class's namespace — which stops working the moment that class is
     deleted, so root-first, delete-second.
4. Fresh consumers: `wp ddd init` now emits zero classes — membersync and
   later arrivals start on the collapsed shape natively.

## 0.3 (flag-day — spec: docs/0.3-trace-context.md)

Everything above stops being optional, plus the metamodel break. Running
list of consumer-visible debts (append as 0.3 work lands):

- [x] Alias stubs die: `TransportEnvelope`, `TangibleDDD\WordPress\
  ConsumerRegistry`/`ConsumerHandle`/`NoConsumerOwnsClass`. DONE in 0.4.0
  (fleet grep was already clean).
- [x] `restore_context()` replaced by unwrap + scope composition (0.4.0); any raw
  `add_action` integration hook doing manual ceremony must move to the
  helpers (consumers using `integration_action()`/`IntegrationListener` are
  untouched — the helpers absorb the change).
- [x] `stamp_journey()` and the mutable journey slots are GONE (0.3 lane 5).
  Resolution was gentler than predicted: `$event->correlation_id()` /
  `event_id()` survive as deprecated READ-ONLY accessors backed by
  PublishedFacts (null on fresh/hydrated instances; populated at publish) —
  the fleet's tests pinned exactly that contract, no consumer changes.
  RESOLVED in the 0.4.0 sweep: the accessors are deleted; fleet tests read
  `PublishedFacts::id_of()` (the guard's ledger) instead.
- [x] `CorrelationContext` dissolved (0.3 lane 4), then DELETED in 0.4.0 —
  the three shim caller lanes (consumer `get()` reads, `restore_context()`
  writers, test `command_id()`) were repointed to
  `Correlation`/`TraceContext`/`IntegrationEnvelope::trace_context()` in the
  same sweep (cred + datastream; lms/quiz deferred with their pin).
- [ ] lms handler migration (see 0.2.4) is a hard prerequisite: 0.3 requires
  all consumers on ≥0.2.4 semantics.
- [x] **Drop `@CommandAuditMiddleware` from tactician.yaml chains** (0.3
  lane 1, 2026-07-19): the audit record moved into the act bracket
  (CorrelationMiddleware). DONE in 0.4.0 — the class is deleted; cred and
  datastream chains repointed; lms/quiz chains keep the line until their
  pinned 0.2.1 copy is migrated (it is load-bearing there).

## 0.4.0 (shipped 2026-07-19 — THE SHIM PURGE)

Every deprecated surface the 0.3 dissolution left standing is deleted.
**Mandatory for consumers — a plugin still referencing any of these fatals
at boot (container compile) or at call time:**

- `CorrelationContext` — class GONE. Reads become facade reads
  (`Correlation::current()->correlation_id` where a scope is guaranteed,
  `Correlation::peek()?->correlation_id ?? Uuid::v4()` in fallbacks);
  drop its `services.yaml` registration.
- `CommandAuditMiddleware` — class GONE. Remove from `tactician.yaml`
  chains (the bus chain starts with CorrelationMiddleware) and from
  `services.yaml`.
- `IntegrationEnvelope::restore_context()` — method GONE. Compose
  `Correlation::within($envelope->trace_context()->for_fact(...), $body)`
  (datastream's `DeliveryOutboxPublisher` is the reference).
- `TransportEnvelope` + `TangibleDDD\WordPress\ConsumerRegistry`/
  `ConsumerHandle`/`NoConsumerOwnsClass` alias stubs — GONE; import
  `IntegrationEnvelope` / `TangibleDDD\Infra\Consumers\*`.
- `infrastructure_action()` callbacks now run inside a real facade scope
  (carried correlation + causation as the ambient Cause); no legacy statics
  are armed. Consumers of the helper need no changes.

Done in lockstep 2026-07-19: **cred** (8e772be) and **datastream** (8518b8f)
repointed on their masters. **lms/quiz NOT migrated** — pinned to ddd 0.2.1
where these classes are load-bearing; their repoints fold into the
already-scheduled lms handler migration (0.2.4 prerequisite + these purge
items, one pass).

Second wave (same sweep, owner ruling "afuera"): the deprecated read-only
`correlation_id()`/`event_id()` accessors on IntegrationBehaviour are GONE
(consumer tests read `PublishedFacts::id_of()` — cred's ten per-event tests
and datastream's DeliveryEscalationTest repointed); `PublishedFacts` shrank
to instance → event_id (the `correlation` field existed only for the dead
accessor). Also deleted: `AsyncWordPressActionHandler` (deprecated 0.2.0,
zero subclasses fleet-wide), `ProcessRunner::register()` (no-op; its
LongProcess validation moved inline into the then-current runtime tag
discovery, which throws on a mis-tag), and the internal
`extract_correlation()` helper (ceremonies
unwrap inline; the list/assoc spread contract is pinned through
`integration_action()` itself). `Cause::causation_type()` stays by ruling
(columns outlive fashions).

**Deploy rule:** the first 0.4.0-carrying deploy to a shared box must carry
BOTH repointed cred and datastream (version-manager loads the newest ddd
copy process-wide — an unrepointed neighbor fatals). The standing "nothing
0.2.4+ to lms boxes" rule already covers lms.

## 0.5.0 (the touches lane — spec appendix 9, declared write-set)

**Mandatory for consumers: NOTHING.** Fully additive: the `{prefix}_touches`
table auto-installs via schema v6 on the migrations lane; unannotated
events behave exactly as before (no touches key in the audit JSON, no rows).

**Optional modernization:** annotate lifecycle-declaring events —

    #[Touches(Op::Created, License::class, id: 'license_id')]

Class refs, not strings (IDE/PHPStan via class-string<Aggregate>); `id:`
optional when the `{canonical_name}_id` convention holds. ⚠️ On the first
RENAME of an annotated aggregate class, pin `canonical_name()` to the
historical string (at-rest names outlive class names). The conformance
scan consumers already run validates declarations automatically (bad
aggregate ref or unresolvable id = suite failure). Coverage is opt-in and
grows organically — the biography is only as complete as the annotations
(the declared-side blindness is by design; the observed collector is a
separate, unbuilt decision).

### 0.5.1 (integrity fixes — codex audit)

Mandatory: nothing. Twin-style consumers (cred): stamp the TWIN (the
announced record). The old source-event fallback applied to the 0.5.1 harvest
lane only and is superseded by 0.5.2: once harvesting moved to the outbox bus,
only the published integration record is inspected. Framework-only fix: the
shared query-bus yaml dropped the act bracket (consumer yamls were already
clean — verify yours has no CorrelationMiddleware in tactician.query_bus).

### 0.5.2 (the harvest moves to the bus)

Mandatory: drop the hand-listed `arguments:` from your
`OutboxIntegrationEventBus` wiring (ctor gained IDDDConfig — autowire
handles it; cred/ds already updated in lockstep). Gains: announce-lane
facts get biography rows; twins index with no association machinery;
touches write independent of the audit toggle.

### 0.5.3 (no duplication)

Mandatory: nothing. The audit events JSON is a name roster again; touches
live only in `{prefix}_touches` — join on `command_id`.

## 0.6.0 (RELEASED — self-handling commands AND queries + loader identity fix)

**Loader identity fix (fleet-relevant, zero consumer action):** since 0.2.5
every release's copy registered itself into the version-negotiation loader
under the frozen key `'0.2.4'` (and the frozen function slugs `_0_2_4`), so
"newest copy wins" silently degenerated to "first-loaded wins" among any set
of 0.2.5–0.5.x copies. 0.6.0 registers as `'0.6.0'` with `_0_6_0` slugs, and
`LoaderIdentityTest` now asserts header == constant == register literal ==
slugs — a release with stale identification can no longer pass its own suite.
Deploy note: a 0.6.0 copy correctly outranks every earlier copy INCLUDING the
mislabeled 0.2.5–0.5.x ones (0.6.0 > 0.2.4); boxes mixing only 0.2.5–0.5.x
copies (no 0.6.0) remain load-order-dependent until upgraded.

**Mandatory for consumers: NOTHING.** Fully additive and opt-in. The
command/handler and query/handler two-class shapes stay 100% legal — a plain
command or query still routes to its convention-named handler exactly as
before. Nothing to migrate, nothing deprecated.

**⚠️ THE CONSUMER-ROUTING FIX (if you read the earlier branch state):** as
first built, `SelfHandlingCommand` extended the framework's self-consumer
`Command` base — whose `container()` override pins
`TangibleDDD\WordPress\SelfConsumer\di()`. A CONSUMER command extending the
base would therefore have dispatched through the FRAMEWORK's bus and resolved
its handle() deps from the framework's container, where consumer services do
not exist. Fatal. The base no longer pins the self-consumer container: it is
a standalone `abstract class SelfHandlingCommand implements ICommand { use
CommandBusAware; }`, so `container()` falls through to the trait's registry
default (0.2.5c) — `ConsumerRegistry::owner_of(static::class)->container()` —
and a consumer's self-handling command rides its OWN bus and container.
`SelfHandlingQuery` was born with the same shape (QueryBusAware's identical
default). No consumer ever shipped against the pinned state; nothing to do.

**What shipped:**

- `SelfHandlingCommand` — the command carries its own
  `protected function handle(...$deps)`; `SelfExecutingCommandMiddleware`
  slotted into the command onion immediately before
  `tactician.middleware.command_handler` (so self-handling commands still get
  the act bracket, transaction middleware, and domain-event publishing; the
  stock middleware opens a database transaction only when the command also
  implements `ITransactionalCommand`).
- `SelfHandlingQuery` (additive, opt-in) — the read-side twin. The SAME
  middleware (explicit union check, no new marker interface) is slotted into
  the QUERY bus immediately before `tactician.middleware.query_handler`, and
  is terminal for a self-handling query. THE ASYMMETRY IS THE POINT: a
  command's handle() stays void-by-default (the receipt rule); a query's
  handle() RETURNS the read result — returning data is what a query is. The
  query chain stays read-shaped: no CorrelationMiddleware, no act bracket.

The framework's own `di/tactician.yaml`, `self/tactician.yaml` (which gained
its first query lane with this), and the scaffolder's tactician template
already carry both slots. Consumers who ran the scaffolder BEFORE 0.6.0 and
want the feature add three lines to their `di/tactician.yaml`:

    League\Tactician\CommandBus:
      arguments:
        - '@TangibleDDD\Application\Correlation\CorrelationMiddleware'
        - '@TangibleDDD\Application\Persistence\TransactionMiddleware'
        - '@TangibleDDD\Application\Events\DomainEventsPublishMiddleware'
        - '@TangibleDDD\Application\CQRS\SelfExecutingCommandMiddleware'   # add
        - '@tactician.middleware.command_handler'

    tactician.query_bus:
      class: League\Tactician\CommandBus
      public: true
      arguments:
        - '@TangibleDDD\Application\CQRS\SelfExecutingCommandMiddleware'   # add
        - '@tactician.middleware.query_handler'

      # add (explicit @service_container — not autowired by type):
      TangibleDDD\Application\CQRS\SelfExecutingCommandMiddleware:
        arguments: ['@service_container']

(Consumers without `_defaults: autowire` must register the service explicitly
as shown; those with it still want the explicit `@service_container` argument.)

**Optional modernization:** collapse a thin, single-dependency
command/handler pair into one class —

    final class RecordThing extends SelfHandlingCommand {
      public function __construct(private readonly int $thing_id) {}
      protected function handle(ThingRepository $repo): void {
        $repo->touch($this->thing_id);
      }
    }

— and the query twin —

    final class FindThing extends SelfHandlingQuery {
      public function __construct(private readonly int $thing_id) {}
      protected function handle(ThingReadModel $things): ?ThingView {
        return $things->find($this->thing_id);
      }
    }

    $view = (new FindThing(42))->send();

`handle()`'s params are method-injected from the container by reflection;
`protected` keeps it uncallable except by the middleware. A COMMAND's
`handle()` stays VOID by default (the receipt rule) — it MAY return a
scalar/DTO verdict for transport steering, MUST NOT return domain objects,
and nothing downstream may depend on the return. A QUERY's `handle()` returns
the read result, and `send()` hands it back — no receipt rule for reads. Keep
the separate-handler shape for dependency-heavy handlers; it is not going
away.

## 0.6.1 (compiled LongProcess catalog compatibility patch)

0.6.1 makes the existing `ddd.long_process` contract work in Symfony
`PhpDumper` containers. A dumped runtime container has no service definitions
or `findTaggedServiceIds()`, so 0.6.0 silently skipped `#[Awaits]` and
`#[StartsOn]` registration there even when the same process worked against a
development `ContainerBuilder`.

0.6.1 also corrects the event-unit-of-work seal after the 0.2 taxonomy split.
The sealed drain now admits every domain event implementing
`IAnnouncesIntegration`, including a rich event that announces a separate
scalar twin. The old `IIntegrationEvent` check admitted self-publishers but
incorrectly rejected twin-style announcers. This is an additive correctness
fix; consumers do not need to change their event classes.

Consumer facades must still resolve the live container-managed
`EventsUnitOfWork` rather than cache it statically. A stale cached object is a
separate consumer wiring bug: middleware may reset and seal one instance while
the facade records into another.

0.6.1 also corrects the scaffolder's main-plugin snippet. The Tangible DDD
loader registers copies at `plugins_loaded:0` and initializes the winner (its
class autoloader plus `TangibleDDD\WordPress\boot()`) at priority 1. Requiring
the generated `ddd-wordpress/di/index.php` immediately from a plugin file can
therefore fatal before either `DDDCompilerPasses` or `boot()` exists. Fresh
scaffolds wrap that require at `plugins_loaded:10`; existing consumers already
using a priority-10 bootstrap need no change:

    add_action('plugins_loaded', static function (): void {
        require_once __DIR__ . '/ddd-wordpress/di/index.php';
    }, 10);

**Mandatory for consumers that compile or dump a container:**

1. Require `tangible/ddd:^0.6.1` after the tag is published.
2. Register `DDDCompilerPasses` after loading YAML and before `compile()` in
   every development, integration-test, and release-build construction path:

       use TangibleDDD\Infra\DependencyInjection\DDDCompilerPasses;

       $loader->load('tactician.yaml');
       $loader->load('services.yaml');
       DDDCompilerPasses::register($container_builder);
       $container_builder->compile();

3. When the consumer has processes, register its namespace as discovery-only
   definitions and retain the framework tag rule:

       services:
         _instanceof:
           TangibleDDD\Application\Process\LongProcess:
             tags: ['ddd.long_process']

         Acme\Application\Process\:
           resource: '../../ddd-src/Application/Process'
           autowire: false
           shared: false
           public: false

The compiler pass validates and de-duplicates class names, carries legacy
`awaits:` tag attributes into a public `LongProcessCatalog`, and never resolves
a process definition. At runtime `register_hooks()` prefers the catalog and
reflects `#[Awaits]`/`#[StartsOn]`; retained `ContainerBuilder` consumers with
no compiler pass still use the public `register_processes_from_container()`
fallback. Runtime/late side-plugin registration is not part of 0.6.1 and is
reserved for 0.6.2.

**Post-tag rollout order:**

1. Publish Tangible DDD `v0.6.1`.
2. Register the passes in Cred and Datastream, make their process definitions
   private, update dependency metadata, and replace the local `0.2.9999`
   version with `0.6.1`.
3. Register the passes in LMS/Quiz development, integration-test, and shared
   `bin/build-php` release compilation. Do not add empty Process resources
   until either plugin introduces its first process.
4. Update LMS/Quiz constraints and lockfiles against the published tag.
5. Rebuild both production containers and verify their catalogs with
   `WP_DEBUG=false`; generated containers remain uncommitted artifacts.

## 0.6.2 (consumer modules)

0.6.2 depends on the compiled-catalog behavior introduced in 0.6.1. It adds a
supported way for separately deployed code to define host-native commands,
queries, events, listeners, and `LongProcess` types without mutating the host's
compiled container or creating another persistence identity.

**Mandatory for existing consumers: nothing** unless the consumer will host a
module. Existing top-level consumers continue to own their own config,
container, tables, workers, migrations, and dddash entry.

**New public surfaces:**

- `TangibleDDD\WordPress\boot_module($host_prefix, $namespace_root, $di_getter)`
- `ConsumerRegistry::consumer($prefix)`
- `ConsumerRegistry::config_for($prefix)`
- get-only `ConsumerRegistry::service_for($prefix, $service_id)`
- `ConsumerRegistry::add_module(...)`
- `ConsumerRegistry::modules_for($host_prefix)`

`ConsumerRegistry::all()` remains the top-level consumer list. Module routes
participate in longest-root `owner_of()` resolution but do not become another
dashboard consumer, table prefix, migration lane, or worker set.

**Mandatory for a module-capable host:**

1. Require `tangible/ddd:^0.6.2` once the release is available.
2. Use `boot()` after the framework winner initializes and before
   `plugins_loaded:30`; priority 10 is the generated convention. A host that
   first announces itself through `register_hooks()` at `init:2` is too late.
3. Keep the 0.6.1 `DDDCompilerPasses` registration in every retained and
   dumped-container build path.
4. Expose every stateful service imported by released modules under a stable
   public service ID. The command transaction service is host-specific: LMS
   and Quiz use Doctrine middleware, while stock wpdb consumers use the
   framework transaction middleware.
5. Contract-test the actual dumped host container and those exact public IDs.

**Mandatory for the module/sidecar:**

1. Bundle a compatible 0.6.2 copy and load its Composer autoloader from the
   plugin file so it participates in version negotiation at
   `plugins_loaded:0`. Do not autoload framework runtime classes before the
   winner initializes at priority 1.
2. Build a separate module container, bind `IDDDConfig` through
   `ConsumerRegistry::config_for($host_prefix)`, and call `boot_module()` at
   `plugins_loaded:30` with a strict descendant namespace root.
3. Import the host's exact correlation, transaction, event-publication,
   unit-of-work, outbox, and process objects through `service_for()`. Keep only
   terminal command/query resolution and module application services local.
4. Register `DDDCompilerPasses` in the module build. Private
   `ddd.long_process` definitions compile into its `LongProcessCatalog`.

Module runtime wiring occurs at `init:3`, after host hooks at `init:2`.
Listeners are eagerly constructed from the module container. A non-empty
module catalog is validated and registered on the host's exact
`ProcessRunner`; the host catalog/container are never changed. Identical class
and tag metadata are de-duplicated, while conflicts fail before that module's
listeners or process callbacks run. Missing or empty catalogs are valid for
modules without processes.

**Operational warning:** persisted process rows contain the module process
FQCN. Before deactivating a sidecar or renaming one of its processes, drain,
complete, fail, migrate, or preserve compatibility for every non-terminal row
and its scheduled callbacks. Version 0.6.2 does not automate that migration.

See [Consumer modules](consumer-modules.md) for complete bootstrap, bridge,
routing, dump, failure, and deactivation contracts.

## 0.6.3 (eventing hardening)

The eventing-lanes doctrine lands as enforceable surface (see
[eventing-lanes.md](eventing-lanes.md) for the three raising lanes).

**Mandatory for existing consumers: nothing at require-time** — all additive.
But any consumer adopting 0.6.3 SHOULD, in the same change:

1. Kill consumer-local static event facades. The unit of work is
   container-managed state; adopt `RaisesEvents` (`$this->event()`) with an
   injected `EventsUnitOfWork` instead. `WorkflowHandler` gained an optional
   trailing `?EventsUnitOfWork $events_uow = null` constructor parameter for
   its subclasses.
2. Wire the conformance fences into the consumer suite:
   `IntegrationConformance::pull_events_violations($src)` (absolute — the
   harvest verb is framework-only) and
   `IntegrationConformance::handler_raised_events($src, $allowlist)` (every
   handler-level raise is a reviewed allowlist entry).
3. Heal hydration-records-on-construction: gate birth events on identity
   (null id ⇒ occurrence; persisted id ⇒ load records nothing), or use a
   hydrate-silently door where application code legitimately constructs WITH
   an id to update. `PersistsAggregatesRepository::save()` is now `final`
   (persist → collect_from).

**New public surfaces:** `RaisesEvents`, the two `IntegrationConformance`
fences above, `FactDeliveredUnheard` (infrastructure event fired when an
outbox delivery finds zero listeners — outbox/integration lane ONLY; unheard
DOMAIN moments are not a pathology and get no flag).

Reference adoptions: cred PR #9 (facade removal + fences + `HydratesSilently`),
datastream PR #5 (identity-gated `CapturedEvent::occur()`).

## 0.6.4 (act lane reaches domain-event handlers and self-handling commands)

`WordPressActionHandler` now mirrors `WorkflowHandler`: it uses `RaisesEvents`
and accepts an optional trailing constructor parameter
`?EventsUnitOfWork $events_uow = null`, exposed via `events_uow()`. A
synchronous domain-event reaction can record follow-on facts mid-drain (the
seal admits `IAnnouncesIntegration`; drain-until-empty routes them to the
outbox in the same transaction) without wiring the trait plumbing itself.

`SelfHandlingCommand` carries the lane too — with zero declaration:
`SelfExecutingCommandMiddleware` attaches the owning consumer's live
`EventsUnitOfWork` (the same instance it method-injects from) before invoking
`handle()`, so any self-handling command body may `$this->event()` a
coordination fact. Queries never receive it: reads must not record.
Because the trait arrives invisibly (no per-file `RaisesEvents` mention),
`IntegrationConformance::handler_raised_events()` now also scopes
`Application/Commands/` paths — a raising self-handling command needs an
allowlist entry like any other handler raise.

**Mandatory for existing consumers: nothing.** Subclasses calling
`parent::__construct()` bare keep working; `$this->event()` without a unit of
work throws a `LogicException` naming the raiser rather than dropping the
moment. All raise sites remain subject to the `handler_raised_events`
allowlist fence.

Reference adoption: datastream's `MatchSubscriptionsOnCapture` (the
`EventReadyForDelivery` fan-out, converted from direct bus publication to
self-publishing moments in datastream PR #6).

## 0.6.5 (workflow meta side table — schema v7)

Workflow meta moves out of the `behaviour_workflows.meta` JSON column into a
side table `{prefix}_behaviour_workflows_meta` (WP-meta idiom: `meta_id` PK,
`id` = workflow id, `meta_key`, `meta_value`; one row per key, values
stringly-typed at rest, non-scalars stored as JSON text). The shape matches
cred's long-standing side table on purpose: the owner ruling (2026-07-24) makes
the meta *table* canonical rather than the JSON column, so cred's legacy
repository can eventually rebind to the stock repository with zero data
movement.

Schema migration v7 creates the table and idempotently pivots existing JSON
meta into rows on each consumer's next `admin_init`/`init`. The JSON column
stays (migrations are never destructive) but is write-dead: the stock
repository nulls it on save and hydrates meta from the side table, falling
back to the column only for rows with no meta rows at all (unbackfilled
pre-v7 data).

Doctrine reminder enforced by the stock writer: identity lives on the
row/envelope/scope — `correlation_id` is a stamped column and is never
duplicated into meta (cred's legacy writer does this; treat those rows as
residue, not a contract).

The dashboard `WorkflowQuery` reads meta from the side table when present and
orders by `COALESCE(NULLIF(updated_at, zero-date), created_at)` — legacy cred
rows all carry zero-date `updated_at` (its writer omitted the column; fixed
cred-side in 97ae750) and previously collapsed the recency sort.

**Mandatory for existing consumers: nothing.** The migration self-applies per
consumer prefix; reads fall back for unbackfilled rows. Consumers that query
the JSON column directly (none known) must switch to the side table.

## 0.6.6 (an absent plugin is a survivable condition)

Wire-time resolution no longer assumes every referenced consumer booted. A
cross-plugin integration listener or long process names an event class owned by
another plugin; deactivate that plugin and its namespace root is no longer
registered, so resolving the hook name threw `NoConsumerOwnsClass` — from inside
`wp-settings.php`, taking down every request including wp-admin, with no
recovery screen.

Listeners and processes wire at `init` priority 3, *after* every active plugin
has registered, so a root that cannot be resolved at that point belongs to a
plugin that is absent, not one that is late. Such an event can never be
published, so the only correct response is to skip the registration.
`IntegrationHookName::resolve()` holds that rule once for all three wire-time
paths: `integration_listener`/`integration_action`, process ignition
(`register_start`) and process resume (`register_event`). Skips are logged once
per event class, so absence stays visible rather than silent.

The publish path is deliberately untouched: recording an event whose consumer
never booted is still a bug and still throws. This release only makes *wiring*
tolerant, never writing.

Dashboard: the TangibleDDDash screen now renders without foreign admin notices
(`in_admin_header`, screen-gated to `tools_page_tangible-dddash`). Unrelated
plugin nags carry no operational meaning on an instrument surface and displace
the readouts. Every other admin screen is unaffected.

**Mandatory for existing consumers: nothing.** Behaviour only widens: wiring
that previously fataled now skips and logs. Consumers that relied on the fatal
as an activation-order alarm should watch the log line instead.

## 0.6.7 (typed lists move to the domain; modeling rules)

`TypedList`, `IntList` and `StringList` move from `TangibleDDD\Infra\Shared` to
`TangibleDDD\Domain\Shared`. They are plain in-memory collections, and the
[modeling rules](modeling-rules.md) do not let domain code depend on
infrastructure (DDD-L1). The framework's own `WorkItemList` broke that rule by
extending the old class.

The old names remain aliases of the new classes, so a plugin that has not
migrated keeps working against this release. Each new class registers its
alias when it loads, so type hints, `instanceof` and `catch` with an old name
hold even when nothing has referenced the old name yet. Subclasses declared
with an old parent keep working and are instances of the new class.
`TypedListOldNamespaceTest` checks all three in separate processes.

**Mandatory for existing consumers: nothing.** Migrate by replacing the
namespace in `use` statements and parent classes. A consumer that does so must
require this release or later, because older framework copies only have the
old names. The old names are deprecated and will be removed in a future
breaking release.

Documentation: [modeling rules](modeling-rules.md) is new, a checkable list of
the rules a consumer follows, each with a stable ID (`DDD-L1` and so on) and
how it is enforced. The agent skill links to it.

## 0.6.8 (documentation for coding agents)

No code changes. This release exists so consumers receive the new
documentation through Composer.

**Mandatory for existing consumers: nothing.**

- [For coding agents](agents.md) is a short entry point for an agent working in
  a consumer: what to read for which task, every modeling rule in one line,
  and how work is checked. A consumer's `AGENTS.md` can point at
  `vendor/tangible/ddd/docs/agents.md` instead of copying rules that drift
  from the installed version. The page includes the snippet to paste.
- The [glossary](../GLOSSARY.md) and the [decision records](adr/README.md)
  record the framework's terms and the decisions still in force.
- A documentation test fails if the files consumers link to are ever excluded
  from the Composer download.

A consumer that links to `docs/agents.md` should require `^0.6.8`, since
older copies of the package do not have it.

## 0.6.9 (process locks, ignition dedup, outbox delay)

Fixes backported from the `future` line, where they were first written. They
were prepared on `hotfix/0.6.7` at the start of October and missed both 0.6.7
and 0.6.8.

- **A process step never runs without its lock.** `with_process_lock` treated
  a NULL from `GET_LOCK` (a lock query error) as acquired and ran the step
  unlocked. Only a definite `1` enters now; NULL or a timeout throws
  `LockingException` before any step runs, nothing is saved, and the wake is
  not re-queued (Action Scheduler records the failed action). The lock name
  is unchanged.
- **A fact ignites a `#[StartsOn]` process once.** The ignition check and the
  insert ran with nothing between them, so two workers delivering the same
  fact could both start the process. Both now happen inside the named lock
  `ddd_ign_` + md5(prefix|class|event_id); the loser returns quietly. No
  schema change. Manual starts never consult the dedup, and a DLQ replay
  still mints a new event id and can still ignite twice.
- **Delayed outbox facts are delayed once.** The relay already withholds a
  row until its `scheduled_at`, and the Action Scheduler publisher then added
  `delay_seconds` again, on every retry. It now schedules at
  `max(now, scheduled_at)`.
- **`symfony/yaml` is a runtime dependency.** It was in `require-dev`, so a
  `--no-dev` build dropped it while the framework's own container config
  needs it.

**Mandatory for existing consumers: nothing**, but two behaviours change:

- Delays halve to their declared value. Actions Action Scheduler had already
  queued keep the doubled delay.
- A process wake whose lock query fails, or that times out on the lock, now
  fails visibly in Action Scheduler instead of running unlocked.

Documentation: the naming rules ([DDD-N1 to DDD-N4](modeling-rules.md#naming))
are new since 0.6.8. DDD-N1 states the accessor preference the 0.9 line
already follows: a bare noun (`status()`) over `get_status()` where the
meaning is clear.

## 0.6.10 (settle due work on demand)

- **`wp ddd settle` and `POST tangible-ddd/v1/settle`** run the async work
  that is already due, now. Each pass relays one outbox batch per consumer,
  then runs the due, unclaimed, pending Action Scheduler actions whose group
  starts with a consumer's `as_group('')` (outbox delivery, process steps,
  the consumer's own recurring sweeps). Passes repeat until one finds nothing,
  up to `--max-passes` / `max_passes` (default 25). The REST route needs
  `manage_options`.
- The same code runs as under WP-Cron; only the wait goes. Rows under a hold,
  rows and actions scheduled for later, and rows waiting out a retry backoff
  are left alone.
- The use it was built for: end-to-end tests that used to poll `wp-cron.php`
  until a reaction landed, waiting up to a minute per hop.

**Mandatory for existing consumers: nothing.** An outbox queue named outside
the consumer's `as_group()` prefix is relayed but its delivery actions are not
run by settle; Action Scheduler still runs them on its own schedule.

## 0.6.11 (settle runs outbox deliveries)

- **Settle now runs the outbox's delivery actions.** The outbox repositories
  queue deliveries on the raw prefix (`<prefix>-outbox`), while `as_group()`
  may hyphenate it (`tangible_lms` gives `tangible-lms-…`). 0.6.10 searched
  only the `as_group('')` spelling, so for any prefix with an underscore it
  relayed the rows and left their deliveries to Action Scheduler: settle
  answered `settled: true` while the reactions were still waiting. Both
  spellings are searched now.

**Mandatory for existing consumers: nothing.** A consumer on 0.6.10 that
calls settle should move to 0.6.11.

## 0.6.12 (programming errors are `\Error`s)

- **New root `TangibleDDD\IncorrectUsage extends \Error`**
  ([ADR 0018](adr/0018-incorrect-usage-is-an-error.md)). These now extend it:
  `CommandDispatchedInsideCommand`, `DomainEventAfterSealException`,
  `SelfHandlingCommandHasNoHandler`, `SelfHandlingCommandWrapsHandler`,
  `UnresolvableHandleDependency`, `ProcessStartedInsideCommand`,
  `ProcessStartedInsideProcess`, `FactPublishedInsideProcess` (were
  `ApplicationException`); `AlreadyIntegrated`, `AwaitedEventNotRegistered`,
  `TouchesNonAggregate` (were `\LogicException`); `NonReversibleValue` (was
  `\DomainException`). The framework's bare `throw new \LogicException(...)`
  sites (consumer registry, modules, inflectors, `RaisesEvents`, `Footprint`)
  and `JsonLifecycleValue::to_json()`'s misuse throw (was
  `InvariantException`) throw `IncorrectUsage` with the same messages.
- **Behaviour change:** `catch (\Exception)`, `catch (ApplicationException)`,
  `catch (\LogicException)` and `catch (\DomainException)` no longer catch
  these. Catching by the exact class still works.
- `Infra\Exceptions\IncorrectUsageException` is deprecated and now extends
  `IncorrectUsage`; throw and catch the new class.
- Unchanged: `ApplicationException`, `WPErrorException`, `InvariantException`,
  `BusinessConstraintException`, `RefNotFoundException`,
  `TypeMismatchException`, `WorkflowException`, `LockingException`,
  `QueryException`, `NoConsumerOwnsClass`.

**Mandatory for existing consumers:** search for code that catches one of the
moved classes through its old parent and relies on it, typically a test
asserting `expectException(ApplicationException::class)` or
`(\LogicException::class)` around one of the guards above, and change it to
`IncorrectUsage` or the exact class. A broad `catch (\Exception)` around a
hook callback needs no change: it now lets programming errors through, which
is the intent. Cred: its `expectException(ApplicationException::class)`
assertions cover its own handlers' validation and are unaffected.

## 0.6.15 (workflow handlers return a receipt)

- **`IReturningCommandHandler`**, backported from the 0.9 line: a two-class
  command handler whose `handle(ICommand $command): mixed` returns a value
  through `send()` (D11). It is the sibling of `ICommandHandler`, not a
  subtype, so existing `handle(): void` handlers are untouched. The receipt
  rule holds: scalars or a DTO, never a domain object, and nothing downstream
  depends on it. A receipt is built before domain events drain, so it can't
  carry anything a reaction creates.
- **`WorkflowHandler` implements `IReturningCommandHandler`** (it implemented
  `ICommandHandler`). `handle()` now returns `mixed`: whatever the subclass
  passed to the new `protected set_result(mixed $value)` during the dispatch,
  or `null`. The value is reset at the start of every `handle()`, so a shared
  handler never returns an earlier dispatch's value. Typical use: return the id
  of the record `get_workflows()` created, so the adapter that sent the command
  can redirect to it.
- The self-handling guard (`SelfHandlingCommandWrapsHandler`) also catches a
  `handle()` parameter typed as an `IReturningCommandHandler`.

**Mandatory for existing consumers:** a `WorkflowHandler` subclass that
overrides `handle()` with `: void` fatals on load ("must be compatible with
WorkflowHandler::handle(): mixed"). Change its signature to `: mixed` and
return `parent::handle($command)` (or the value the override computes).
Code that type-checks a workflow handler with `instanceof ICommandHandler`
must also accept `IReturningCommandHandler`. Cred: its
`ProcessEndpointResponseBehaviourHandler::handle()` is such an override.
Datastream and LMS have none.

**Deploy note:** because the loader runs the newest installed copy, a box must
not get 0.6.15 from any plugin until every co-hosted consumer with such an
override has migrated.

## 0.6.14 (captured intents filters)

- **`CapturedIntents::undecided()`, `where(callable $predicate)` and
  `matching(array $properties)`** ([captured intents](intents.md)). Three
  filters that narrow a set like `of()` does: the same intents, not copies,
  chainable. `matching()` compares the command's public properties strictly
  (`===`); a command without the property is excluded. Consumers no longer
  need to rebuild sets with `array_filter`.
- Additive API; no consumer action.

## 0.6.13 (captured intents)

- **`Intents::capture(callable $call): CapturedIntents`**
  ([ADR 0019](adr/0019-captured-intents.md), [captured intents](intents.md)).
  A handler wraps a call into foreign code in it; a command one of our entry
  points sends when that code re-enters it inside the window is captured as an intent instead of throwing
  `CommandDispatchedInsideCommand`. The handler decides each one with
  `fulfil()` or `reject($reason)` (narrow with `of($class)`), and an act that
  ends with one undecided throws `UndecidedIntents`. Outside a window nothing
  changes.
- **New `IntentsMiddleware`** on the command bus, between
  `TransactionMiddleware` and `DomainEventsPublishMiddleware`. The framework's
  own buses and the `wp ddd init` scaffold carry it. Never on the query bus.
- **Schema v8:** `command_audit` gains `intents JSON NULL`, added by the
  per-prefix self-healing migration. An act with intents records its
  decisions there; other rows leave it `NULL`. Audit rows keep being written
  before the column exists.
- New `IncorrectUsage` errors in `TangibleDDD\Application\Intents`:
  `UndecidedIntents`, `CaptureOutsideAct`, `IntentsMiddlewareMissing`,
  `IntentsMiddlewareMisplaced`, `IntentAlreadyDecided`.

**For existing consumers** that define their own command bus (Cred,
Datastream, Notifications Pro): add
`'@TangibleDDD\Application\Intents\IntentsMiddleware'` to the command bus
right after `TransactionMiddleware`, and register the service
(`TangibleDDD\Application\Intents\IntentsMiddleware: ~`, autowired). It is
required on any command bus whose handlers call `Intents::capture()`, and
recommended on every command bus. Without it every command runs as before,
but `Intents::capture()` throws `IntentsMiddlewareMissing`. A bus that only
sends a command which another act captures doesn't need it: the capture
happens on the capturing act's bus. No code change otherwise; the v8 column
arrives on the next request, through the existing migration trigger.

## How to verify a migration (any version)

- Consumer suite green.
- `wp ddd doctor` green once built (until then: the conformance tests +
  dddash consumer panel + a saga smoke).
- The three-line boot smoke: consumer appears in `consumers()`,
  `owner_of(<some consumer class>)` resolves, framework version reads as
  expected.

## 0.6.16 (feature gates read the schema version — schema v9)

- **The outbox, process and command-audit gates no longer probe tables.**
  `outbox_enabled()`, `processes_enabled()`, `command_audit_enabled()` and
  `command_audit_has_intents_column()` read the installed schema version
  through the new `ddd_schema_at_least($config, $version)`. The migration's
  up-to-date fast path trusts the version alone. On a migrated site with no
  persistent object cache this removes up to five queries per request
  ([ADR 0020](adr/0020-feature-gates-read-the-schema-version.md)).
  `table_reachable()` is removed.
- **Schema v9** changes no table. It makes `<prefix>_ddd_schema_version` and
  the outbox pause option (`<prefix>_outbox_pauses`) autoloaded. The pause
  option is now always written with autoload on.
- Consumer action: a test suite that creates the framework tables by calling
  `install_tables()` or `install_outbox_tables()` directly must call
  `ddd_maybe_migrate($config)` instead, or the gates read as off. Production
  wiring through `boot()` needs no change.
- Recovery: a site that lost its framework tables but kept its options
  re-creates them after `<prefix>_ddd_schema_version` is deleted.

## 0.9.5 (declared behaviours)

- **`AttributedWorkflowHandler`, `#[Honours]`, `#[Behaviour]`, `Saga` and
  `BehaviourContract`** are new and opt-in
  ([ADR 0024](adr/0024-a-handler-declares-the-behaviours-it-executes.md),
  [declared behaviours](declared-behaviours.md)).
- **`WorkflowHandler` gains a protected `validate_workflow(BehaviourWorkflow
  $workflow): void`** that does nothing by default.
- No schema change and no change to stored rows.
- Consumer action: none, unless a `WorkflowHandler` subclass already has a
  method named `validate_workflow`; rename it before this version is on the
  box. Because the loader runs the newest copy process-wide, check every
  co-hosted consumer, not only the one being deployed.
- To adopt: release a consumer that uses the new classes only to boxes that
  have this framework version, and keep that version installed while any
  plugin uses them. A box that falls back to 0.9.4 fails to load the handler.
- An adopted handler refuses a run it cannot honour instead of marking it
  failed. The run stays active, but its wake is spent (a WordPress listener
  gets one attempt), so check active runs against the contract before the
  rollout and dispatch a refused run again after fixing it.

### Persisted Saga plans and strict workflow reads

- Existing positional sequences and `ISagaBehaviour::no_phases()` remain
  supported. There is no schema change. Planned run configs reserve the
  JSON field `saga_plan`. Audit consumers for that field before upgrading.
- Built-in repositories now refuse unreadable config and result entries
  instead of dropping entries and shifting the cursor. Keep historical
  decoders installed. Check active rows, stop incompatible workers, and
  upgrade custom repositories before enabling new plans.
- Follow the [rollout and rollback procedure](declared-behaviours.md#storage-and-rollback).
  Old workers may silently execute a different sequence.

## 0.9.6 (saga waits, workflow retries — schema v12)

- **Schema v12** adds `behaviour_workflow_waits` and
  `behaviour_workflow_wait_routes`. On WordPress it arrives on the next
  request, through the existing migration trigger. On Symfony, add
  `012_workflow_waits.sql` to the host's migrations before deploying.
- **Failed items really run again.** Up to 0.9.5 a rescheduled step found no
  work, so an item got a single try. Now it runs up to `$max_retries` times in
  one phase (3, counting the first). Consumer action: check every
  `WorkflowHandler` subclass whose items send mail or call another system. One
  that cannot repeat an item safely declares
  `public static int $max_retries = 0;`, or answers `skipped` for that
  failure ([when an item fails](declared-behaviours.md#when-an-item-fails)).
  Because the loader runs the newest copy process-wide, this reaches every
  co-hosted consumer.
- **A WordPress request that publishes a fact starts Action Scheduler's queue
  at its end** ([ADR 0026](adr/0026-a-request-that-publishes-starts-the-queue.md)).
  No action. A site with a system cron that has not set `DISABLE_WP_CRON` gets
  the extra loopback too.
- **`Saga::wait()`** is new and opt-in. To adopt it, follow
  [wiring](wiring-a-consumer.md#workflows-that-wait). As with any new class,
  release a consumer that uses it only to boxes that have this framework
  version: one that falls back to 0.9.5 fails to load the handler, and its
  waiting runs stay parked until 0.9.6 is back.
- A consumer that parks runs itself, by answering `waiting` and releasing the
  work item, keeps working. Such a run has no stored wait, so once it is
  released its phase completes without being asked.
- **`WorkflowHandler` gains the methods** `use_waits()`, `waiting_phase_of()`,
  `assert_can_park()` and `ask_or_park()`. Rename a subclass method that has
  one of these names before this version is on the box.
- **`Application\Process\IAwaitKeyed`** still works. Use
  `Domain\Events\IAwaitKeyed` in new events.

## 0.9.7 (a run without its history — schema v13)

- **Schema v13** adds `behaviour_workflow_passes` on WordPress, on the next
  request. Audit only: a run works the same before it exists. Nothing cleans
  the table up; it grows by a row per command that works on a run.
- **The result history is no longer written.** Consumer action: search for
  `->history`, `get_count_retries()`, `get_all_success_batch()` and the other
  deprecated methods of `BehaviourExecutionResult`. Production code that reads
  them for a run driven by `WorkflowHandler` finds nothing there; read the work
  items. A test that builds a failed run from history alone, without work
  items, has to build the items. A consumer that drives its runs itself through
  `maybe_advance()` is not affected.
- **Retries count `WorkItem::$attempts`.** An `apply_result_to_item()` that is
  overridden should still call its parent. An overridden `needs_rescheduling()`
  can end the retries earlier, but not go past `$max_retries`. An overridden
  `execute_step()` that answers `failed` without work items gets one try.
- **Runs that were active during the upgrade:** an item keeps the attempts it
  has. One that was released from waiting several times under 0.9.6 has fewer
  tries left, because 0.9.6 counted each wait. One left over from 0.9.5 gets up
  to three real tries, because 0.9.5 counted failures without running it again.
- **Rolling back to 0.9.6** can give a failing step up to two more tries.

## 0.9.8 (lost connections and deadlocks, external effects on WordPress — schema v14)

- **A command that loses its database connection or a deadlock inside its
  transaction now fails** with `TransactionFailed` on WordPress, and nothing of
  it is saved. Before, `$wpdb` hid both: the writes after that point were saved
  without the ones before it, and the command counted as successful. A START
  or COMMIT that MySQL refuses is no longer ignored either. Consumer action: look at who
  catches exceptions around `send()`, and at listeners that should try again
  (`#[Retries]`; the default is one attempt).
  Limits: [consistency](consistency-and-recovery.md#a-transaction-that-mysql-ends-by-itself).
- **Schema v14** adds `ddd_effect_journal` on WordPress, on the next request.
  Nothing uses it until a consumer sends an effect command. Exclude it from any
  cleanup: an effect whose row is gone is performed again.
- **To use effects, add `EffectMiddleware` to your own `tactician.yaml`**, both
  as a service and on the command bus
  ([wiring](wiring-a-consumer.md#command-and-query-buses)). A bus without it
  runs every other command as before.
- **A listener whose command is an effect now sends its `failure_command()`**
  when it is out of attempts. On WordPress it never did before. With the
  default of one attempt that is after the first failure, so give such a
  listener `#[Retries]`. For this, `get_command()` is called once more at the
  end, for every listener.
- **`wp ddd ops` has a flag for every repair it lists**: `--retry`, `--replay`,
  `--discard` and `--redeliver` are new. It also lists failed workflows and
  their failed items, so a site that had them all along shows more rows than
  before.
- **Long processes on WordPress may use `AwaitEvent::keyed()`, `AwaitAny`,
  `AwaitAll::keyed()` and `IPrecheckAwait`.** They worked before, but the
  README said that they were not supported. The conformance suite now runs
  them there.
- **A site can no longer go back to 0.6**
  ([ADR 0033](adr/0033-a-site-does-not-go-back-to-0-6.md)). The command
  `wp ddd drain --before-rollback` and the rollback guide are gone. Remove the
  command from deploy scripts that call it. Upgrading from 0.6 works as before,
  and so do sites where another plugin still bundles a 0.6 copy.
- **A listener whose `translate()` always throws ends at its budget** on Symfony
  and plain PHP too, as it does on WordPress. Before, plain PHP repeated the
  delivery for ever, and on Symfony the fact went to the failure transport with
  its ledger row still pending. The listener is now marked exhausted, no failure
  command is sent, and an error is logged.
