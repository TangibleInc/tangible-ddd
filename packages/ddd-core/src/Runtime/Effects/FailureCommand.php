<?php

declare(strict_types=1);

namespace TangibleDDD\Runtime\Effects;

use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Application\Correlation\Correlation;
use TangibleDDD\Runtime\Ids\DeterministicCommandId;

/**
 * Sends the failure_command() of an effect whose subscriber is out of
 * attempts (D1). A no-op for a command that is not an effect, and for an
 * effect without one.
 *
 * Its command id is uuid5(event_id, "{subscriber}#failure") of the fact being
 * delivered, so sending it again (a crash before the ledger's terminal
 * marker) repeats the id and the failure command can dedup on it.
 */
final class FailureCommand {

  public static function send(?ICommand $command, \Throwable $last, string $subscriber_id): void {
    $failure = $command instanceof IEffectCommand ? $command->failure_command($last) : null;
    if ($failure === null) {
      return;
    }
    $event_id = Correlation::current_fact()?->event_id ?? '';
    DeterministicCommandId::within(
      $event_id !== '' ? DeterministicCommandId::for_fact($event_id, $subscriber_id . '#failure') : null,
      static fn () => $failure->send()
    );
  }
}
