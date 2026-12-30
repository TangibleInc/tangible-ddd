<?php

declare(strict_types=1);

namespace TangibleDDD\Runtime\Effects;

/**
 * Another worker is performing or recording an effect with this idempotency
 * key (IEffectLock). Nothing ran here: retry later, and the retry finds the
 * other worker's result. It says nothing about whether the effect works, so
 * it must not count as a failed attempt or lead to a failure_command().
 */
final class EffectInProgress extends \RuntimeException {
}
