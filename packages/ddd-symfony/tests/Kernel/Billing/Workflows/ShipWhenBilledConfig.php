<?php

declare(strict_types=1);

namespace TangibleDDD\Symfony\Tests\Kernel\Billing\Workflows;

use stdClass;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\ISagaBehaviour;

/** Wait until $widget_id is billed, then ship it. */
final class ShipWhenBilledConfig extends BaseBehaviourConfig implements ISagaBehaviour {

  /** The vocabulary of ShipWhenBilledHandler. */
  public const TYPES = [['bil_ship_when_billed', self::class]];

  public function __construct(public readonly string $widget_id = '') {
    parent::__construct();
  }

  public function get_behaviour_type(): string {
    return 'bil_ship_when_billed';
  }

  public function no_phases(): int {
    return 2;
  }

  protected static function from_json_instance(stdClass|array $rendered_data, ...$params): static {
    return new static((string) (((array) $rendered_data)['widget_id'] ?? ''));
  }
}
