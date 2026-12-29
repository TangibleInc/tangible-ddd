<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

/**
 * A wake ended its wait and then did not get through. Work behind the wait
 * may have happened, so no host may try the wake again by itself, whatever
 * the cause (getPrevious()). Re-arming it is the operator's decision that the
 * run goes on from where it stands.
 */
final class RunInterrupted extends \RuntimeException {}
