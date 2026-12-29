<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

/**
 * A wake failed and its wait is still open. Nothing happened, so a host may
 * always try the wake again, whatever the cause (getPrevious()).
 */
final class WaitStillOpen extends \RuntimeException {}
