<?php

declare(strict_types=1);

namespace TangibleDDD\Core\Tests\Pdo\Conformance\Native;

use PHPUnit\Framework\Attributes\Group;
use TangibleDDD\Core\Tests\Pdo\Conformance\Support\PdoHostConnectionContract;

#[Group('pdo')]
#[Group('pdo-native')]
final class PdoNativeHostConnectionContractTest extends PdoHostConnectionContract {

  protected static function emulatePrepares(): bool {
    return false;
  }
}
