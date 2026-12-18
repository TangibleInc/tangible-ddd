<?php

namespace Examples\Team;

class Team extends AggregateRoot {
  public function join(): void {
    $this->event(new MembershipChanged());
  }
}
