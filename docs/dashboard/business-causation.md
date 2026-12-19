# What should survive a change of transport?

**Design only.** Observations refer to tangible-ddd 0.9.4 (`057472e`).
See [DDDash v2](V2-OUTLINE.md) for the shipped scope and the
[glossary](../../GLOSSARY.md#trace-vocabulary-framework-internal) for the vocabulary.

A learner passed an assessment on Wednesday. Support wants to know why we
issued an accreditation, why it took 47 minutes, and whether we issued it
twice. Those questions need different evidence. A successful delivery tells
us little about eligibility. Two delivery attempts tell us little about how
many accreditations we issued.

**Design hypothesis.** If we change how we deliver a Fact while preserving
the business decisions and their consequences, we should still be able to
give the same account of who did what, what changed, and why the process
continued. We should also be able to explain where the 47 minutes went.

See [A grammar of business causation](causal-model.md) for the abstract
model and [Durable reconciliation](durable-reconciliation.md) for an
obligation that can outlive a successful correction.

## One process, two reasons to look back

Consider this illustrative LMS, Quiz and Cred interaction. The second command
arrives independently, two days after the first.

```text
Monday      EnrolStudent (Act)
              └─ StudentEnrolled (Fact)
                   └─ starts CertificationJourney (Trajectory)

Wednesday   CompleteAssessment (Act)
              └─ AssessmentPassed (Fact)
                   └─ resumes the same CertificationJourney
                        └─ IssueAccreditation (Act)
                             └─ AccreditationIssued (Fact)
```

| Question | Evidence to inspect |
| --- | --- |
| Why does the Trajectory exist? | The Fact that started it on Monday. |
| Why could it continue on Wednesday? | The Fact that satisfied the outstanding await. |
| What dispatched the issuing Act? | The running Trajectory. |
| Why was the learner eligible? | The rule applied by the domain and the evidence it used. A causal link alone cannot establish that the rule was satisfied. |
| Was there a duplicate award? | The issuing domain's records and uniqueness rules. Count awards separately from attempts. |

The distinction between starting and resuming already matters in the runtime.
[ProcessRunner](../../packages/ddd-core/src/Application/Process/ProcessRunner.php)
restores the Trajectory's original correlation in `in_scope()` and records
the resuming event ID via `mark_resumed_by()` on a Fact resume.
[TraceStitcher](../../packages/ddd-core/src/Application/Tracing/TraceStitcher.php)
uses `ignited_by_event_id` for the Trajectory's parent. It does not construct
a second link from the resuming Fact in this pass.

**Proposal.** Keep Monday's parent and show a separate link from the resumed
step to Wednesday's Fact, even when it belongs to another Story. Don't merge
the two correlation IDs. If that Fact is outside the available history, show
the recorded reference. A timeout must never appear to be a received Fact.

This is a question about relationships. [ADR 0005](../adr/0005-kind-set-closed-at-three.md)
keeps the three Kinds closed. A BehaviourWorkflow remains an Overlay. The
existing rule that one process starts another through an Act and a Fact also
makes the intervening decision inspectable. That is one way the rules for
execution determine what we can later explain.

## What to hide, and when to show it

A worker may claim an outbox entry, fail, retry and finally deliver the same
Fact. Show the Fact once. Let an operator inspect the handoff for queue time,
attempts, failures and the successful delivery where that evidence exists.
This drill-down is a proposal. If a retry actually ran a second audited Act,
keep both Acts visible. If a delay caused a timeout and compensation, the
business history itself changed.

Trace and Aggregate Biography already offer two ways into the evidence.
Trace follows causal links from an intention. Biography follows the
consumer's recorded touches for one aggregate across Stories. An operator
can start with an accreditation, find its issuance and subsequent suspension,
then follow each back to a different initiating Act. Missing or expired
touches limit what can be concluded. This works without rebuilding aggregate
state from an event stream.

## Where the current explanation can be wrong

A node's displayed identity includes its consumer. A command's recorded
`long_process` cause can still be a table-local integer. The distinction
matters when two processes share an ID in the same Story.

In a direct call to `TraceStitcher::stitch()`, give LMS process 48 a creation
time of 12:00. At 12:01 it dispatches a Quiz command. Give the Quiz command
`causation_type=long_process` and `causation_id=48`. Add Quiz process 48
to the same input and vary only its creation time.

| Quiz 48 created | Returned parent | Warning |
| --- | --- | --- |
| 12:03 | `lms:p:48` | None |
| 11:59 | `quiz:p:48` | None |

The second result contradicts the stipulated sender. Both processes are
eligible, and the [existing tests](../../tests/Unit/Tracing/TraceStitcherTest.php)
codify a local preference. The stored fields cannot distinguish this example
from one in which Quiz really did dispatch the command. Time can rule out a
candidate. Locality cannot prove which remaining candidate acted.

**Proposal.** Record the issuing consumer with the process ID at dispatch,
or give the Trajectory a globally unique causal ID. For historical rows with
multiple eligible parents and no decisive evidence, report ambiguity. Test
both possible senders with identical timestamps and local IDs.

## What Ecotone teaches us

The comparison uses the [Ecotone development tree at f0ed12e](https://github.com/ecotoneframework/ecotone-dev/tree/f0ed12e72f28900874e7e079430ceb0d74f9a3bd).
It is a source review. Some features, including database-backed flow tracking,
are Enterprise features.

- [Message identity](https://github.com/ecotoneframework/ecotone-dev/blob/f0ed12e72f28900874e7e079430ceb0d74f9a3bd/packages/Ecotone/Api/Messaging/MessageHeaders.php#L250-L259)
  defaults to a UUIDv7. [Header propagation](https://github.com/ecotoneframework/ecotone-dev/blob/f0ed12e72f28900874e7e079430ceb0d74f9a3bd/packages/Ecotone/src/Messaging/Support/FrameworkHeaders.php#L64-L69)
  distinguishes shared correlation from immediate parentage.
- [Pulse](https://github.com/ecotoneframework/ecotone-dev/blob/f0ed12e72f28900874e7e079430ceb0d74f9a3bd/apps/Pulse/src/Trace/CrossServiceTrace.php)
  merges spans across services and surfaces queue waits, pending channels
  and failures. Cross-participant reconstruction has clear precedent.
- In the [shipping saga scenario](https://github.com/ecotoneframework/ecotone-dev/blob/f0ed12e72f28900874e7e079430ceb0d74f9a3bd/packages/Ecotone/src/Test/Flow/ModellingFlowScenarios.php#L320-L338),
  an independently published payment event starts a new root span while
  continuing an existing saga. Both descriptions are true. This is a useful
  test case for preserving execution ancestry and process continuity together.
- Ecotone [checks multiple representations against a shared scenario catalogue](https://github.com/ecotoneframework/ecotone-dev/pull/725).
  We could check whether the explanation an operator sees agrees with the
  actual domain outcome using the same fixture.

## A conformance experiment

Use the [Mega Trace](../../tools/mega-trace/README.md) certification example
as a starting point. Run a small fixture on each host that supports the
required await and delivery mechanisms. Keep an independent expected record
of the decisions, sender identities, resuming Fact and resulting awards.

1. Deliver once, then repeat with a failed attempt before the handler runs.
   Expect different delivery evidence and the same business relationships.
2. Resume from a separate Story. Verify the starting Fact and resuming Fact
   independently, including when one participant's history is unavailable.
3. Force the process ID collision above. Verify the parent against the known
   sender, independently of the stitcher's own output.
4. Force a timeout that changes the decision. Expect the histories to differ.
   This control catches a comparison that hides too much.

Compare the domain outcome, persisted records, stitched Trace and Biography.
Allow generated IDs and wall-clock times to vary across runs while preserving
identity relationships, multiplicity, ownership and relevant ordering. A
second issued award or a falsely attributed command must fail the comparison,
even if the diagrams look identical.
