<?php

declare(strict_types=1);

namespace TangibleDDD\Core\Tests\Unit\Process;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TangibleDDD\Application\Process\AwaitAll;
use TangibleDDD\Application\Process\AwaitEvent;
use TangibleDDD\Application\Process\IAwaitKeyed as OldName;
use TangibleDDD\Domain\Events\IAwaitKeyed;
use TangibleDDD\Domain\Events\IntegrationEvent;

/** Uses the domain layer only, as an event should (DDD-L1). */
final class ProfileChanged extends IntegrationEvent implements IAwaitKeyed {

  public function __construct(public readonly string $learner = 'ann') {}

  public function await_key(): ?string {
    return $this->learner;
  }
}

/** Written before the interface moved to the domain layer. */
final class ProfileChangedBefore extends IntegrationEvent implements OldName {

  public function __construct(public readonly string $learner = 'ann') {}

  public function await_key(): ?string {
    return $this->learner;
  }
}

final class AwaitKeyedTest extends TestCase {

  /** @param class-string<ProfileChanged|ProfileChangedBefore> $event */
  #[TestWith([ProfileChanged::class])]
  #[TestWith([ProfileChangedBefore::class])]
  public function test_an_event_reports_its_key_under_either_name(string $event): void {
    $one = AwaitEvent::keyed($event, 'ann');
    self::assertTrue($one->accepts(new $event('ann')));
    self::assertFalse($one->accepts(new $event('bob')));

    $all = AwaitAll::keyed($event, ['ann', 'bob'], 60)->accumulate(new $event('ann'));
    self::assertFalse($all->is_satisfied());
    self::assertTrue($all->accumulate(new $event('bob'))->is_satisfied());
  }

  /** It is in the stored state of suspended processes, so it keeps the old name for good. */
  public function test_the_stored_marker_of_a_keyed_await_does_not_change(): void {
    self::assertSame(
      ['TangibleDDD\Application\Process\IAwaitKeyed', 'await_key'],
      AwaitAll::keyed(ProfileChanged::class, ['ann'], 60)->to_array()['key_by'],
    );
  }
}
