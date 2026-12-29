<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Adapter;

use TangibleDDD\Domain\Events\IIntegrationEvent;
use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\Runtime\IFactObserver;
use TangibleDDD\Runtime\Outbox\OutboxRecord;

/**
 * The wp IFactObserver: notes that the consumer published in this request
 * (WpQueueStarter starts Action Scheduler's queue at shutdown), then runs
 * the inner observer (the touches indexer). The note comes first, so an
 * inner observer's error cannot stop the queue from starting.
 */
final class QueueStartingFactObserver implements IFactObserver {

  public function __construct(
    private readonly IFactObserver $inner,
    private readonly IDDDConfig $config,
  ) {}

  public function observe(IIntegrationEvent $e, OutboxRecord $r): void {
    WpQueueStarter::note($this->config);
    $this->inner->observe($e, $r);
  }
}
