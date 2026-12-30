<?php

declare(strict_types=1);

namespace TangibleDDD\Runtime\Effects;

use League\Tactician\Handler\Mapping\CommandToHandlerMapping;
use League\Tactician\Middleware;
use Psr\Container\ContainerInterface;
use TangibleDDD\Application\CQRS\HandlerClassNameInflector;
use TangibleDDD\Infra\IConsumerIdentity;
use TangibleDDD\Runtime\HostDefaults;
use TangibleDDD\Runtime\ITransactionBoundary;
use TangibleDDD\Runtime\Support\Log;

/**
 * D1 ExternalEffect (register 3.8, 3.11): the command-bus stage for
 * IExternalEffectCommand. Sits between Correlation and Transaction:
 *
 *   Correlation → Effect → Transaction → DomainEventsPublish →
 *   SelfExecuting → handler
 *
 * For an IExternalEffectCommand:
 *
 *   1. key = idempotency_key(); journal->find(key).
 *   2. No entry: perform() runs OUTSIDE any transaction (inside the act
 *      scope, so it is audited and traced as the command), and its result
 *      is stored in the journal at once, in its own autocommit. The entry
 *      therefore survives a later rollback of record().
 *   3. The rest of the onion receives RecordEffect(command, result), an
 *      ITransactionalCommand: the Transaction middleware opens the unit of
 *      work, domain events recorded by record() publish inside it, and
 *      the terminal (SelfExecutingCommandMiddleware) calls record().
 *   4. The bus returns the EffectResult (D11).
 *
 * A retry (a redelivery of the fact, a process-level step retry, a second
 * dispatch under a new command id) finds the entry and goes straight to
 * record() with the journaled result: perform() is not called again. The
 * only way to perform again is the explicit repair path,
 * IEffectJournal::invalidate(key, reason), run inside the repair command's
 * own transaction before the effect is re-dispatched.
 *
 * The retry budget is NOT counted here. A fact-triggered effect is retried
 * by the delivery runner; its failures are counted per subscriber in the
 * delivery ledger, and when the budget is reached IntegrationDelivery fires
 * the subscriber's on_exhausted, which SubscriptionRegistrar wires to
 * failure_command() (register 5.1; never from a transport failure event).
 * Inside a process step, the step's retry policy governs.
 *
 * Concurrency (ADR 0031): with an IEffectLock one worker at a time holds the
 * key, from the lookup until record() has committed or rolled back; another
 * gets EffectInProgress and finds the result when it retries. Without a lock,
 * or when it is lost during the remote call, two workers can both perform.
 * Then the result stored first is the one that is recorded, and the late one
 * is logged. No lock can tell whether a worker that died had reached the
 * external system: the command passes its idempotency_key() to it (e.g.
 * Stripe's Idempotency-Key), so that a repeated call is absorbed there.
 *
 * Journal and lock: the constructor's, else what the host supplies for
 * $consumer (HostDefaults::for()), else the process-wide HostDefaults.
 *
 * Error behaviour:
 * - EffectInProgress (\RuntimeException) before anything ran.
 * - NoEffectJournal (\LogicException) before perform() when no journal is
 *   injected or provided through HostDefaults.
 * - EffectInsideTransaction (\LogicException) before perform() when the
 *   boundary reports an open transaction.
 * - \InvalidArgumentException for an empty idempotency key.
 * - perform()'s exception propagates with nothing journaled; record()'s
 *   propagates after the Transaction middleware rolled back, with the
 *   journal entry kept. Journal storage errors propagate.
 *
 * Other commands pass through untouched. Hosts without a SelfExecuting
 * stage must route RecordEffect to RecordEffect::apply().
 *
 * Wave 5 (TXP demands E1, E2):
 *
 * - A handler-class effect (E1): an IEffectCommand that is not an
 *   IExternalEffectCommand is performed and recorded by its
 *   IExternalEffectHandler. The handler comes from the bus's handler
 *   locator ($handlers, the container CommandHandlerMiddleware uses) under
 *   the name $mapping gives (default: the HandlerClassNameInflector
 *   convention, Commands\XCommand → CommandHandlers\XHandler). It is
 *   located before perform(); NoEffectHandler (\LogicException) when there
 *   is no locator, no such service, or a service of another kind. A
 *   self-contained IExternalEffectCommand never consults the locator.
 * - Entry states (E2): with an ITracksEffectState journal the retry rule is
 *   state-aware. No entry → perform, store (Performed), record; Performed →
 *   reuse the result and record again; Recorded → return the journaled
 *   result without calling record() again and without a transaction.
 *   RecordEffect marks the entry Recorded inside record()'s transaction. A
 *   plain IEffectJournal keeps the wave-4 rule (a found entry is recorded
 *   again).
 */
final class EffectMiddleware implements Middleware {

  public function __construct(
    private readonly ?IEffectJournal $journal = null,
    private readonly ?ITransactionBoundary $boundary = null,
    private readonly ?ContainerInterface $handlers = null,
    private readonly ?CommandToHandlerMapping $mapping = null,
    private readonly ?IConsumerIdentity $consumer = null,
    private readonly ?IEffectLock $lock = null,
  ) {}

  public function execute($command, callable $next) {
    if (!$command instanceof IEffectCommand) {
      return $next($command);
    }

    $journal = $this->journal ?? $this->host_port(IEffectJournal::class);
    if (!$journal instanceof IEffectJournal) {
      throw new NoEffectJournal(sprintf(
        '%s is an effect command but no IEffectJournal is configured (constructor or HostDefaults).',
        get_class($command)
      ));
    }

    $key = $command->idempotency_key();
    if ($key === '') {
      throw new \InvalidArgumentException(get_class($command) . '::idempotency_key() returned an empty key');
    }

    $handler = $command instanceof IExternalEffectCommand ? null : $this->handler_for($command);
    $work = fn () => $this->perform_and_record($command, $key, $handler, $journal, $next);
    $lock = $this->lock ?? $this->host_port(IEffectLock::class);

    return $lock !== null ? $lock->hold($key, $work) : $work();
  }

  private function perform_and_record(IEffectCommand $command, string $key, ?IExternalEffectHandler $handler, IEffectJournal $journal, callable $next): mixed {
    [$result, $recorded] = self::journaled($journal, $key);

    if ($result === null) {
      if ($this->boundary()?->is_active()) {
        throw new EffectInsideTransaction(sprintf(
          '%s would perform its external effect inside an open transaction; dispatch it outside one.',
          get_class($command)
        ));
      }
      $performed = $handler !== null ? $handler->perform($command) : $command->perform();

      [$result, $recorded] = self::journaled($journal, $key);
      if ($result === null) {
        $journal->store($key, $performed);
        $result = $performed;
      } elseif ($result != $performed) {
        Log::write(null, sprintf(
          '[ddd effect] %s performed "%s" while another worker did; the result stored first (external ref %s) is kept, and this one (external ref %s) is recorded nowhere else: check it at the provider',
          get_class($command), $key, $result->external_ref ?? 'none', $performed->external_ref ?? 'none'
        ), 'error');
      }
    }

    if ($recorded) {
      return $result; // effectively once: the domain already knows
    }
    return $next(new RecordEffect($command, $result, $handler, $journal instanceof ITracksEffectState ? $journal : null));
  }

  /** @return array{0: ?EffectResult, 1: bool} the journaled result, and whether the domain has recorded it */
  private static function journaled(IEffectJournal $journal, string $key): array {
    if (!$journal instanceof ITracksEffectState) {
      return [$journal->find($key), false];
    }
    $entry = $journal->find_entry($key);
    return [$entry?->result, $entry?->is_recorded() ?? false];
  }

  /**
   * @template T of object
   * @param class-string<T> $port
   * @return T|null
   */
  private function host_port(string $port): ?object {
    return $this->consumer !== null ? HostDefaults::for($port, $this->consumer) : HostDefaults::get($port);
  }

  /** @return IExternalEffectHandler<IEffectCommand> */
  private function handler_for(IEffectCommand $command): IExternalEffectHandler {
    $class = get_class($command);
    if ($this->handlers === null) {
      throw new NoEffectHandler("$class needs an IExternalEffectHandler but EffectMiddleware has no handler locator.");
    }

    try {
      $id = $this->mapping !== null
        ? $this->mapping->getClassName($class)
        : (new HandlerClassNameInflector())->getClassName($class);
      $handler = $this->handlers->get($id);
    } catch (\Throwable $e) {
      throw new NoEffectHandler(sprintf('%s needs an IExternalEffectHandler; none could be located (%s).', $class, $e->getMessage()), 0, $e);
    }

    if (!$handler instanceof IExternalEffectHandler) {
      throw new NoEffectHandler(sprintf('%s needs an IExternalEffectHandler; %s is a %s.', $class, $id, get_debug_type($handler)));
    }
    return $handler;
  }

  private function boundary(): ?ITransactionBoundary {
    return $this->boundary ?? HostDefaults::get(ITransactionBoundary::class);
  }
}
