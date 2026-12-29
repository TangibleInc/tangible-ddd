<?php

declare(strict_types=1);

namespace TangibleDDD\Domain\Events;

/**
 * An integration event that says what it is about, as one key: a job id, a
 * request reference, `learner:5`. Whoever waits for that key finds the event
 * without looking at every other one: a long-running process or a saga phase
 * with AwaitEvent::keyed() or AwaitAll::keyed(). They accept the event only
 * when await_key() equals their key.
 *
 * It is part of the event, so it lives in the domain layer (DDD-L1).
 *
 * Return null (or '') when this instance answers no keyed await.
 */
interface IAwaitKeyed {

  public function await_key(): ?string;
}
