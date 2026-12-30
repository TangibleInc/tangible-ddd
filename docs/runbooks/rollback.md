# Rolling a WordPress site back from tangible-ddd 0.9 to 0.6.x

> **Status: CURRENT FOR 0.9.7.** This runbook covers the WordPress distribution `tangible/ddd`. ddd-symfony and the plain-PHP PDO default have no 0.6 line to roll back to. The register defines the guarantees behind each step in sections 3.6, 5.1, 5.3 and 7.3 ([contract-register.md](../extraction/contract-register.md)), and the rollback fixtures (`tests/Compat/rollback/**`) prove them against 0.6.6, 0.6.5 and 0.6.2.

A rollback here means this: every plugin that bundles `tangible/ddd` 0.9 goes back to a build that bundles a 0.6.x copy, so the newest copy on the site, and therefore the winner, is 0.6.x again. The database is not restored. 0.9 writes only what 0.6 can read on the shared tables, and the steps below deal with the few things 0.6 cannot run.

## What carries over without action

| Left behind by 0.9 | What 0.6 does with it |
|---|---|
| Schema version 8 (the nullable `intents` column on `command_audit`, the same v8 as 0.6.13), schema version 9 (no table change, the same v9 as 0.6.16), schema version 10 (new tables `{prefix}_ddd_wakeups`, `{prefix}_ddd_delivery_ledger`, `{prefix}_ddd_relay_pauses`; nullable columns `ignition_key`, `quarantine_reason`, `version`, `start_path` on `long_processes`, and `claim_token` on the outbox), schema version 11 (the nullable `fact` column on `{prefix}_ddd_wakeups`, which holds a parked answer), schema version 12 (new tables `{prefix}_behaviour_workflow_waits` and `{prefix}_behaviour_workflow_wait_routes`), schema version 13 (new table `{prefix}_behaviour_workflow_passes`, audit only) and schema version 14 (new table `{prefix}_ddd_effect_journal`) | Ignores them (0.6.13 writes `command_audit.intents`; earlier 0.6.x leave it NULL). 0.6 tolerates an installed schema newer than its own `DDD_SCHEMA_VERSION`, and it never reads `{prefix}_ddd_wakeups`. Leave the schema in place. Never drop the v8, v10 or v11 columns or the v12 to v14 tables. |
| Outbox rows | Relays them. 0.9 keeps writing status `completed`, so the 0.6 purge and stats still see them. A row 0.9 wrote with a delay has an absolute `scheduled_at` and `delay_seconds = 0`, so 0.6 does not delay it a second time. |
| An outbox row 0.9 had claimed (`claim_token`, `locked_until` and `locked_by` set) | Skips it until `locked_until` passes, then relays it. |
| Pending wakeup intents (process continuations and await timeouts) | Fires them. 0.9 projects every intent to Action Scheduler when it schedules it, on the 0.6 hooks `{prefix}_process_continue` and `{prefix}_await_timeout` with the 0.6 arguments, future-dated to the due time. |
| Failed or exhausted delivery-ledger rows | Ignores them. 0.6 has no ledger. |
| Quarantined processes (status `failed`, `quarantine_reason` set) | Sees an ordinary failed process. |
| Ignited processes (`ignition_key` set) | Sees ordinary processes. After the roll-forward, 0.9 also checks `ignited_by_event_id`, so an ignition that 0.6 made in between is not repeated. |

## What 0.6 cannot run

None of the following has a callback under 0.6. If any of it is still pending when the winner switches, Action Scheduler fails the action and the work is lost.

1. **Pending `{prefix}_ddd_redeliver` actions.** These are handler retries of DDD-registered listeners. In 0.9 a WordPress listener gets one attempt by default, as in 0.6. Redeliveries therefore exist only for listeners that opted in with `#[Retries(n)]` or the `{prefix}_ddd_delivery_attempts` option (wave 5), and for process ignition and resume subscribers, which keep 5 attempts. Leftover failed ledger pairs whose redelivery Action Scheduler lost also count.
2. **Pending `{prefix}_ddd_wakeup` actions.** These are the ResumeRetry intents a contended wake schedules. At schema v11 they also carry **parked answers**: when a fact arrives for a suspended process whose lock is held, 0.9 stores the fact in the intent's `fact` column and marks the resume subscriber delivered, so the ledger will never redeliver that fact. The intent is then the only copy of the answer. If it is not drained, the waiting process never sees its answer under 0.6 or after the roll-forward, and only its alarm (if it has one) moves it on.
3. **By-reference integration actions.** A fact whose Action Scheduler arguments would exceed 8000 bytes is scheduled as a pointer to its outbox row (`WpLargeEnvelope`). 0.6 cannot resolve the pointer. This only affects facts that 0.6 could not relay at all, because Action Scheduler refuses arguments that large.

## Before the switch

1. **Look at the operator view.**

   ```sh
   wp ddd ops
   ```

   It lists the relay, delivery, wakeup and process layers of every consumer, with the repairs that apply. Repair or abandon what you can while 0.9 still runs it: `--rearm`, `--abandon`, `--resume-stranded`, `--fail-stranded` (`wp help ddd ops`).

2. **Drain what only 0.9 can run.**

   ```sh
   wp ddd drain --before-rollback                 # every consumer
   wp ddd drain --before-rollback --consumer=tgbl_cred --max-rounds=20
   ```

   Each round does three things. It re-schedules redeliveries that Action Scheduler lost. It re-projects pending intents that have no action (a Timeout or Continue goes back onto its 0.6 hook, which 0.6 fires; a ResumeRetry goes onto `{prefix}_ddd_wakeup`). Then it runs every pending action on `{prefix}_ddd_redeliver` and `{prefix}_ddd_wakeup`, plus every by-reference integration action that is due. Rounds repeat until nothing is left, or until `--max-rounds` (default 10). A redelivery always ends delivered or exhausted, because every attempt spends one attempt of the pair's budget: the declared budget for a listener that opted in, and 5 for process ignition and resume. A listener on the default single attempt is exhausted at its first failure and never has a redelivery to drain. A parked answer's wake that still meets a held lock is re-queued 2 s × 2ⁿ later (capped at 300 s), so it can survive a round; the next round runs it once it is due. After 10 failed wakes the intent is exhausted and shows in the `wakeup` layer of `wp ddd ops`, where `--rearm` queues it again. Each consumer prints a line like `[tgbl_cred] ran 12 actions in 3 rounds; 0 remain`.

   The command **fails while anything remains**. The count covers:

   - pending actions on the two N-only hooks;
   - failed ledger pairs with no redelivery queued;
   - pending intents still without an Action Scheduler action;
   - by-reference integration actions that are due in the future.

   **Do not switch while it fails.** Re-run it, or inspect the leftovers with `wp ddd ops`.

3. **Future-dated by-reference facts.** The drain does not run them early, because the delay belongs to the fact, so they keep `remaining` above zero until they are due. You can wait until they are due and re-run the drain. Or you can accept that those facts will not reach their subscribers under 0.6. Their payload stays in the `{prefix}_integration_outbox` row (`completed`), so it can be announced again after the roll-forward.

4. **Note processes that are waiting at an `#[Async]` step.** These are `scheduled` rows in `{prefix}_long_processes`, visible in the dashboard's process list. They stall under 0.6, as explained below. Also look for processes suspended on an `AwaitAlarm` (query below).

5. **Note workflow runs that wait** (`Saga::wait()`, schema version 12). They stay parked under any copy that does not know them, 0.9.5 included, and the drain does not count them: a wait can have no end. If they matter, stop starting new runs and let these finish first. The dashboard's workflow page shows them as waiting, or list them:

   ```sh
   wp db query "SELECT workflow_id, handler, opened_at, due_at FROM $(wp db prefix)<consumer prefix>_behaviour_workflow_waits WHERE state = 'open'"
   ```

## Switch the winner

Downgrade or deactivate every plugin that bundles 0.9, so that the newest copy left on the site is 0.6.x. Newest-wins applies across all plugins, so a single 0.9 copy anywhere keeps 0.9 the winner. Check which copy won:

```sh
wp eval 'var_dump( Tangible_DDD_Versions::instance()->winner() );'
```

The winner is authoritative. `TANGIBLE_DDD_VERSION` and the dashboard can show another copy's version, because the first copy to define the constant keeps it.

## After the switch: known 0.6 behaviour

- **Processes at an `#[Async]` step stall until the roll-forward.** Every 0.6.x copy has this defect: an `#[Async]` step re-schedules its continuation before it runs, on every continuation, so the step never runs. Exactly one `{prefix}_process_continue` action stays queued, no step runs twice, and nothing is corrupted. 0.9 fixed the defect, and after the roll-forward it completes these processes. A 0.6-written process of this kind completes under 0.9 too.
- **The three 0.6.x bugs are back** for work that 0.6 does after the switch. The fixed hotfix line `hotfix/0.6.7` is prepared but not released, so the rollback target is a release such as 0.6.6.
  - A NULL or failed `GET_LOCK` can run a process step unlocked.
  - `#[StartsOn]` ignition is check-then-insert again, so two concurrent deliveries can ignite twice.
  - Facts that 0.6 writes are delayed twice again (tangible-cred's `EndpointAuthRefresh` and `BehaviourWorkflowReschedule`). Facts that 0.9 wrote keep their single delay.
- **D3 awaits and alarms.** On WordPress, keyed awaits (`AwaitEvent::keyed`, `AwaitAll::keyed`), `AwaitAny` and a dynamic `AwaitAll` are not supported (register section 4, wp `-`), because 0.6 cannot decode them. A WordPress consumer that used them anyway has processes that 0.6 cannot resume. `AwaitAlarm` does run on WordPress, but 0.6 does not know the class: it reads a process suspended on one as having no await, and the rollback fixtures do not cover what its alarm then does. Before switching, list such processes:

  ```sh
  wp db query "SELECT id, process_class FROM $(wp db prefix)<consumer prefix>_long_processes WHERE status = 'suspended' AND await_mechanism LIKE '%AwaitAlarm%'"
  ```

- **Workflow runs that wait stay parked.** Their wakes have no callback, so each one that comes due shows as a failed `{prefix}_ddd_workflow_wake` action. The wake's own row stays pending, so nothing is lost. 0.9.5 repeats such an action on every relay tick.
- **A workflow run can get up to two more tries.** 0.9.6 and older count them in the result history, which 0.9.7 no longer writes, so an older copy starts counting again for the step a run stands at. Its dashboard also shows fewer passes for runs that 0.9.7 worked on.
- **External effects are not remembered.** A build from before schema version 14 does not read the effect journal, so if its own code calls the same provider for the same work, only the provider's idempotency key stops a second call. Before switching, finish or undo what `wp ddd ops --layer=effect` lists. Keep the table: after rolling forward it stops effects from being performed again.

## Roll forward again

1. Restore the 0.9 builds and confirm the winner as above.
2. Nothing migrates twice. Schema v8 and v10 to v14 are already installed, and the migration ledger skips them. 0.6 left no intent rows for the continuations and timeouts it scheduled, and the stranded scan handles that: it mints no intent while a 0.6-queued action for the process exists.
3. Run one relay tick and check the operator view:

   ```sh
   wp ddd relay --once
   wp ddd ops
   ```

4. Processes that stalled at an `#[Async]` step complete on their next continuation.
5. Workflow runs that wait are woken again from the first relay tick on: a wake that came due in between runs then. An event that arrived in between was not noticed. Its run is asked at its time limit, or when the next awaited event arrives; for a wait without a limit, announce the event again if none is expected.
