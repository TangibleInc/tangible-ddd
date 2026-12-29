<?php

namespace Examples\Team\CommandHandlers;

class ContinueHandler {
  public function handle(): void {
    $this->event(new PageRequested());
  }
}
