<?php

declare(strict_types=1);

namespace TangibleDDD\Symfony\Tests\Kernel\App\Workflows;

use stdClass;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\ISagaBehaviour;

/** Invite $who, wait for their answer, send. */
final class WaitingStepConfig extends BaseBehaviourConfig implements ISagaBehaviour {

  /** The vocabulary of ContinueWaitingHandler. */
  public const TYPES = [['sfk_waiting_step', self::class]];

  public function __construct(public readonly string $who = '') {
    parent::__construct();
  }

  public function get_behaviour_type(): string {
    return 'sfk_waiting_step';
  }

  public function no_phases(): int {
    return 3;
  }

  protected static function from_json_instance(stdClass|array $rendered_data, ...$params): static {
    return new static((string) (((array) $rendered_data)['who'] ?? ''));
  }
}
