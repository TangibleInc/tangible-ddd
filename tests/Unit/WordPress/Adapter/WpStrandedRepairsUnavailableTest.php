<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Unit\WordPress\Adapter;

use PHPUnit\Framework\TestCase;
use TangibleDDD\Application\Process\Repair\RepairUnavailable;
use TangibleDDD\IncorrectUsage;
use TangibleDDD\Tests\Fakes\FakeDDDConfig;
use TangibleDDD\Tests\Fakes\FakeSchema;
use TangibleDDD\WordPress\Adapter\WpStrandedRepairs;

/**
 * A stranded repair asked of a consumer whose schema is below v10 (the
 * migration has not run yet) is refused with RepairUnavailable: a state a
 * correctly built site passes through, so an operator surface can catch it.
 * It is not an IncorrectUsage.
 */
final class WpStrandedRepairsUnavailableTest extends TestCase {

  protected function setUp(): void {
    FakeSchema::reset();
  }

  protected function tearDown(): void {
    FakeSchema::reset();
  }

  /** @return array<string, array{int}> */
  public static function schemas_below_v10(): array {
    return [
      'never migrated' => [0],
      '0.6.6 (v7)' => [7],
      '0.6.16 (v9)' => [9],
    ];
  }

  #[\PHPUnit\Framework\Attributes\DataProvider('schemas_below_v10')]
  public function test_a_repair_below_v10_is_unavailable_and_catchable(int $installed): void {
    $config = new FakeDDDConfig();
    if ($installed > 0) {
      FakeSchema::install($config, $installed);
    }

    try {
      (new WpStrandedRepairs($config))->resume(42);
      self::fail('a repair below v10 must be refused');
    } catch (\RuntimeException $e) {
      self::assertInstanceOf(RepairUnavailable::class, $e);
      self::assertNotInstanceOf(IncorrectUsage::class, $e);
      self::assertStringContainsString('below v10', $e->getMessage());
    }
  }
}
