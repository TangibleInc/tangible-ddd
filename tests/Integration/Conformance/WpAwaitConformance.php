<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\Conformance;

use PHPUnit\Framework\Attributes\Group;
use TangibleDDD\Conformance\HostFixture;
use TangibleDDD\Conformance\Scenarios\AwaitScenarios;

/** AwaitScenarios on wp: keyed awaits, any-of with a cancellation, and an await over keys computed at step time. */
#[Group('wp')]
final class WpAwaitConformance extends AwaitScenarios {

  protected function create_fixture(): HostFixture {
    return new WpHostFixture();
  }
}
