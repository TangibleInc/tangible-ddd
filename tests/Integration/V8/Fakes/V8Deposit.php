<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\V8\Fakes;

use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Runtime\Effects\EffectResult;
use TangibleDDD\Runtime\Effects\IExternalEffectCommand;

/**
 * An external effect that works: perform() counts provider calls, record()
 * writes one option row in the command's transaction. $dispatch is the bus.
 */
final class V8Deposit implements IExternalEffectCommand {

  /** @var (\Closure(self): mixed)|null */
  public static ?\Closure $dispatch = null;

  /** @var (\Closure(): void)|null runs inside perform(), before it returns */
  public static ?\Closure $during_perform = null;

  public static int $performs = 0;

  public static int $record_failures = 0;

  /** @var list<string> errors failure_command() was asked about */
  public static array $gave_up = [];

  public function __construct(public readonly int $n, private readonly ?string $key = null) {}

  public static function reset(): void {
    self::$dispatch = self::$during_perform = null;
    self::$performs = self::$record_failures = 0;
    self::$gave_up = [];
  }

  public function idempotency_key(): string {
    return $this->key ?? "deposit:{$this->n}";
  }

  public function perform(): EffectResult {
    $ref = 'dep-' . ++self::$performs;
    (self::$during_perform ?? static fn () => null)();
    return new EffectResult(['deposit' => $ref], $ref);
  }

  public function record(EffectResult $r): void {
    global $wpdb;
    $wpdb->insert($wpdb->options, ['option_name' => "ddd8it_deposit_{$this->n}_{$r->external_ref}", 'option_value' => '1', 'autoload' => 'no']);
    if (self::$record_failures > 0) {
      self::$record_failures--;
      throw new \RuntimeException('domain write failed');
    }
  }

  public function failure_command(\Throwable $last): ?ICommand {
    self::$gave_up[] = $last->getMessage();
    return new V8ChargeFailed($this->n, $last->getMessage());
  }

  public function send(): mixed {
    return (self::$dispatch ?? throw new \LogicException('V8Deposit::$dispatch is not set'))($this);
  }
}
