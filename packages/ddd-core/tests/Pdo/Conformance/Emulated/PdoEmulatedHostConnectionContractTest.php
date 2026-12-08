<?php

declare(strict_types=1);

namespace TangibleDDD\Core\Tests\Pdo\Conformance\Emulated;

use PHPUnit\Framework\Attributes\Group;
use TangibleDDD\Core\Tests\Pdo\Conformance\Support\PdoHostConnectionContract;

#[Group('pdo')]
#[Group('pdo-emulated')]
final class PdoEmulatedHostConnectionContractTest extends PdoHostConnectionContract {

  protected static function emulatePrepares(): bool {
    return true;
  }
}
