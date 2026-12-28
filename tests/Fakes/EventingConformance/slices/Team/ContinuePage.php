<?php

namespace Examples\Team;

class ContinuePage extends SelfHandlingCommand {
  protected function handle(): void {
    $this->event(new PageRequested());
  }
}
