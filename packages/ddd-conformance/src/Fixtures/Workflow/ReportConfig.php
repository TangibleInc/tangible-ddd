<?php

declare(strict_types=1);

namespace TangibleDDD\Conformance\Fixtures\Workflow;

use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\IPlannedSagaBehaviour;
use TangibleDDD\Domain\ValueObjects\Behaviours\SagaPlan;

/** The one behaviour of DeclaredReport: ask, wait for an answer, resend. */
final class ReportConfig extends BaseBehaviourConfig implements IPlannedSagaBehaviour {

  public const PHASES = ['ask', 'await_answer', 'resend'];
  public const TYPE = 'conformance_report';

  /** @param list<string> $fields */
  public function __construct(
    public readonly string $message,
    public readonly array $fields,
    private readonly SagaPlan $saga_plan = new SagaPlan(self::PHASES),
  ) {
    parent::__construct();
  }

  public function get_behaviour_type(): string {
    return self::TYPE;
  }

  public function saga_plan(): SagaPlan {
    return $this->saga_plan;
  }

  public function no_phases(): int {
    return count($this->saga_plan->names);
  }

  protected static function from_json_instance(\stdClass|array $rendered_data, ...$params): static {
    $data = (object) $rendered_data;
    return new static((string) $data->message, (array) $data->fields, SagaPlan::restore($data));
  }
}
