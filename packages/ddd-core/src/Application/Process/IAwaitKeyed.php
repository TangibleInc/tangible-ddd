<?php

declare(strict_types=1);

namespace TangibleDDD\Application\Process;

/**
 * The former name of TangibleDDD\Domain\Events\IAwaitKeyed. Implement that
 * one: a domain event may not depend on the application layer (DDD-L1).
 *
 * This name stays, because events released up to 0.9.5 implement it and
 * AwaitAll::BY_AWAIT_KEY stores it with suspended processes.
 */
interface IAwaitKeyed extends \TangibleDDD\Domain\Events\IAwaitKeyed {}
