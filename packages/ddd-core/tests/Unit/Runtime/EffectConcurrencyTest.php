<?php

declare(strict_types=1);

namespace TangibleDDD\Core\Tests\Unit\Runtime;

use PHPUnit\Framework\TestCase;
use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Core\Tests\Unit\Fixtures\AcmeConfig;
use TangibleDDD\Infra\IConsumerIdentity;
use TangibleDDD\Runtime\Effects\EffectInProgress;
use TangibleDDD\Runtime\Effects\EffectMiddleware;
use TangibleDDD\Runtime\Effects\EffectResult;
use TangibleDDD\Runtime\Effects\IEffectJournal;
use TangibleDDD\Runtime\Effects\IEffectLock;
use TangibleDDD\Runtime\Effects\IExternalEffectCommand;
use TangibleDDD\Runtime\Effects\RecordEffect;
use TangibleDDD\Runtime\HostDefaults;
use TangibleDDD\Runtime\IHostPortFactory;
use TangibleDDD\Testing\InMemoryEffectJournal;

/** A charge whose provider call runs $meanwhile first: the barrier between the journal lookup and the store. */
final class InterleavedCharge implements IExternalEffectCommand {

  public static int $performs = 0;

  /** @var list<?string> external refs record() received */
  public static array $recorded = [];

  public function __construct(private readonly ?\Closure $meanwhile = null) {}

  public function idempotency_key(): string {
    return 'charge:1';
  }

  public function perform(): EffectResult {
    $ref = 'ch-' . ++self::$performs;
    ($this->meanwhile ?? static fn () => null)();
    return new EffectResult(['charge' => $ref], $ref);
  }

  public function record(EffectResult $r): void {
    self::$recorded[] = $r->external_ref;
  }

  public function failure_command(\Throwable $last): ?ICommand {
    return null;
  }

  public function send(): mixed {
    throw new \LogicException('driven through the middleware');
  }
}

/** The exclusion a host supplies: one holder per key. */
final class ExclusiveEffectLock implements IEffectLock {

  /** @var array<string, true> */
  public array $held = [];

  public function hold(string $key, callable $work): mixed {
    if (isset($this->held[$key])) {
      throw new EffectInProgress("$key is being performed");
    }
    $this->held[$key] = true;
    try {
      return $work();
    } finally {
      unset($this->held[$key]);
    }
  }
}

/** Two workers with one idempotency key (issue #99). */
final class EffectConcurrencyTest extends TestCase {

  private InMemoryEffectJournal $journal;

  protected function setUp(): void {
    HostDefaults::reset_for_tests();
    InterleavedCharge::$performs = 0;
    InterleavedCharge::$recorded = [];
    $this->journal = new InMemoryEffectJournal();
  }

  protected function tearDown(): void {
    HostDefaults::reset_for_tests();
  }

  private function dispatch(InterleavedCharge $command, ?IEffectLock $lock = null): EffectResult {
    return (new EffectMiddleware($this->journal, lock: $lock))->execute($command, static fn (RecordEffect $r) => $r->apply());
  }

  public function test_without_a_lock_both_workers_perform_and_the_result_stored_first_is_kept_and_recorded_once(): void {
    $second = null;
    $first = $this->dispatch(new InterleavedCharge(function () use (&$second): void {
      $second = $this->dispatch(new InterleavedCharge());
    }));

    self::assertSame(2, InterleavedCharge::$performs, 'the journal alone cannot stop the second call');
    self::assertSame('ch-2', $second->external_ref);
    self::assertSame('ch-2', $first->external_ref, 'the late result does not replace the one the domain already recorded');
    self::assertSame(['ch-2'], InterleavedCharge::$recorded);
    self::assertTrue($this->journal->find_entry('charge:1')?->is_recorded());
  }

  public function test_with_a_lock_the_second_worker_is_turned_away_before_perform(): void {
    $lock = new ExclusiveEffectLock();
    $refused = null;
    $first = $this->dispatch(new InterleavedCharge(function () use ($lock, &$refused): void {
      try {
        $this->dispatch(new InterleavedCharge(), $lock);
      } catch (EffectInProgress $e) {
        $refused = $e;
      }
    }), $lock);

    self::assertInstanceOf(EffectInProgress::class, $refused);
    self::assertSame(1, InterleavedCharge::$performs);
    self::assertSame(['ch-1'], InterleavedCharge::$recorded);

    self::assertEquals($first, $this->dispatch(new InterleavedCharge(), $lock), 'its retry gets the journaled result');
    self::assertSame(1, InterleavedCharge::$performs);
  }

  public function test_the_lock_is_held_until_the_result_is_recorded_and_freed_when_recording_fails(): void {
    $lock = new ExclusiveEffectLock();
    $middleware = new EffectMiddleware($this->journal, lock: $lock);

    $held = null;
    try {
      $middleware->execute(new InterleavedCharge(), static function () use ($lock, &$held): never {
        $held = array_keys($lock->held);
        throw new \RuntimeException('domain write failed');
      });
      self::fail('the failure must propagate');
    } catch (\RuntimeException $e) {
      self::assertSame('domain write failed', $e->getMessage());
    }

    self::assertSame(['charge:1'], $held);
    self::assertSame([], $lock->held);
    self::assertSame('ch-1', $this->dispatch(new InterleavedCharge(), $lock)->external_ref);
    self::assertSame(1, InterleavedCharge::$performs, 'the stored result is reused');
  }

  public function test_a_consumer_gets_its_own_journal_and_lock_from_the_host(): void {
    $lock = new ExclusiveEffectLock();
    $asked = [];
    HostDefaults::provide(IHostPortFactory::class, new class($this->journal, $lock, $asked) implements IHostPortFactory {
      /** @param list<string> $asked */
      public function __construct(private readonly IEffectJournal $journal, private readonly IEffectLock $lock, private array &$asked) {}

      public function create(string $port, IConsumerIdentity $consumer, ?object $legacy = null): ?object {
        $this->asked[] = $consumer->prefix();
        return match ($port) {
          IEffectJournal::class => $this->journal,
          IEffectLock::class => $this->lock,
          default => null,
        };
      }
    });
    $config = new AcmeConfig();

    $locked = null;
    (new EffectMiddleware(consumer: $config))->execute(
      new InterleavedCharge(static function () use ($lock, &$locked): void {
        $locked = isset($lock->held['charge:1']);
      }),
      static fn (RecordEffect $r) => $r->apply(),
    );

    self::assertTrue($locked);
    self::assertTrue($this->journal->find_entry('charge:1')?->is_recorded());
    self::assertSame([$config->prefix()], array_values(array_unique($asked)));
  }
}
