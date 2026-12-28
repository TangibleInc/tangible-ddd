<?php

declare(strict_types=1);

namespace TangibleDDD\Domain\ValueObjects\Behaviours;

/** The immutable, ordered phase identifiers for one occurrence in a run. */
final readonly class SagaPlan implements \JsonSerializable {

  /** @var non-empty-list<string> */
  public array $names;

  /** @param array<mixed> $names */
  public function __construct(array $names) {
    if( !$names || !array_is_list($names) ) {
      throw new \InvalidArgumentException('A Saga plan requires a nonempty list');
    }
    $seen = [];
    foreach( $names as $name ) {
      if( !is_string($name) || !preg_match('/^[a-z][a-z0-9_]*$/D', $name) || isset($seen[$name]) ) {
        throw new \InvalidArgumentException('Expected unique lower-case phase identifiers');
      }
      $seen[$name] = true;
    }
    $this->names = array_keys($seen);
  }

  /**
   * Use a legacy order only for runs known to predate plans. A present
   * but unreadable plan must never fall back to the current deployment.
   *
   * @param array<mixed>|\stdClass $data
   * @param list<string>|null $legacy
   */
  public static function restore(array|\stdClass $data, ?array $legacy = null): self {
    $data = (array) $data;
    $names = array_key_exists('saga_plan', $data) ? $data['saga_plan'] : $legacy;
    if( !is_array($names) ) {
      throw new \InvalidArgumentException('Missing or malformed Saga plan');
    }
    return new self($names);
  }

  /** @return non-empty-list<string> */
  public function jsonSerialize(): array {
    return $this->names;
  }
}
