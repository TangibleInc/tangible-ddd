<?php

declare(strict_types=1);

namespace TangibleDDD\Core\Tests\Unit\BehaviourWorkflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TangibleDDD\Application\BehaviourWorkflows\Result;
use TangibleDDD\Application\BehaviourWorkflows\Saga;
use TangibleDDD\Application\BehaviourWorkflows\WaitLimit;
use TangibleDDD\Application\Process\AwaitAlarm;
use TangibleDDD\Application\Process\AwaitAll;
use TangibleDDD\Application\Process\AwaitAny;
use TangibleDDD\Application\Process\AwaitEvent;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\FieldChanged;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ResendConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionStatus as Status;
use TangibleDDD\IncorrectUsage;

require_once dirname(__DIR__) . '/Fixtures/Workflow/ReportingFixtures.php';
require_once dirname(__DIR__) . '/Fixtures/Workflow/WaitFixtures.php';

/** What a behaviour returns, and what the run stores for it. */
final class ResultTest extends TestCase {

  /** @return iterable<string, array{Result, Status, bool, string}> */
  public static function outcomes(): iterable {
    yield 'completed' => [Result::completed(), Status::completed, true, ''];
    yield 'completed, with a note' => [Result::completed('Mail sent'), Status::completed, true, 'Mail sent'];
    yield 'skipped' => [Result::skipped('No mail configured'), Status::skipped, true, 'No mail configured'];
    yield 'failed' => [Result::failed('Locked'), Status::failed, false, 'Locked'];
    yield 'cancelled' => [Result::cancelled('Superseded'), Status::cancelled, false, 'Superseded'];
  }

  #[DataProvider('outcomes')]
  public function test_an_outcome_is_stored_with_its_config_type_and_phase(Result $result, Status $status, bool $success, string $message): void {
    $stored = $result->to_execution_result(new ResendConfig(), 2);

    self::assertSame(['resend', 2, $status, $success, ['message' => $message]], [$stored->type, $stored->phase, $stored->status, $stored->success, $stored->context]);
    self::assertNotNull($stored->timestamp);
  }

  public function test_a_saga_phase_may_return_it(): void {
    $saga = Saga::sequence(static fn () => Result::completed('one'), static fn () => Result::skipped('two'));

    $stored = $saga->current(new ResendConfig(), 2);

    self::assertSame([Status::skipped, 2, 'two'], [$stored->status, $stored->phase, $stored->context['message']]);
  }

  public function test_an_await_keeps_what_it_waits_for_and_its_limit(): void {
    $edit = new AwaitEvent(FieldChanged::class, ['learner_id' => 5]);

    $open = Result::await($edit, WaitLimit::none());
    self::assertSame([Status::waiting, $edit], [$open->status, $open->on]);
    self::assertNull($open->limit?->seconds);

    $limited = Result::await(AwaitAny::of($edit), WaitLimit::leave_after(3600));
    self::assertSame([3600, false], [$limited->limit?->seconds, $limited->limit?->goes_on]);
    self::assertTrue(Result::await($edit, WaitLimit::go_on_after(60))->limit?->goes_on);
  }

  public function test_an_alarm_is_its_own_limit(): void {
    self::assertNull(Result::await(AwaitAlarm::after(120))->limit);

    $this->expectException(IncorrectUsage::class);
    Result::await(AwaitAlarm::after(120), WaitLimit::none());
  }

  /** @return iterable<string, array{\Closure, string}> */
  public static function refused(): iterable {
    $edit = static fn (mixed ...$more) => new AwaitEvent(FieldChanged::class, ['learner_id' => 5], ...$more);
    yield 'no limit' => [static fn () => Result::await($edit()), 'WaitLimit'];
    yield 'gathers several' => [static fn () => Result::await(AwaitAll::keyed(FieldChanged::class, ['a'], 60), WaitLimit::none()), 'AwaitAll'];
    yield 'its own timeout' => [static fn () => Result::await($edit(timeout_seconds: 60), WaitLimit::none()), 'WaitLimit'];
    yield 'a branch with its own timeout' => [static fn () => Result::await(AwaitAny::of($edit(timeout_seconds: 60)), WaitLimit::none()), 'WaitLimit'];
    yield 'its own relative deadline' => [static fn () => Result::await(AwaitAny::of($edit())->within(60), WaitLimit::none()), 'WaitLimit'];
    yield 'its own absolute deadline' => [static fn () => Result::await(AwaitAny::of($edit())->until(new \DateTimeImmutable('+1 hour')), WaitLimit::none()), 'WaitLimit'];
    yield 'a cancelling branch' => [static fn () => Result::await(AwaitAny::of($edit())->cancelled_by($edit()), WaitLimit::none()), 'Result::cancelled()'];
  }

  #[DataProvider('refused')]
  public function test_an_await_the_runner_could_not_honour_is_refused(\Closure $await, string $mention): void {
    try {
      $await();
      self::fail('expected IncorrectUsage');
    } catch (IncorrectUsage $e) {
      self::assertStringContainsString($mention, $e->getMessage());
    }
  }

  #[TestWith([0])]
  #[TestWith([-1])]
  public function test_a_limit_is_a_positive_number_of_seconds(int $seconds): void {
    foreach (['go_on_after', 'leave_after'] as $limit) {
      try {
        WaitLimit::$limit($seconds);
        self::fail('expected IncorrectUsage');
      } catch (IncorrectUsage $e) {
        self::assertStringContainsString("WaitLimit::$limit()", $e->getMessage());
      }
    }
  }

  public function test_a_waiting_phase_is_handed_the_event_and_answers_with_a_result(): void {
    $edit = new FieldChanged(5, 'email');
    $phase = Saga::wait(static fn (?FieldChanged $event) => $event === null ? Result::await(AwaitAlarm::after(1)) : Result::completed($event->field));

    self::assertSame(Status::waiting, $phase->ask()->status);
    self::assertSame('email', $phase->ask($edit)->message);

    $this->expectException(IncorrectUsage::class);
    $this->expectExceptionMessage('not bool');
    Saga::wait(static fn () => true)->ask();
  }

  public function test_only_the_runner_asks_a_waiting_phase(): void {
    $saga = Saga::sequence(Saga::wait(static fn () => self::fail('asked')), static fn () => Result::completed());
    self::assertTrue($saga->has_waiting_phase());
    self::assertFalse(Saga::sequence(static fn () => Result::completed())->has_waiting_phase());

    $this->expectException(IncorrectUsage::class);
    $saga->current(new ResendConfig(), 1);
  }

  /** The phase that waits is asked again on every wake, so it has to be marked. */
  public function test_an_await_from_an_ordinary_phase_is_refused(): void {
    $saga = Saga::sequence(static fn () => Result::await(AwaitAlarm::after(1)), static fn () => Result::completed());

    $this->expectException(IncorrectUsage::class);
    $this->expectExceptionMessage('Saga::wait()');
    $saga->current(new ResendConfig(), 1);
  }
}
