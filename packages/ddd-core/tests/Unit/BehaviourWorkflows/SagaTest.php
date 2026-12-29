<?php

declare(strict_types=1);

namespace TangibleDDD\Core\Tests\Unit\BehaviourWorkflows;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TangibleDDD\Application\BehaviourWorkflows\Saga;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ResendConfig;
use TangibleDDD\Domain\Exceptions\InvariantException;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionStatus;
use TangibleDDD\IncorrectUsage;

require_once dirname(__DIR__) . '/Fixtures/Workflow/ReportingFixtures.php';

final class SagaTest extends TestCase {

  /** @var list<string> */
  private array $ran = [];

  private function phase(string $name): \Closure {
    return function () use ($name): BehaviourExecutionResult {
      $this->ran[] = $name;
      return BehaviourExecutionResult::builder(new ResendConfig())(true, $name, BehaviourExecutionStatus::completed);
    };
  }

  public function test_it_runs_exactly_the_phase_the_cursor_names(): void {
    $saga = Saga::sequence($this->phase('wait'), $this->phase('resend'));
    self::assertSame([], $this->ran, 'building the sequence runs nothing');

    self::assertSame('resend', $saga->current(new ResendConfig(), 2)->context['message']);
    self::assertSame(['resend'], $this->ran);
    $saga->current(new ResendConfig(), 1);
    self::assertSame(['resend', 'wait'], $this->ran, 'one-based');
  }

  /** The declared phase count and the sequence disagree: a wiring error, whatever the cursor says. */
  #[TestWith([1])]
  #[TestWith([3])]
  public function test_a_sequence_of_another_length_than_the_config_runs_nothing(int $count): void {
    $saga = Saga::sequence(...array_map(fn (int $i) => $this->phase("p$i"), range(1, $count)));

    try {
      $saga->current(new ResendConfig(), 1);
      self::fail('expected IncorrectUsage');
    } catch (IncorrectUsage $e) {
      self::assertStringContainsString("$count phases", $e->getMessage());
      self::assertStringContainsString(ResendConfig::class, $e->getMessage());
    }
    self::assertSame([], $this->ran);
  }

  /** The stored cursor is data, not wiring. */
  #[TestWith([0])]
  #[TestWith([-1])]
  #[TestWith([3])]
  public function test_a_cursor_outside_the_sequence_runs_nothing(int $phase): void {
    $saga = Saga::sequence($this->phase('wait'), $this->phase('resend'));

    try {
      $saga->current(new ResendConfig(), $phase);
      self::fail('expected InvariantException');
    } catch (InvariantException $e) {
      self::assertStringContainsString("phase $phase", $e->getMessage());
    }
    self::assertSame([], $this->ran);
  }

  public function test_an_empty_or_named_sequence_is_refused(): void {
    foreach ([[], ['wait' => $this->phase('wait')]] as $phases) {
      try {
        Saga::sequence(...$phases);
        self::fail('expected IncorrectUsage');
      } catch (IncorrectUsage $e) {
        self::assertStringContainsString('Saga::sequence()', $e->getMessage());
      }
    }
  }
}
