# Post-wave-5 backlog

Library items raised after the wave-5 gate (`3f22973`). Each is a gap a consumer worked around, not a correctness bug, unless marked.

## Fixed

- **Undo-end resume (correctness, 2026-10-02).** A process that hit its resource budget right after its last compensation step scheduled an `undo-end` continuation that woke into `execute_forward()`, re-ran the failed step and could end `completed`. Fixed on `fix/compensation-resource-budget` (`b0c72ee`): yield only while undo steps remain, and route a process that has a failure message but is not compensating to `execute_compensation()`. Reported by the TXP pipeline (`txp-program`), tests in `packages/ddd-core/tests/Unit/Process/CompensationBudgetTest.php`.

- **E3 note for E1 effects (2026-10-02).** ddd-symfony's `CompiledSubscriptionRegistry::failure_command_of()` checked `instanceof IExternalEffectCommand`, so a handler-class (E1) effect command, an `IEffectCommand` handled by an `IExternalEffectHandler`, never had its failure command recorded in the delivery ledger note: `ddd:ops:list --layer=delivery` showed the exhausted pair without `failure_command`/`failure_command_at`. Core already fired the command (it checks `IEffectCommand`). Fixed on `fix/effect-failure-command`; test `FailureCommandNoteTest::test_an_exhausted_handler_class_effect_pair_records_its_failure_command`. Reported by TXP slice billing-accounts.

## Open (from TXP PR #4, slice process-kernel)

| Id | Kind | Gap | TXP workaround |
|---|---|---|---|
| PK-S1 | soft | `ddd:ops:stranded --fail` has no `--compensate` option, although `FailStrandedProcess` takes `compensate: true` | each saga context dispatches `FailStrandedProcess(compensate: true)` from its own console command |
| PK-Q1 | gap | the ddd-symfony `process` operator layer does not list quarantined processes (`failed` with a `quarantine_reason`); the plain-PHP host does. On Symfony they show only through an exhausted wakeup intent | the wakeup-layer item plus a runbook read of `ddd_processes.quarantine_reason` |
| PK-W1 | soft | no library repair command for failed workflow items or failed workflows. (Since the release after 0.9.5 a rescheduled run does run its failed items again, so an item is listed as failed only when no retry is left) | each workflow slice ships its own re-run console command |

## Decided, not done yet

| Id | Decision | What it takes |
|---|---|---|
| OPS-1 | DDDash, the WordPress admin dashboard, is to be rewritten as a terminal UI. No date (Titus, 2026-12-30). One view of everything that needs attention, with its repairs, belongs in that rewrite. Until then `wp ddd ops` is the place for it, and the present dashboard gets no operator tab. | The rewrite should read the core operator view (`Runtime/Ops/IOperatorView`), so that it works on every host. WordPress does not implement it yet: `WpOperatorView` returns arrays with the same fields. Only the outbox repairs (`--retry`, `--replay`, `--discard`) go through a command bus; the others leave no audit record. |
| CS-1 | Control structures are written `if( $x )` everywhere: no space after the keyword, one space inside the parentheses, for `if`, `elseif`, `foreach`, `for`, `while`, `switch`, `catch` and `match`. Calls and declarations keep no inner space: `foo($a)`. This is the style in `AGENTS.md` (from #62); Titus confirmed on 2026-12-02 that it wins over the formatter. | `.php-cs-fixer.dist.php` enforces `spaces_inside_parentheses: none`, which cannot tell a control structure from a call, and php-cs-fixer has no built-in rule for `if( $x )`. Add a custom fixer for the eight keywords, keep the existing rule for calls, and run `composer cs:fix`: about 2,070 control structures in 402 files under the formatter's directories, whitespace only. Do it as one PR that changes nothing else, with the full gate, when no other branch is open against `future` (it conflicts with all of them). Then drop the "does not follow it yet" paragraph from `AGENTS.md`. The code that came from 0.6 (about 1,200 more `if ($x)`) is not swept: it converts as files are changed, as `AGENTS.md` says. |

## For Titus to decide (from TXP billing-ledger, `ApplySubscriptionChange`)

Both make process step lists read as the business story (see the "Step names" section of the `LongProcess` docblock). Neither is covered today; neither is approved.

| Id | Observation | What exists today | Possible shape |
|---|---|---|---|
| LP-F1 | A process whose first real step fails compensates nothing: `begin_compensation()` starts at `undo_index = -1`, so the process just ends `failed` (plus the `ProcessFailed` signal). TXP added a no-op `open()` step only so `#[Compensates('open')] close()` runs on any failure | no on-failure hook on `LongProcess` | an optional `protected function on_failed(\Throwable $cause, mixed $payload): Result` (or `#[OnFailure]` method) the runner calls once after compensation finishes, before `ProcessFailed`; its commands dispatch like a compensation's |
| LP-T1 | Await timeouts can only `TIMEOUT_FAIL` or `TIMEOUT_PROCEED` (null to the next step). An external call with a probe on timeout becomes a push / probe / settle triple of steps | `timeout_seconds` + `on_timeout` on `AwaitEvent`/`AwaitAll`/`AwaitAny`, `within()`/`until()` on `AwaitAny` | a third policy declared on the await, e.g. `->on_timeout_probe(new ProbeCommand(...), retry_within: 600)`: on timeout the runner dispatches the probe and re-arms the same await with the new deadline (once, or N times), then fails or proceeds |

PK items (table above the LP section), suggested shape when picked up: PK-S1 is a `--compensate` flag on the existing command; PK-Q1 is an `IOperatorItemSource` for quarantined rows in ddd-symfony (mirror `PdoOperatorView`'s source) with a `quarantined` label; PK-W1 is a core `RetryWorkflowItem` / `RetryWorkflow` repair pair plus `ddd:ops:workflows --retry`, and the operator item showing "exhausted" instead of an attempts ratio once an item is terminal. Each needs a conformance scenario or host test.
