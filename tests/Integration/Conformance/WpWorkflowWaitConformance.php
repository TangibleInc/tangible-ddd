<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\Conformance;

use PHPUnit\Framework\Attributes\Group;
use TangibleDDD\Conformance\HostFixture;
use TangibleDDD\Conformance\Scenarios\WorkflowWaitScenarios;

/** WorkflowWaitScenarios on wp: the schema v12 wait tables beside the wp workflow stores and wakeups, on one connection. */
#[Group('wp')]
final class WpWorkflowWaitConformance extends WorkflowWaitScenarios {

  protected function create_fixture(): HostFixture {
    return new WpHostFixture();
  }
}
