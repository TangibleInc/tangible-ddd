<?php

declare(strict_types=1);

namespace TangibleDDD\Core\Tests\Unit\Fixtures\Workflow;

use TangibleDDD\Application\BehaviourWorkflows\AttributedWorkflowHandler;
use TangibleDDD\Application\BehaviourWorkflows\Behaviour;
use TangibleDDD\Application\BehaviourWorkflows\Honours;
use TangibleDDD\Application\BehaviourWorkflows\Result;
use TangibleDDD\Application\Process\AwaitAlarm;
use TangibleDDD\Application\Process\IAwaitKeyed;
use TangibleDDD\Domain\Events\IntegrationEvent;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItem;

/** An ordinary behaviour that returns the short Result; item 'skip' is skipped and item 'wait' tries to wait. */
#[Honours(NoticeVocabulary::class)]
final class BriefReporting extends AttributedWorkflowHandler {
  use ReportingSteps;

  #[Behaviour]
  protected function notice(NoticeConfig $config, WorkItem $item): Result {
    $this->journal->add('notice:' . $item->item_key);
    return match( $item->item_key ) {
      'skip' => Result::skipped('nobody to tell'),
      'wait' => Result::await(AwaitAlarm::after(60)),
      default => in_array($item->item_key, $this->failing, true) ? Result::failed('mail server down') : Result::completed('sent'),
    };
  }
}

/** A learner's profile field changed. It names the learner and the field, never the value. */
final class FieldChanged extends IntegrationEvent implements IAwaitKeyed {

  public function __construct(
    public readonly int $learner_id = 5,
    public readonly string $field = 'email',
  ) {}

  public function await_key(): ?string {
    return self::key($this->learner_id);
  }

  public static function key(int $learner_id): string {
    return "learner:$learner_id";
  }

  protected static function prefix(): string {
    return 'acme';
  }
}
