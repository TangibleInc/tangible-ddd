# Durable reconciliation and the lifetime of an obligation

**Design only.** `DurableReconciliation` is a candidate abstraction. There
is no framework class to extend. This is a worked example for
[A grammar of business causation](causal-model.md), using fictional
identifiers and an illustrative provider contract.

A team grants access to a site. A worker installs the key. A week later,
a server rebuild removes it. No team membership, site or key changed in
the application. Every message we sent was delivered successfully.

**Who still owes the team access?** If the contract was to submit one
installation request, we finished. If it was to maintain access while the
grant remains valid, we still owe them a correction. That difference belongs
in the business model before anyone chooses a worker or retry strategy.

## Three different kinds of progress

| Responsibility | What counts as progress? | What happens after success? |
| --- | --- | --- |
| Deliver a particular request | Resolve whether this request was accepted under the provider's contract | Stop retrying that request |
| Achieve a result | Satisfy the completion rule for this instance, such as issuing an accreditation | Finish the process |
| Maintain a condition | Obtain adequate, fresh evidence that the condition holds | Remain responsible until the obligation ends or transfers |

A long process can implement all three. The open question is which guarantees
recur often enough to deserve framework support. A useful precedent is the
[Kubernetes controller](https://kubernetes.io/docs/concepts/architecture/controller/)
loop. In a business domain, who may set the target and what counts as
sufficient evidence are often the hardest parts.

## What exactly are we maintaining?

Take one managed key binding on one site. The desired condition depends on
all current grants for that pair. Removing a team grant must not revoke a
separate valid grant. A key rotation may leave two physical bindings to
inspect. The domain owns that interpretation.

| Question | Example answer |
| --- | --- |
| What did we commit to? | At revision 18 the last grant ended. The old binding must be absent. |
| What were we told? | At 10:03 the provider acknowledged an add for revision 17. Its last inventory was sampled at 09:59. |
| What do we currently believe? | Removal is unconfirmed. The acknowledgement concerns an older request and the inventory predates revocation. |

These are distinctions in meaning. A storage design may represent them
together or separately. Retain enough provenance to revise the interpretation
when a late report arrives. An observation of a key cannot grant entitlement.
A successful request can establish acceptance while leaving installation
unknown. If the provider offers no readback, state the weaker guarantee.

## One pass, including the uncomfortable cases

The names below describe responsibilities in pseudocode. Each pass asks what
the current obligation requires. A wake is a reason to look again.

```text
reconsider(subject, reason):
    load the latest obligation and relevant observations
    interpret observations under the domain's freshness and authority rules
    choose one of observe, correct, review, wait or retire
    commit the decision and any durable work against the version read
    if that version changed, discard the decision and reconsider
```

A correction passes through an Act. Its handler decides whether the change
is still authorised and records any work to deliver. External I/O happens
outside that local transaction. Record the outcome through another Act and
reconsider against current authority. The loop can sleep until a Fact,
deadline or sweep wakes it. A periodic observation or equivalent external
signal is essential if drift can occur silently.

| Time | Input | Consequence |
| --- | --- | --- |
| 10:00 | Add at revision 17 times out | The provider may have applied it. Keep the unresolved attempt. |
| 10:01 | Last grant disappears at revision 18 | Preserve the old binding as a removal candidate even though current grants no longer enumerate it. |
| 10:03 | Late acknowledgement for 17 | Keep the evidence. It cannot settle revision 18 or restore the grant. |
| 10:04 | Inventory shows the key present | Arrange removal against current authority. |
| 10:05 | Removal accepted | Seek confirmation according to the provider contract. |
| 10:06 | Fresh inventory shows absence | Record when absence was observed. Decide whether an outstanding older write can still undo it. |

**The hardest race is outside our transaction.** A worker can check revision
17, pause, then send its add after revision 18's removal. Rejecting its late
reply locally protects our records while the key may still be installed.
A provider that rejects older revisions can prevent this race if every writer
uses the same ordering for the binding. An idempotency key for the add only
deduplicates that add. Without remote ordering, re-observe and repair or
escalate according to the domain's tolerance for uncertainty. Never promise
instantaneous revocation from eventual repair.

Retirement also needs a rule. If the obligation ends on revocation, who
confirms cleanup? Retain the old binding until the domain's cleanup rule is
met or another named owner accepts that duty. A sweep that enumerates only
current grants will never find the very pair that most needs removal.

## What would DDDash show?

Under [ADR 0005](../adr/0005-kind-set-closed-at-three.md) a candidate
implementation can use existing Kinds. An Act changes authority. A Fact
can start a Trajectory. That Trajectory can request observations and
corrections through Acts. Later results can resume it. A separate bounded
Trajectory per correction is also possible if the domain retains a durable
owner for the standing obligation between runs.

The control policy has a cycle. The history of a particular run unfolds
in time. A second observation is a new occurrence even when the value is
identical. A single unbounded Story for every change to a site would make
individual corrections hard to inspect. Try linking bounded runs through
the responsible aggregate's Biography and recording which revision each
attempt addressed. Keep the wake, target revision and evidence used to
decide separate. Several wakes can lead to one correction.

## What would justify a framework primitive?

Try a second domain. A membership service should keep a downstream group
in sync with current entitlements. Two subscriptions confer the same group.
One expires and the other remains. A manual addition may be outside the
service's authority to remove. A shared implementation that blindly computes
a set difference would do the wrong thing in both domains.

Keep entitlement rules, ownership, freshness, safe corrections and retirement
in the consumer. Start with existing aggregate, command, outbox and process
facilities. Compare two implementations under the following tests.

- Lose the wake after committing a new target. Can the system discover
  outstanding work after restart?
- Deliver the same wake twice and reverse the order of two results. Does
  current authority survive both schedules?
- Let the provider apply a change and crash the worker before recording it.
  What evidence permits a retry?
- Introduce drift after a confirmed match without a local write. What
  discovers it, and how long can it remain invisible?
- Remove the last entitlement during an in-flight add. Who still knows
  which obsolete binding to check?
- Make observation impossible. Can an operator distinguish blocked or
  unknown from confirmed agreement?

Only extract the common machinery if both consumers independently need the
same durable bookkeeping or scheduling guarantees beyond what the runtime
already supplies. A useful result might be a documented pattern alone.

The strongest plausible convergence claim is conditional. If authority
stabilises, conflicting writers stop, observations eventually reflect reality,
corrections can succeed and the scheduler continues to run, the system should
eventually reach agreement. Test those assumptions individually. A process
that cannot establish agreement should make the outstanding obligation visible.
