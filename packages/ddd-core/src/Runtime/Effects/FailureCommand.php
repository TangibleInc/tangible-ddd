<?php

declare(strict_types=1);

namespace TangibleDDD\Runtime\Effects;

use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Application\Correlation\Correlation;
use TangibleDDD\Domain\Events\IIntegrationEvent;
use TangibleDDD\Runtime\Ids\DeterministicCommandId;
use TangibleDDD\Runtime\Support\Log;

/**
 * Sends the failure_command() of an effect whose subscriber is out of
 * attempts (D1). A no-op for a command that is not an effect, and for an
 * effect without one.
 *
 * Its command id is uuid5(event_id, "{subscriber}#failure") of the fact being
 * delivered, so sending it again (a crash before the ledger's terminal
 * marker) repeats the id and the failure command can dedup on it.
 *
 * A subscriber that cannot build its command has no failure command to ask
 * for. That is logged and the delivery ends: a throw would keep it pending
 * and repeat it for ever. An effect performed in an earlier attempt stays
 * listed as unrecorded.
 */
final class FailureCommand {

  /** @param callable(IIntegrationEvent): ?ICommand $translate builds the subscriber's command again */
  public static function send(callable $translate, IIntegrationEvent $event, \Throwable $last, string $subscriber_id): void {
    try {
      $command = $translate($event);
    } catch (\Throwable $e) {
      Log::write(null, sprintf('[ddd delivery] %s is out of attempts and cannot build its command, so no failure command is sent: %s', $subscriber_id, $e->getMessage()), 'error');
      return;
    }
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
