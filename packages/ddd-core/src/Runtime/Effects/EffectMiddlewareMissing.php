<?php

declare(strict_types=1);

namespace TangibleDDD\Runtime\Effects;

use TangibleDDD\IncorrectUsage;

/** An effect command reached the handler stage of a command bus that has no EffectMiddleware. */
final class EffectMiddlewareMissing extends IncorrectUsage {

  public function __construct(string $command) {
    parent::__construct(
      "$command is an effect command and needs EffectMiddleware on the command bus: add it between "
      . 'CorrelationMiddleware and the transaction middleware.'
    );
  }
}
