<?php

declare(strict_types=1);

namespace TangibleDDD\Symfony\Tests\Kernel\App\Events;

use TangibleDDD\Application\Process\IAwaitKeyed;
use TangibleDDD\Domain\Events\DomainEvent;
use TangibleDDD\Domain\Events\IAnnouncesIntegration;
use TangibleDDD\Domain\Events\IIntegrationEvent;
use TangibleDDD\Domain\Events\IntegrationBehaviour;

/** What ContinueWaitingHandler's runs wait for. */
final class AnswerArrived extends DomainEvent implements IAnnouncesIntegration, IIntegrationEvent, IAwaitKeyed {
  use IntegrationBehaviour;

  public function __construct(public readonly string $who) {}

  public function payload(): array {
    return $this->integration_payload();
  }

  public function await_key(): ?string {
    return $this->who;
  }
}
