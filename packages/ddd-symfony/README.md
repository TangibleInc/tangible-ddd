# tangible/ddd-symfony

Symfony 7.4 host for `tangible/ddd-core` on Postgres 16 (register sections 1.2, 3.2-3.8, 5.1-5.3).
Install and configure: [examples/symfony/README.md](../../examples/symfony/README.md).

| Namespace | Contents |
|---|---|
| `Bundle` | `TangibleDddBundle` (configuration, service wiring, consumer registration and HostDefaults at boot), `ConsumerSettings` (the resolved `consumer:` / `consumers:` config) |
| `DependencyInjection` | handler and `handle()` locators, compile-time subscription map, domain-listener map, behaviour-type map (W2), consumer assignment (wave 5), Messenger health check, `#[AsIntegrationListener]`, `#[AsDomainEventListener]` |
| `Persistence` | `DbalTransactionBoundary`, `DbalPostgresOutboxStore`, `DbalRelayPauseStore`, `DbalDeliveryLedger`, `DbalOutboxAdministration`, `DbalProcessStore`, `DbalWakeupScheduler`, D10 `DbalBehaviourWorkflowRepository` / `DbalWorkItemRepository` / `DbalWorkflowIgnitionLedger`, `DbalWorkflowWaitStore`, D1 `DbalEffectJournal` (`IEffectJournal`, with `invalidate`), `EntityManagerSession`, `PersistenceConflict`, `ConnectionTopology`, `PostgresSchema`, `TableNames` (`[schema.]prefix`) |
| `Lock` | `PostgresAdvisoryProcessLock` (session `pg_try_advisory_lock`, register 5.2) |
| `Messenger` | `IntegrationFactMessage`, `MessengerFactTransport` (ITransport), `IntegrationFactHandler`, `ProcessWakeupMessage`, `ProcessWakeupHandler`, `ConsumerRouter` and `FactAudience` (several consumers) |
| `Runtime` | `CompiledSubscriptionRegistry`, `DddRuntimeReset`, `Relay` (the core relay step), `SubscriptionProbe`, `DeliveryNotes`, `UnheardFactNotes`, `Wakeup\WakeupRelay` (due intents → `ddd_wakeups`, stranded scan), `Wakeup\PostgresNotifyRelayWakeup` / `PostgresListenWaiter` (D14), `SymfonySignalDispatcher`, D5 actor providers |
| `Workflow` | W1: `ReschedulesThroughWakeups` (the `WorkflowHandler::reschedule()` of this host), `IContinuesWorkflows`, `WorkflowContinuations`, `WorkflowWakeTarget`; `WorkflowWaitWakeTarget` runs the wakes of `Saga::wait()` |
| `Ops` | D9 operator-view sources: `DbalLedgerOperatorSource` (delivery), `DbalWakeupOperatorSource` (wakeup), `DbalUnheardFactSource` (relay, unheard facts), `DbalWorkflowOperatorSource` (workflow), `MessengerFailureTransportSource` (transport); the view itself is core `PortOperatorView` (service `tangible_ddd.operator_view`, alias `IOperatorView`), or `ConsumersOperatorView` over one per consumer |
| `Console` | `ddd:relay`, `ddd:schema:dump`, `ddd:ops:list`, `ddd:ops:dlq:list`, `ddd:ops:dlq:replay`, `ddd:ops:dlq:retry`, `ddd:ops:dlq:discard`, `ddd:ops:stranded`, `ddd:ops:pause`, `ddd:ops:resume` |

Schema: `schema/postgres/*.sql` (plain, idempotent; `{{prefix}}` = the consumer's tables, `tangible_ddd.table_prefix` by default).

## Schema evolution (append-only, L5)

- `ddd:schema:dump` prints every file in number order, each headed by
  `-- tangible/ddd-symfony schema/postgres/<file>`. Copy it into the host's
  migrations (Doctrine Migrations `addSql()`, a SQL file).
- A shipped file never changes. `schema/postgres/released.txt` lists each one
  with the digest of its statements, and `PostgresSchemaTest` fails if a listed
  file's statements change (comments and whitespace do not count) or if a file
  is not listed.
- A schema change is the next numbered file (`NNN_what.sql`, contiguous) with
  idempotent statements only (`ALTER TABLE ... ADD COLUMN IF NOT EXISTS`,
  `CREATE ... IF NOT EXISTS`; no `DROP TABLE` / `DROP INDEX`), plus its
  `released.txt` line (`PostgresSchema::digest()`).
- Upgrading: `bin/console ddd:schema:dump --since=NNN`, where NNN is the last
  file the host already applied, is the host's next migration.

## Configuration notes

- `consumer.version` is optional. Absent, `null`, `''`, or an env placeholder
  that resolves to null at runtime (`'%env(default::APP_VERSION)%'` with
  `APP_VERSION` unset) all mean `'0.0.0'`, both for the registered consumer and
  for the audit environment's `app` key (L4). Before wave 4 a null version was a
  `TypeError` at the first command.
- `audit` (D12): the default `tangible_ddd.audit.policy` is core
  `AttributeAuditPolicy` (it was `AuditEverything`), so `#[Audit(false)]` and
  `#[Audit(parameters: false)]` on a command are honoured. `audit.not_audited`
  and `audit.without_parameters` take class names, parents or marker
  interfaces (matched with `instanceof`), for command families that cannot
  carry the attribute. `audit.policy: <service id>` still replaces the policy;
  bind it to `TangibleDDD\Runtime\Audit\AuditEverything` for the old behaviour.

  ```yaml
  tangible_ddd:
    audit:
      sink: App\Audit\DbalAuditSink
      not_audited: [App\Jobs\Commands\HeartbeatCommand]
      without_parameters: [App\Jobs\Commands\ProgressCommand]
  ```

## Operator view (D9)

`bin/console ddd:ops:list [--layer=relay|delivery|wakeup|process|workflow|transport] [--format=json]`
lists every failure the host holds, one row per item, ordered by layer and then
oldest first, with attempts against the layer's budget and the repairs that
apply:

| Layer | Source | Budget | Repairs |
|---|---|---|---|
| `relay` | outbox DLQ (`IOutboxAdministration`) | the row's `max_attempts` | `ddd:ops:dlq:retry` / `replay` / `discard` |
| `relay` | accepted facts no consumer subscribes to (`ddd_outbox.unheard_at`, AW3) | - | none (delivered; a renamed fact or a listener never wired up) |
| `delivery` | `ddd_delivery_ledger` pairs that failed or are exhausted; an exhausted D1 pair names the failure command that ran and when (E3) | `delivery.budget` | none (Messenger is retrying, or the compensation ran) |
| `wakeup` | `ddd_wakeups` intents that failed (process wakeups, workflow continuations and the wakes of workflow waits) | 10 | `rearm` when exhausted (`ddd:ops:stranded --rearm`) |
| `process` | stranded `running` processes (`IProcessStore::find_stranded`) | - | `ddd:ops:stranded --resume` / `--fail` |
| `workflow` | failed work items with no retry left, failed workflows, start markers older than `workflow.stale_start_seconds` (W5) | `WorkflowHandler::$max_retries` for items | none yet |
| `transport` | the Messenger failure transport (`messenger.failure_transport`) | - (the ledger counts it) | `messenger:failed:retry` / `remove` |

The same view is the `IOperatorView` service for a host's own admin page.
With several consumers it covers all of them, the table has a consumer
column, and `--consumer=<name>` narrows it.

## Processes and wakeups

- `ProcessRunner` (service `tangible_ddd.process_runner`, public) runs on
  `DbalProcessStore`, the reentrant `PostgresAdvisoryProcessLock`,
  `DbalWakeupScheduler` and the transaction boundary.
- `tangible_ddd.process.inband_start` (the register's `ddd.process.inband_start`,
  default `false`): the runner is built with `StartMode::Deferred`, so `start()`
  persists the process and a `Continue` intent in the caller's transaction (also
  inside a command), takes no process lock, and the first step runs in a worker.
  `true` maps to `StartMode::InBand` (first step in-band, under the advisory lock)
  and is refused at boot on a pooled DSN.
- Workers: `bin/console ddd:relay` (outbox relay, wakeup projection, stranded
  scan, LISTEN wakeup) and `bin/console messenger:consume ddd_facts ddd_wakeups`,
  both on a **direct** (non-pooled) connection. `tangible_ddd.process.pooled_connection:
  refuse` makes the advisory lock and the LISTEN waiter refuse a pooled DSN
  (default `warn`).
- Intent rows (`ddd_wakeups`) are the source of truth; the `ddd_wakeups`
  transport is a projection with Messenger retries off. A wake that fails on a
  lock, a version fence or a transient DB error is retried (2 s x 2^n, capped
  at 300 s); from the 10th attempt it shows as exhausted in
  `ddd:ops:stranded` and the `wakeup` layer but is still retried every 300 s,
  so a wake is never dropped (5.1). Any other error exhausts the intent at
  once and it is not claimed again until an operator re-arms it.
- `ddd:ops:stranded --resume|--fail` dispatch core's
  `Application\Process\Repair\ResumeStrandedProcess` / `FailStrandedProcess`
  (WP8-10) on the command bus; the core handlers refuse a process that is not
  stranded or whose lock is held.

## Wave 4: D1, D3, D7, D10, D13, D14 on this host

- **D3** `ddd_process_waits` holds one row per `LongProcess::await_routes()`
  route (fact class, await key): a keyed `AwaitEvent` by its key, an `AwaitAny`
  by each branch class, a keyed `AwaitAll` by each missing key, an `AwaitAlarm`
  none. `DbalProcessStore` matches a fact's parents and interfaces and declares
  `IMatchesFactAncestry`. Precheck and the dynamic `AwaitAll` are core's and
  run unchanged here.
- **D7** an alarm is one `timeout` row in `ddd_wakeups`, `due_at` the absolute
  UTC instant fixed at suspension (no chain of short timers, no Messenger
  `DelayStamp`); `ddd:relay` projects it when due.
- **D1** the command bus is act bracket → `EffectMiddleware` (journal
  `tangible_ddd.effect_journal`) → transaction → domain events →
  self-executing → handler.
- **D10** services implementing `IStartsFromFact` (tag `tangible_ddd.workflow`,
  autoconfigured) get one core `WorkflowIgniter` subscriber per `#[StartsOn]`
  fact; `DbalWorkflowIgnitionLedger` is the core `IWorkflowIgnitionLedger`.
- **D14** outbox appends and wakeup intents `NOTIFY` in their transaction;
  `ddd:relay` waits in `LISTEN` and falls back to its poll interval.
- **D6** a `LargeString` constructor parameter of a process is stored in its
  wire form (base64, length, sha256) in `business_data` and revived by type; a
  corrupt one quarantines the row (`failed`, `quarantine_reason` =
  `UndecodableLargeString::$reason`). Fact payloads use core's
  `IntegrationBehaviour` encoding and the 8 MiB outbox cap (`text`/`jsonb` fit).
- **CR-PDO-6** `DbalPostgresOutboxStore` implements core
  `IReportsClaimDeadLetters`: expired-lease re-claims count as attempts and
  dead-letter at claim; the core relay step signals `OutboxDeadLettered` once.
- `LongProcess` subclasses loaded as services are autoconfigured with
  `ddd.long_process`; `IReturningCommandHandler` with the command-handler tag (L1).

Usage, including D13 (cause, process id, step index): [examples/symfony/README.md](../../examples/symfony/README.md).
The E section 10 reference scenario is `tests/Kernel/ReferenceScenarioTest.php`.

## Wave 5: TXP process-kernel demands and several consumers

- **AW3** a resume subscriber keeps the runner's `ResumeReport`. A keyed answer
  no process waits for is logged at info level (event id, class, key) and
  noted on its ledger pair (`unheard_at`), with no failure and no signal (it
  may be an answer a precheck absorbed). A fact no consumer subscribes to is
  still delivered, raises `FactDeliveredUnheard` (a `DddSignal`), and is
  listed in layer `relay`.
- **E3** an exhausted D1 pair's ledger row records the failure command class
  and time (`failure_command`, `failure_command_at`).
- **W1** a `WorkflowHandler` that implements `IContinuesWorkflows` and uses
  `ReschedulesThroughWakeups` continues through `ddd_wakeups` (resource
  limits, step retries, forked failed items): a `continue` intent keyed
  `workflow:{handler}:{id}:{idx}:{phase}#{n}`, projected by `ddd:relay` and run
  by `messenger:consume ddd_wakeups` under a per-workflow lock.
- **W2** `BaseBehaviourConfig` subclasses found by resource loading, plus
  `workflow.behaviour_types`, are registered at boot.
- **W3** `workflow.stale_start_seconds` / `stale_claim_seconds` reach the
  `WorkflowIgniter`; `messenger.redeliver_timeout_seconds` (default 3600) is set
  on the facts transport. A dead workflow start is retried after
  `max(redeliver_timeout_seconds, stale_start_seconds)`.
- **W5** layer `workflow` (table above).
- **Workflow waits** (`Saga::wait()`): a `WorkflowHandler` that implements
  `IWakesByCommand` is autoconfigured with the tag `ddd.waiting_workflow`,
  gets one subscriber per `#[Awaits]` event and consumer, and its consumer's
  `WorkflowWaits` through `use_waits()`. What a run waits for is in
  `ddd_behaviour_workflow_waits` (schema 012, `DbalWorkflowWaitStore`); its
  wakes are `continue` intents keyed `wait:{wait id}:look|due|event:{event id}`,
  run by `WorkflowWaitWakeTarget` through the handler's own command.
- **Several consumers** (`tangible_ddd.consumers`, a reusable bounded-context
  bundle next to the app, like a WordPress plugin's own consumer):

  ```yaml
  tangible_ddd:
    consumers:
      txp: { namespace_root: App }                        # primary: today's ids and tables
      billing:
        bundle: Acme\Billing\AcmeBillingBundle            # or namespace_root: Acme\Billing
        schema: billing                                   # or table_prefix: bil_
        transport: ddd_facts_billing                      # default ddd_facts_{prefix}
        delivery: { budget: 3 }
  ```

  Each consumer has its own outbox, relay, ledger, process store, wakeups,
  effect journal, workflow stores, buses and operator view; lock keys and
  NOTIFY channels carry its prefix. Services (handlers, listeners, processes,
  workflows, repositories) belong to the consumer whose namespace root
  contains their class, and their port interfaces autowire to that
  consumer's services. A fact raised by one consumer is copied to every other
  consumer that subscribes to it (its own transport, its own ledger), so each
  subscriber gets it exactly once and a poison copy retries alone. Workers:
  `ddd:relay` (every consumer; `--consumer=<name>` for one) and
  `messenger:consume` on each consumer's facts and wakeup transports. Schema:
  `ddd:schema:dump --consumer=<name> [--since=NNN]`, one history per consumer.
  The `ddd:ops:dlq:*`, `pause`, `resume` and `stranded` repairs act on the
  primary consumer. `consumer:` remains the one-consumer shorthand, with an
  unchanged container.

## Tests

```bash
composer install
vendor/bin/phpunit                          # unit + integration + kernel + conformance
vendor/bin/phpunit --testsuite unit         # no database
vendor/bin/phpunit --testsuite conformance  # the shared ddd-conformance scenarios on sf
vendor/bin/phpunit --group relay.lease-fencing   # one scenario id
```

Integration, kernel and conformance suites need Postgres 16. `DDD_SF_PG_URL`
defaults to `pgsql://postgres:ddd@127.0.0.1:55432/ddd_w2_symfony_adapters`; point
it at a database of your own when other runs share the server (the lock tests
also start a child `php` process that holds an advisory lock). The bootstrap
creates that database if it is missing. Integration and kernel tests drop and
re-create their tables; each conformance test gets a fresh Postgres schema
(`ddd_conf_sf_<hash>`) that is dropped afterwards. Nothing runs inside a
per-test transaction.

The conformance host is `tests/Conformance/SfHostFixture.php`; the scenarios
come from `tangible/ddd-conformance` (require-dev). Since wave 4 it runs every
id due on sf by wave 4 (15 + 23 + 9, pinned by `SfCatalogueTest`):

- workers: worker 1 is the fixture's connection, worker 2 a second DBAL
  connection (another advisory-lock session); `drain_once()` is one pass of
  `ddd:relay` plus `messenger:consume ddd_facts ddd_wakeups`;
- fresh processes: `tests/Conformance/bin/fresh-process.php`, a separate `php`
  process attached to the test's schema (killed with SIGKILL where a scenario
  says so);
- web requests: process-lock acquires go to a pooled-DSN lock with
  `pooled_connection: refuse`, and the in-band boot refusal is the real
  `TestKernel` boot;
- wave-4 seams: `EffectHost` (the bundle bus with `EffectMiddleware` over
  `DbalEffectJournal`), `WorkflowHost` (`DbalWorkflowIgnitionLedger`,
  `DbalBehaviourWorkflowRepository`, core `WorkflowIgniter`),
  `ProcessDecodeFaults` (the `process_class` and `quarantine_reason` columns)
  and `PostCommitWakeups` (every append NOTIFYs; the `ddd:relay` loop runs in
  steps on its own connection with `PostgresListenWaiter` and a 3 s poll).
  `decode.unknown-class` runs in-band (its opening assertion assumes the first
  step runs inside `start()`); `SfDecodeDeferredStartTest` makes the same
  claims under the default deferred start.

### Sibling packages are copied, not linked

`tangible/ddd-core` and `tangible/ddd-conformance` come from path repositories
with `"symlink": false` (report F section 3: a copy catches files that exist
only through the monorepo). `vendor/` therefore keeps the copy made at the last
install. After editing `packages/ddd-core` or `packages/ddd-conformance`,
refresh it before running the tests here:

```bash
composer refresh-siblings   # = composer update tangible/ddd-core tangible/ddd-conformance
```

Without it the suite silently runs against the old copy.
