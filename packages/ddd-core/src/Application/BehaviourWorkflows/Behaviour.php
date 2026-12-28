<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

/**
 * Marks the protected handler method that executes one config class, the one
 * its first parameter names:
 *
 *   #[Behaviour]
 *   protected function notify(NotificationConfig $config, WorkItem $item, ?BehaviourExecutionResult $previous): BehaviourExecutionResult
 *
 * The item and the previous result may be left out from the end. A config
 * that implements ISagaBehaviour returns a Saga instead. An override has to
 * repeat the attribute.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class Behaviour {

  /** @param list<list<string>> $plans All supported orders, including retained historical ones. */
  public function __construct(public array $plans = []) {}
}
