<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\V8\Fakes;

use TangibleDDD\Application\Process\AwaitEvent;
use TangibleDDD\Application\Process\Compensates;
use TangibleDDD\Application\Process\LongProcess;
use TangibleDDD\Application\Process\Result;
use TangibleDDD\Tests\Fakes\FakePayload;

/**
 * `reserve` checkpoints, `wait` suspends on V8Fact #n with a one-hour
 * timeout that fails the process, so `unreserve` compensates in a later
 * wake with the checkpoint read back from the row.
 */
final class V8CheckpointProcess extends LongProcess {

  /** @var list<mixed> the checkpoint each `unreserve` received */
  public static array $undone = [];

  public function __construct(public readonly int $n = 1) {
    parent::__construct(null);
  }

  protected function reserve(): Result {
    return new Result(checkpoint: new FakePayload('reservation', $this->n));
  }

  protected function wait(): Result {
    return new Result(await: new AwaitEvent(V8Fact::class, ['n' => $this->n], timeout_seconds: 3600));
  }

  protected function confirm(): Result {
    return new Result();
  }

  #[Compensates('reserve')]
  protected function unreserve(\Throwable $cause, mixed $checkpoint): Result {
    self::$undone[] = $checkpoint;
    return new Result();
  }
}
