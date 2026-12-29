<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

use TangibleDDD\Application\Process\AwaitAlarm;
use TangibleDDD\Application\Process\AwaitAny;
use TangibleDDD\Application\Process\AwaitEvent;
use TangibleDDD\Domain\Events\IIntegrationEvent;
use TangibleDDD\Runtime\Process\AwaitRoute;

/**
 * What one parked run waits for. The id names this wait and no other, so a
 * wake that carries it cannot release a later one.
 */
final readonly class WorkflowWait {

  /** How a stored mechanism names its class: short names, so moving a class strands nothing. */
  private const MECHANISMS = ['event' => AwaitEvent::class, 'any' => AwaitAny::class, 'alarm' => AwaitAlarm::class];

  /**
   * @param class-string<IWakesByCommand> $handler
   * @param bool $goes_on at the limit: true = next phase, false = leave the saga
   * @param ?string $settled_by the key of the wake that ended the wait
   */
  public function __construct(
    public string $id,
    public int $workflow_id,
    public string $handler,
    public int $behaviour_idx,
    public int $phase,
    public AwaitEvent|AwaitAny|AwaitAlarm $on,
    public bool $goes_on,
    public ?\DateTimeImmutable $due_at,
    public \DateTimeImmutable $opened_at,
    public ?string $correlation_id = null,
    public WaitState $state = WaitState::Open,
    public ?string $settled_by = null,
  ) {}

  /** @return list<AwaitRoute> the index rows; none for an alarm */
  public function routes(): array {
    return $this->on instanceof AwaitAlarm ? [] : $this->on->routes();
  }

  public function accepts(IIntegrationEvent $event): bool {
    return $this->on->accepts($event);
  }

  public function stands_at(int $behaviour_idx, int $phase): bool {
    return $this->behaviour_idx === $behaviour_idx && $this->phase === $phase;
  }

  public function in_state(WaitState $state, ?string $settled_by = null): self {
    return new self(
      $this->id, $this->workflow_id, $this->handler, $this->behaviour_idx, $this->phase, $this->on, $this->goes_on,
      $this->due_at, $this->opened_at, $this->correlation_id, $state, $settled_by ?? $this->settled_by,
    );
  }

  /** The awaited events as a store keeps them. */
  public function encode_on(): string {
    return json_encode(
      ['is' => array_search($this->on::class, self::MECHANISMS, true), 'data' => $this->on->to_array()],
      JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
    );
  }

  /** @throws \UnexpectedValueException when the stored text is not something a wait can hold */
  public static function decode_on(string $json): AwaitEvent|AwaitAny|AwaitAlarm {
    $stored = json_decode($json, true);
    $class = self::MECHANISMS[is_array($stored) ? ($stored['is'] ?? '') : ''] ?? null;
    if( $class === null || !is_array($stored['data'] ?? null) ) {
      throw new \UnexpectedValueException("A stored wait holds something this version cannot read: $json");
    }
    return $class::from_array($stored['data']);
  }
}
