# Consistency and recovery

**Status** — Current guidance for consumers. Check the installed adapter
and middleware order before relying on a guarantee. A retry through the
bus, a database rollback and an external call have different failure modes.

Start with one failure. Two callers want the last seat. The local decision
succeeds but its response is lost. A worker grants access and crashes. A
revocation overtakes the original delivery. At each point, ask what committed,
what evidence remains and who may try again.

## Concurrent creation

**Guarantee.** At most one registration for the same provider and subject.
Two transactions can both find no registration. A row lock on a missing
record is an unsafe portability assumption.

**Framework.** The stock transaction middleware wraps a command marked
`ITransactionalCommand`. It cannot choose a business key or create a
uniqueness constraint for the application.

**Consumer.** Keep a unique constraint on the authoritative identity. When
several writes depend on first creation, serialize on a stable parent or
transaction-scoped key. On conflict, recover the winner in a usable
transaction and verify the caller may see it. Test two connections that
both reach the initial lookup before either commits.

## Concurrent mutation

**Guarantee.** Two valid requests cannot both claim the last seat.
A transaction around each read followed by an unconditional write can
still allow both callers to report success.

**Framework.** An aggregate repository persists and collects events.
Collection alone cannot detect another writer's update.

**Consumer.** Give the repository a decision-specific load or save contract.
Use a locked current read or an expected-version or conditional update.
On conflict, reload and decide again where safe. Exercise a second path
such as an import racing the UI. Assert one accepted claim, one refusal
or conflict, and a single committed announcement.

## Lock lifetime and ordering

**Guarantee.** The next owner sees the previous owner's committed work.

**Framework.** `IProcessLock` protects a process wake. Its session-backed
implementations require explicit release. A database commit does not release
a session lock. A helper returning from the handler can also release a lock
too early, before middleware drains events and commits.

**Consumer.** Define the resource key, tenant scope, acquisition order,
connection, timeout and release boundary. Use one order across all writers.
A transaction-scoped lock ends at commit or rollback. For an explicit lock,
include the commit in the protected work. A separate cache read and set can
admit two workers. For an expiring claim, require an atomic ownership check
on renewal, progress writes and release. Test a stalled worker resuming
after another owner takes over.

## Stale ORM state

**Guarantee.** Decide with state current at the chosen serialization point.

**Framework.** A transaction boundary controls the connection. An ORM may
still return an object already held in its identity map.

**Consumer.** In the repository, refresh under the lock or use a fresh unit
of work with appropriate isolation. Account for dependent rows and pending
changes before refreshing. Test by loading once, committing a competing
change on another connection, then performing the protected load. Assert
the decision reflects the competing change or detects a version conflict.

## Deadlocks and transaction retries

**Guarantee.** Only the owner of the failed transaction can retry all its
work safely.

**Framework.** The portable transaction middleware delegates to the host
boundary. A middleware exception alone cannot establish that a database
rollback occurred. Synchronous event publication can already have called
other code.

**Consumer.** Classify the driver failure and confirm rollback. Retry from
the outer owning boundary with fresh entities, a usable manager, clean
event buffers and a bounded delay and attempt count. Exclude an expected
business refusal, an ambiguous commit and work with unsafe prior effects.
Force the first attempt to fail after recording an event. Verify one
committed announcement and a usable next command. Cover nested transactions
and exhausted retries separately.

## A transaction that MySQL ends by itself

**Guarantee.** All of a transaction is saved, or none of it.

**Framework.** MySQL rolls back the whole transaction when the connection is
lost and when it picks the transaction as the victim of a deadlock. MariaDB
from 11.6 on also does so when a row has changed since it was read. `$wpdb`
hides it: it reconnects and repeats the statement, or returns `false`.
Without a check the rest of the work would be saved without its beginning. A
transaction opened by the framework on WordPress throws `TransactionFailed`
instead, at the next statement or at the commit, with the MySQL error as its
code: 1213 for a deadlock. Work that catches the exception still fails.

Not covered:

- a transaction opened with a raw `START TRANSACTION`;
- a statement that commits what came before it: another `START TRANSACTION`,
  `CREATE TABLE`, `ALTER TABLE` and the like;
- a `db.php` drop-in that does not connect through `wpdb::db_connect()`, such
  as HyperDB, and a clone of `$wpdb`. The command fails, but what they write
  after the loss can be saved;
- a lock wait timeout on a server with `innodb_rollback_on_timeout`;
- an ignored deadlock that `$wpdb->check_connection()` has cleared;
- a named lock (`GET_LOCK`). It ends with the connection, also outside a
  transaction, and nothing reports it.

**Consumer.** Outside those cases nothing is saved, so the whole command can
be sent again. That does not happen by itself: a WordPress listener has one
attempt unless it declares `#[Retries]`. A connection lost during the COMMIT itself leaves open
whether the work was saved, on every database, so a retry needs a business
key. Test by killing the session from a second one between two writes. Assert
that neither write is saved and that the next command works.

## Command replay and receipts

**Guarantee.** A lost response must not authorize a second operation or
disclose a previous response to a different caller.

**Framework.** A returning handler can supply a receipt when the host passes
results through. The value is calculated before synchronous reactions.
Returning it does not persist it. A correlation ID groups related work.

**Consumer.** Where replay matters, bind a stable request key to the actor,
scope and canonical intent. Reserve atomically, write the minimal outcome
with the decision and specify whether refusals persist. Reject changed
inputs under the same key. Recheck disclosure rights on recovery. Test a
lost response, an overlapping retry and revoked authority before replay.

## Duplicate integration delivery

**Guarantee.** Redelivery cannot duplicate a business consequence.

**Framework.** An announcing domain event can append to the outbox in the
business transaction when both share the boundary and connection. A later
delivery can repeat. On WordPress with a separate repository connection,
check the installed version for `IProvidesHostConnection` and supply the
same connection to the outbox. Test rollback before relying on atomicity.
The receiver's translator selects a command.

**Consumer.** For one-time work, persist a stable occurrence and consumer
identity with the mutation, or use a business uniqueness constraint.
For reconciliation, re-evaluate current authority. Deliver twice and again
after a reversal. Check that the old event cannot restore revoked access.

## Concurrent effects

**Guarantee.** Two attempts with the same work identity must have a defined
outcome if both reach the provider.

**Framework.** On hosts with `EffectMiddleware`, a journal lookup precedes
`perform()`. The journal stores the result before transactional `record()`.
On WordPress a named lock per key keeps a second worker out from the lookup
until the recording has committed (ADR 0031).
On Symfony and plain PHP there is no such lock: two workers can both miss
before either stores. On every host the result stored first is kept and
recorded, and a late one is logged.

**Consumer.** Use provider idempotency where supported, with the lock too: it
says nothing about a worker that died during the call. Otherwise design a
durable one-shot reservation or explicit coordination appropriate to the
effect. Decide how late or conflicting results are handled. Test two
workers paused between lookup and storage. Measure provider calls as well
as local writes.

## Unknown external outcome

**Guarantee.** A missing result alone cannot justify a second irreversible
action.

**Framework.** After a stored result and a failed local recording, an
ordinary retry with the same key can reuse the result. A crash between
provider success and journal storage leaves no such proof.

**Consumer.** Preserve a safe request reference and distinguish accepted,
confirmed, failed and unknown outcomes as the domain requires. Look up
evidence, retry under a valid provider guarantee or stop for review.
Never invalidate a journal entry merely to escape uncertainty. Simulate
failure before sending, after provider acceptance and after storage.

## Reconciliation and historical scope

**Guarantee.** Recover missed removals without revoking a newer grant.

**Framework.** The outbox delivers recorded announcements. It cannot infer
which targets a prior policy affected. A continuation can use a reviewed
coordinator raise under the [eventing rules](eventing-lanes.md).

**Consumer.** A plan once granted A, B and C. Today it lists only A and B.
Include previously affected targets when discovering work. At execution
check all current grants for C, including other sources. Keep external
observations with source and time and define how conflicting reports are
resolved. Use a stable cursor, bounded pages and restartable progress.
Test a crash between pages, an obsolete target and a new grant between
discovery and delivery.

See [modeling rules](modeling-rules.md) for the review criteria and the
[design interview](consumer-design-interview.md) for unresolved choices.
