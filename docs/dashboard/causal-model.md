# A grammar of business causation

**Design only.** This essay asks what the framework models when it models
other people's domains. It proposes tests for that model. It introduces no
new Kind, API or storage contract. The [companion note](business-causation.md)
examines what DDDash can actually reconstruct today.

## The framework has a domain of its own

A credential issuer cares about eligibility, expiry and renewal. The
framework has a different set of concerns. Can a process start another
process? What makes two deliveries attempts at the same work? Which decision
authorised an action? Which parts of the explanation can we recover after
a crash?

These questions have identities, lifecycles and rules of their own.
[BehaviourWorkflow](../../packages/ddd-core/src/Domain/BehaviourWorkflow.php)
and [LongProcess](../../packages/ddd-core/src/Application/Process/LongProcess.php)
both extend Aggregate. One records progress through configured behaviours.
The other can suspend and resume an intention across transactions. Their
shared persistence pattern tells us little about their different meanings.

The tracer makes those meanings explicit. A BehaviourWorkflow is an Overlay.
A long process is a Trajectory. An Act is one command execution. A Fact is a
published integration event. A Moment can matter inside the local transaction
without ever becoming a Fact. See the [glossary](../../GLOSSARY.md#trace-vocabulary-framework-internal)
and [ADR 0005](../adr/0005-kind-set-closed-at-three.md).

Consider a certification process that wants a separate issuance process to
begin. [DDD-M6](../modeling-rules.md#ddd-m6-long-processes-coordinate-they-do-not-publish)
requires the intervening Act and Fact.

```text
CertificationJourney → RequestIssuance → IssuanceRequested → IssuanceProcess
    Trajectory              Act                Fact            Trajectory
```

The cost is an extra decision and publication boundary. The benefit is
concrete. The issuing domain can refuse the request. An operator can then
distinguish a refused request from a published request whose subscriber
never ran. If the two steps have no independent decision or lifecycle,
keeping them in one process may express the business better.

This is the central conjecture. **A rule that constrains what may happen
can also determine what a future observer can explain.** To earn its place,
each restriction should let us name a failure that would otherwise be
indistinguishable from another one, or an invalid history it rules out.

## A parent is only one answer to “why?”

Suppose an assessment pass wakes a certification process. The issuing Act
also relies on a valid membership. Yesterday the same learner had passed
the same assessment but was ineligible.

| Question | Relationship worth preserving |
| --- | --- |
| What started the process? | Enrolment Fact → Trajectory |
| What allowed this step to run now? | Assessment Fact → particular resumption |
| Who dispatched the command? | Trajectory → Act |
| On what grounds was issuance allowed? | Applicable rule and evidence used together → decision |
| What changed? | Recorded touches → aggregate identities and versions |

Only some of these relationships are recorded today. The table describes
questions a model should be able to distinguish. In particular, changing
the membership evidence can reverse the decision without changing the
immediate parent. Capturing that distinction requires the domain to say
which evidence mattered. Correlation and timestamps cannot recover it.

A tree remains useful for a single ancestry question. A graph can retain
several answers. Even a graph of unlabelled arrows loses the difference
between “both required” and “either sufficient”. One experiment would
group the evidence used by a particular decision and record the applicable
rule version, then ask whether a reviewer can explain a refusal. Avoid
recording every read or copying sensitive payloads into a trace.

The [W3C provenance model](https://www.w3.org/TR/prov-dm/) offers related
distinctions between activities, entities, usage and generation. A mapping
would have to say which domain decisions the recorded evidence supports.

## From wiring diagrams to a testable claim

The useful analogy with electrical circuits is the ability to replace a
component while preserving what connected components can observe. In
[Baez and Fong's treatment of passive linear networks](https://arxiv.org/abs/1504.05625),
one can describe a network through relations at its terminals. For two
bounded contexts, the corresponding question is what one can observe of
the other through its published contract.

Take an assessment service and an issuer. A private implementation may
split scoring into three jobs. If the issuer receives the same pass for
the same attempt, with the same identity and relevant timing guarantees,
should it be able to tell the difference? Now put a deadline between the
second and third jobs. An apparently private delay may change eligibility.
The observer and its contract determine what can safely be hidden.

### What would a functor have to preserve?

Start small. Model execution states as objects and finite paths between
states as arrows. A path of length zero is an identity. Compose paths by
concatenating them where the end state matches the next start state.
Do the same for an abstract business model. A candidate mapping P must
map states as well as paths and satisfy

```text
P(identity at x) = identity at P(x)
P(g after f)     = P(g) after P(f)
```

A worker bookkeeping step can map to an identity only if its endpoints
have the same abstract state. If exhausting the last retry makes the
obligation require human intervention, the endpoints differ. Hiding that
transition would erase a business outcome.

Mapping every state to one point and every path to its identity satisfies
both equations. **The equations alone do not buy a useful explanation.**
Require the mapping to preserve the observations an actual consumer needs,
including refusal, multiplicity, attribution and missed deadlines. A trace
displaying one possible run also cannot establish that two systems offer
the same future choices.

### A stronger experiment across boundaries

Compare two ways of constructing the same explanation.

1. Connect the running services, then project their recorded execution
   into a business history.
2. Project each service's execution locally, then join the histories using
   their shared publication and delivery identities.

Do the results agree on the named observations? The
[ambiguous process parent](business-causation.md#where-the-current-explanation-can-be-wrong)
shows exactly how a local projection can lose information needed at composition.
The functor equations for sequential paths do not establish this property.

Concurrency adds another test. A membership confirmation and an assessment
pass can arrive in either order. If both are required, both orders should
enable issuance once. Two copies of the assessment pass must never substitute
for membership. [Open Petri nets](https://arxiv.org/abs/1808.05415) give us
a language for composing such dependencies through designated inputs and
outputs. A concrete model must distinguish learners and attempts, account
for duplicate deliveries and specify whether evidence can be reused.
An ordinary consumed token would be a poor model of a reusable membership.

## The next question is about time

Issuing one accreditation can finish. Keeping access aligned with a current
assignment may require action again tomorrow, even if nobody changed the
assignment. The [durable reconciliation proposal](durable-reconciliation.md)
uses this difference to test the vocabulary. A feedback loop can revisit
the same condition indefinitely, while each recorded observation and
correction still has its own place in time.
