---
status: accepted (owner ruling)
---

# Preserve a Saga's phase order across deployments

[ADR 0024](0024-a-handler-declares-the-behaviours-it-executes.md) ties the
meaning of a positional phase to the deployed closure order. An insertion
can repeat an invitation or skip a review. For a behaviour whose structure
is a commitment at run creation, let the consumer opt into a saved list of
stable identifiers. Bind them to current implementations on each invocation.

Keep the one-based cursor and ledger keys. Store the list in each run
config so repeated occurrences are independent and a child fork can take
one config to index zero without remapping metadata. Keep the existing
positional contract for other behaviours. Retain the reader for any config
that remains in stored data. Reject unreadable entries at the repository
boundary, since dropping one can redirect the cursor before validation.

A single symbolic cursor cannot prevent a completed phase moved later from
running again. A revision number alone requires an external catalogue to
interpret historical rows. Persisting PHP method names couples data to
refactoring. A list makes the order inspectable and leaves code free to
evolve. It still requires compatible implementations and a deployment
sequence that excludes older workers before new orders are written.
