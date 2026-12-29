---
status: accepted (owner ruling)
---

# Only a saga phase waits, one wait per run, and a wake comes in through the consumer's command

Rulings made with [ADR 0027](0027-a-waiting-phase-is-asked-again.md). Only a phase of a saga can wait; an ordinary behaviour has no second phase to go on with. A run has one wait at a time: subjects that should move on independently get a run each, because a run has one position and a second wait would have to share it. A wake enters through the consumer's own command on every host, since that command loads what the handler needs and is what the audit and the trace already show; the framework never builds a handler to wake it. Waits reuse the await types of a long-running process (`AwaitEvent`, `AwaitAny`, `AwaitAlarm`) and not its runner, so `Saga` and `LongProcess` stay two constructs with one vocabulary for what is awaited. `BehaviourWorkflow` stays final and mechanical: what a run waits for is stored beside it, not in it. The author states a time limit or states that there is none (`WaitLimit::none()`), so a wait without an end is something somebody wrote down. A cancelled wait ends its saga and the run goes on with its next behaviour; it does not fail the run. Left out of this version and not ruled against: gathering several events (`AwaitAll`) and waits on the plain PHP host, which refuses them.
