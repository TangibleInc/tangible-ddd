<?php

declare(strict_types=1);

namespace TangibleDDD\Application\Process\Repair;

/**
 * The repair exists, but not for this consumer as it is installed: its
 * schema has not reached the version the repair needs (the migration has not
 * run yet, or failed and is waiting out its retry window). Nothing was
 * written; run the migration and ask again.
 *
 * A \RuntimeException, not an IncorrectUsage: a correctly built site reaches
 * this through normal operation (an operator asks between a deploy and the
 * first migration), so an operator surface catches it and prints the message.
 * ProcessNotStranded is its sibling for a repair refused by a guard.
 */
final class RepairUnavailable extends \RuntimeException {}
