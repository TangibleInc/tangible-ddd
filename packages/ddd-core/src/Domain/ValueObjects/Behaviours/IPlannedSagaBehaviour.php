<?php

declare(strict_types=1);

namespace TangibleDDD\Domain\ValueObjects\Behaviours;

/** Opt in per config. Store the plan under "saga_plan" in the run config JSON. */
interface IPlannedSagaBehaviour extends ISagaBehaviour {
  public function saga_plan(): SagaPlan;
}
