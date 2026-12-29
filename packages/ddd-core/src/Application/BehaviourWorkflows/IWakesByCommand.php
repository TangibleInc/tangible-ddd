<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

use TangibleDDD\Application\Commands\ICommand;

/**
 * A workflow handler with a phase that waits (Saga::wait()). The framework
 * wakes its runs through this command, so a wake enters like any other work:
 * by the consumer's own command, which loads what the handler needs.
 *
 * Name the events a phase may wait for with #[Awaits(Event::class)] on the
 * handler. A phase that only waits for a time needs none.
 */
interface IWakesByCommand {

  /**
   * The command that continues this run. It implements ICarriesWorkflowWake
   * and carries $wake as it is. Build it from $wake alone: no handler exists
   * yet.
   */
  public static function wake_command(WorkflowWake $wake): ICommand&ICarriesWorkflowWake;
}
