<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

/**
 * This try of a wake failed before it changed anything: usually the wait is
 * still open. A host may always try the wake again, whatever the cause
 * (getPrevious()).
 */
final class WakeNotAnswered extends \RuntimeException {}
