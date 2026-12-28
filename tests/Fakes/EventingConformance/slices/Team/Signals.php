<?php

namespace Examples\Team;

class Signals {
  public function __construct(private EventsUnitOfWork $pending) {}

  public function run(IIntegrationEventBus $bus): void {
    $this->pending->record(new MembershipChanged());
    $bus->publish(new PageRequested());
  }
}
