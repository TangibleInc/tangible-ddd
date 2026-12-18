---
status: accepted (owner ruling)
---

# Review authority and recovery before selecting framework constructs

A handler can implement a decision that belongs to one intent, even if it
uses several repositories. Extracting a domain service on dependency count
alone hides the decision from its caller. Protect shared invariants with
their aggregate. Share a named business operation across intents through a
domain service when no aggregate owns it.

An independent receiver decides how to respond to an upstream change.
For example, expiry of one grant leaves access intact when another source
still qualifies the learner. Copying an old eligibility decision can revoke
a newer grant. Discarding all history can lose the target of an earlier
grant. Preserve the scope of earlier work and verify current authority for
new actions.

These are modeling decisions. Review them using [DDD-E6 and DDD-J5 through
DDD-J8](../modeling-rules.md) and the [failure cases](../consistency-and-recovery.md).
A type check can locate calls for review. It cannot infer an application's
decision owner, transaction lifetime or safe retry key. The consumer must
demonstrate those guarantees on its host.
