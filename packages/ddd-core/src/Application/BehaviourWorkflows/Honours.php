<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

/**
 * Names the vocabulary a workflow handler promises to execute in full: a
 * class with `public const TYPES`, a list of [type, config class] pairs.
 *
 *   final class Reporting {
 *     public const TYPES = [
 *       ['notification', NotificationConfig::class],
 *       ['retry', RetryConfig::class],
 *     ];
 *   }
 *
 * A subclass keeps its parent's vocabulary unless it names its own.
 * BehaviourContract::compile() checks the promise.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Honours {

  /** @param class-string $vocabulary */
  public function __construct(public string $vocabulary) {}
}
