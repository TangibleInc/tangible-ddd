<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

use TangibleDDD\Application\Process\AwaitAlarm;
use TangibleDDD\Application\Process\AwaitEvent;
use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\Exceptions\InvariantException;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionStatus;
use TangibleDDD\Domain\ValueObjects\Behaviours\ISagaBehaviour;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItem;
use TangibleDDD\IncorrectUsage;
use TangibleDDD\Runtime\Support\Log;

/**
 * WorkflowHandler's half of a saga wait: park the run when a phase says it is
 * waiting, keep every other dispatch away from it, and on a wake ask the phase
 * again and act on its answer. WorkflowWaits is the other half.
 *
 * Nothing here runs, or queries anything, for a handler that does not
 * implement IWakesByCommand.
 *
 * @internal part of WorkflowHandler
 * @phpstan-require-extends WorkflowHandler
 */
trait ParksRuns {

  private ?WorkflowWaits $waits = null;

  /** @var array{WorkItem, Result}|null the item and answer of a phase that just said it waits, until both are stored */
  private ?array $parking = null;

  /** For a host that wires services itself; elsewhere they come from HostDefaults. */
  public function use_waits(WorkflowWaits $waits): void {
    $this->waits = $waits;
  }

  /** The waiting phase the item stands at, or null. Only a handler with sagas has one. */
  protected function waiting_phase_of(BaseBehaviourConfig $config, WorkItem $item, ?BehaviourExecutionResult $previous): ?WaitingPhase {
    return null;
  }

  private function waits_if_any(): ?WorkflowWaits {
    return $this->waits ??= $this->infra_config === null ? null : WorkflowWaits::of_host($this->infra_config);
  }

  private function waits(): WorkflowWaits {
    return $this->waits_if_any() ?? throw new IncorrectUsage(sprintf(
      '%s has a phase that waits, but nowhere to keep it. Pass IDDDConfig to the parent constructor; on WordPress the framework\'s migration has to have run; the plain PHP host has no workflow waits',
      static::class
    ));
  }

  /**
   * Checked when a saga with a waiting phase starts, before its first phase
   * does anything. Not later: a run that waits already must be able to end,
   * whatever has become of its events since.
   */
  final protected function assert_can_park(): void {
    $this->waits_to_park_in()->assert_registered(static::class);
  }

  private function waits_to_park_in(): WorkflowWaits {
    if( !$this instanceof IWakesByCommand ) {
      throw new IncorrectUsage(static::class . ' has a phase that waits, so it must implement IWakesByCommand');
    }
    return $this->waits();
  }

  // ── Parking ──────────────────────────────────────────────────────────────

  /** The run has reached a waiting phase in an ordinary dispatch. */
  final protected function ask_or_park(
    WaitingPhase $phase,
    BaseBehaviourConfig $config,
    WorkItem $item,
    ?BehaviourExecutionResult $previous
  ): BehaviourExecutionResult {
    if( $previous?->status === BehaviourExecutionStatus::waiting && $previous->phase === $item->phase ) {
      // Parked by a release that stored no wait (0.9.5 and before). There, the
      // consumer released the item itself, and that was the end of the wait.
      return Result::completed('Released by its consumer')->to_execution_result($config, $item->phase);
    }
    $answer = $phase->ask();
    if( $answer->status === BehaviourExecutionStatus::waiting ) {
      $this->assert_can_be_woken($answer, $item);
      $this->parking = [$item, $answer];
    }
    return $answer->to_execution_result($config, $item->phase);
  }

  private function assert_can_be_woken(Result $answer, WorkItem $item): void {
    $waits = $this->waits_to_park_in();
    $step = $this->item_repo->get_for_step($item->workflow_id, $item->behaviour_idx, $item->phase);
    if( count($step) !== 1 ) {
      throw new IncorrectUsage(sprintf('A phase that waits has one work item; phase %d of workflow #%d has %d', $item->phase, $item->workflow_id, count($step)));
    }
    if( $answer->on instanceof AwaitAlarm ) {
      return;
    }
    $awaited = array_map(
      static fn(AwaitEvent $branch) => ltrim($branch->event_class, '\\'),
      $answer->on instanceof AwaitEvent ? [$answer->on] : $answer->on->answers
    );
    $missing = array_diff($awaited, WorkflowWaits::events_of(static::class));
    if( $missing !== [] ) {
      throw new IncorrectUsage(sprintf('%s waits for %s but does not declare it: add #[Awaits(...)] to the class, or nothing would wake the run', static::class, implode(', ', $missing)));
    }
    $waits->assert_can_end($awaited, $answer->limit);
  }

  private function park(BehaviourWorkflow $workflow): void {
    [$item, $answer] = $this->parking;
    $this->parking = null;
    $this->waits()->open(static::class, $workflow, $answer, fn() => $this->save_and_check($workflow, $item));
  }

  /** While a wait is open only its own wake may touch the run. */
  private function is_parked(BehaviourWorkflow $workflow): bool {
    $id = $workflow->get_id();
    if( !$this instanceof IWakesByCommand || $id === null ) {
      return false;
    }
    $waits = $this->waits_if_any();
    if( $waits === null ) {
      return false;
    }
    if( $waits->open_wait_of($id) !== null ) {
      Log::write(null, "[ddd-workflow] workflow #$id is waiting; a dispatch that is not its wake leaves it alone", 'info');
      return true;
    }
    $waits->forget_finished($id);
    return false;
  }

  // ── Waking ───────────────────────────────────────────────────────────────

  private function answer_wake(BehaviourWorkflow $workflow, WorkflowWake $wake): void {
    $this->validate_workflow($workflow);
    $this->current_workflow = $workflow;
    $waits = $this->waits();
    $wait = $waits->find($wake->wait_id);

    if( $wait === null || ($wait->state !== WaitState::Open && $wait->settled_by !== $wake->key) ) {
      $wake->mark_answered(); // over since this wake was sent
      return;
    }
    if( $wait->state !== WaitState::Open ) {
      $this->pick_up($workflow, $wait, $wake);
      return;
    }
    if( !$workflow->is_active() || !$wait->stands_at($workflow->get_current_idx(), $workflow->get_current_phase()) ) {
      Log::write(null, "[ddd-workflow] workflow #{$wait->workflow_id} ended or moved while it was waiting; its wait is dropped", 'warning');
      $waits->discard($wait, $wake);
      $wake->mark_answered();
      return;
    }

    $config = $workflow->get_current();
    $item = $this->item_repo->get_for_step($wait->workflow_id, $wait->behaviour_idx, $wait->phase)[0];
    try {
      $phase = $this->waiting_phase_of($config, $item, $workflow->get_current_result())
        ?? throw new IncorrectUsage(sprintf('Workflow #%d waits at phase %d of "%s", which is no longer a phase that waits', $wait->workflow_id, $wait->phase, $config->get_behaviour_type()));
      $answer = $phase->ask($wake->event);
    } catch( InvariantException $e ) {
      Log::write(null, "[ddd-workflow] InvariantException in the waiting phase of workflow {$wait->workflow_id}: {$e->getMessage()}", 'error');
      WorkflowPasses::add($wait->workflow_id, $wait->behaviour_idx, $wait->phase, BehaviourExecutionStatus::failed, []);
      $workflow->fail();
      $waits->discard($wait, $wake, fn() => $this->save_and_check($workflow));
      $wake->mark_answered();
      return;
    }

    if( $answer->status === BehaviourExecutionStatus::failed ) {
      throw new \RuntimeException("the waiting phase could not tell: {$answer->message}"); // still open, so the wake is tried again
    }
    if( $answer->status === BehaviourExecutionStatus::waiting ) {
      if( !$wake->at_limit ) {
        WorkflowPasses::add($wait->workflow_id, $wait->behaviour_idx, $wait->phase, $answer->status, [$item->item_key => $item->status->value]);
        $wake->mark_answered();
        return;
      }
      $answer = $wait->goes_on ? Result::completed('The time is up') : Result::cancelled('The time limit was reached');
    }

    $result = $answer->to_execution_result($config, $item->phase);
    $settled = $waits->settle($wait, $wake, function() use ($workflow, $item, $result): void {
      $this->apply_result_to_item($item, $result);
      $workflow->advance($result);
      $this->save_and_check($workflow, $item);
    });
    if( !$settled ) {
      $wake->mark_answered(); // another wake ended the wait first
      return;
    }
    WorkflowPasses::add($wait->workflow_id, $wait->behaviour_idx, $wait->phase, $result->status, [$item->item_key => $item->status->value]);
    $wake->mark_went_on();
    if( $workflow->is_active() ) {
      $this->run_from_where_it_stands($workflow);
    }
  }

  /**
   * This wake ended the wait in an earlier try, which did not get through. It
   * goes on by itself only when nothing behind the wait has begun; otherwise
   * once for every time an operator re-arms it.
   */
  private function pick_up(BehaviourWorkflow $workflow, WorkflowWait $wait, WorkflowWake $wake): void {
    $waits = $this->waits();
    if( !$workflow->is_active() || $waits->open_wait_of($wait->workflow_id) !== null ) {
      $wake->mark_went_on(); // it ended or waits again, so that try did get through
      return;
    }
    if( $wait->state === WaitState::Rearmed ) {
      if( !$waits->take_up($wait) ) {
        $wake->mark_answered();
        return;
      }
    } elseif( $wait->state === WaitState::Interrupted || $this->has_begun($workflow) ) {
      throw new RunInterrupted(sprintf(
        'Workflow #%d went on after its wait and did not get through. It stands at behaviour %d, phase %d; what it did from there on is unknown. Re-arm this wake to run on from there',
        $wait->workflow_id, $workflow->get_current_idx(), $workflow->get_current_phase()
      ));
    }
    $wake->mark_went_on();
    $this->run_from_where_it_stands($workflow);
  }

  /** Whether any step from where the run stands has a work item. A pass stores the run only when it ends, so a dead one may have got further. */
  private function has_begun(BehaviourWorkflow $workflow): bool {
    $here = [$workflow->get_current_idx(), $workflow->get_current_phase()];
    foreach( $workflow->get_behaviour_configs() as $idx => $config ) {
      $phases = $config instanceof ISagaBehaviour ? $config->no_phases() : 1;
      for( $phase = 1; $phase <= $phases; $phase++ ) {
        if( [$idx, $phase] >= $here && !$this->item_repo->get_for_step((int) $workflow->get_id(), $idx, $phase)->empty() ) {
          return true;
        }
      }
    }
    return false;
  }

  /**
   * Save, then read back. Not every repository reports a failed write (the
   * WordPress ones do not), and a wait must never commit without its run.
   */
  private function save_and_check(BehaviourWorkflow $workflow, ?WorkItem $item = null): void {
    if( $item !== null ) {
      $this->item_repo->save($item);
    }
    $this->workflow_repo->save($workflow);

    $where = static fn(BehaviourWorkflow $w) => [$w->get_current_idx(), $w->get_current_phase(), $w->is_complete(), $w->is_failed()];
    $id = (int) $workflow->get_id();
    if( $where($this->workflow_repo->get_by_id($id)) !== $where($workflow)
      || ($item !== null && $this->item_repo->get_by_id((int) $item->get_id())->status !== $item->status) ) {
      throw new \RuntimeException("Workflow #$id was not stored as saved; its wait is rolled back with it");
    }
  }
}
