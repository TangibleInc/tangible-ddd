<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\Conformance;

use PHPUnit\Framework\Attributes\Group;
use TangibleDDD\Conformance\HostFixture;
use TangibleDDD\Conformance\Scenarios\EffectScenarios;

/** EffectScenarios on wp: the schema v14 journal and the key lock behind EffectMiddleware, delivery through the ledger gate. */
#[Group('wp')]
final class WpEffectConformance extends EffectScenarios {

  protected function create_fixture(): HostFixture {
    return new WpHostFixture();
  }
}
