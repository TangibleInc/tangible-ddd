<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\Conformance;

use PHPUnit\Framework\Attributes\Group;
use TangibleDDD\Conformance\HostFixture;
use TangibleDDD\Conformance\Scenarios\EffectStateScenarios;

/** EffectStateScenarios on wp: performed, then recorded, in the schema v14 journal. */
#[Group('wp')]
final class WpEffectStateConformance extends EffectStateScenarios {

  protected function create_fixture(): HostFixture {
    return new WpHostFixture();
  }
}
