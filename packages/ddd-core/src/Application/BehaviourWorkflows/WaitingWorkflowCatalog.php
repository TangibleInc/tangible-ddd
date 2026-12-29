<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

/**
 * The workflow handlers of a container whose runs can wait, known without
 * building any of them. Services tagged `ddd.waiting_workflow` end up here:
 *
 *   _instanceof:
 *     TangibleDDD\Application\BehaviourWorkflows\IWakesByCommand:
 *       tags: ['ddd.waiting_workflow']
 */
final class WaitingWorkflowCatalog {

  public const TAG = 'ddd.waiting_workflow';

  /** @param list<class-string<IWakesByCommand>> $handlers */
  public function __construct(private readonly array $handlers = []) {}

  /** @return list<class-string<IWakesByCommand>> */
  public function all(): array {
    return $this->handlers;
  }
}
