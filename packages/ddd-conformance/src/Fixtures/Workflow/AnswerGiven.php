<?php

declare(strict_types=1);

namespace TangibleDDD\Conformance\Fixtures\Workflow;

use TangibleDDD\Application\Process\IAwaitKeyed;
use TangibleDDD\Domain\Events\IntegrationEvent;

/** Someone answered a WaitingReport: the event its runs wait for, keyed by who. */
final class AnswerGiven extends IntegrationEvent implements IAwaitKeyed {

  /** @param array<string, mixed> $details */
  public function __construct(
    public readonly string $who,
    public readonly string $answer = '',
    public readonly array $details = [],
  ) {}

  public function await_key(): ?string {
    return $this->who;
  }

  protected static function prefix(): string {
    return 'conformance';
  }
}
