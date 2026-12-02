<?php

namespace TangibleDDD\Tests\Unit\Exceptions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TangibleDDD\Application\Exceptions\ApplicationException;
use TangibleDDD\Domain\Exceptions\InvariantException;
use TangibleDDD\IncorrectUsage;
use TangibleDDD\Infra\Consumers\NoConsumerOwnsClass;
use TangibleDDD\Infra\Exceptions\IncorrectUsageException;

/**
 * Programming errors are IncorrectUsage, an \Error: a consumer's
 * catch (\Exception), the usual WordPress idiom, must not swallow them
 * (ADR 0018). Runtime and domain failures stay \Exception.
 */
class IncorrectUsageTest extends TestCase {

  /** @return array<string, array{class-string}> */
  public static function incorrect_usages(): array {
    $classes = [
      \TangibleDDD\Application\Exceptions\CommandDispatchedInsideCommand::class,
      \TangibleDDD\Application\Exceptions\DomainEventAfterSealException::class,
      \TangibleDDD\Application\Exceptions\SelfHandlingCommandHasNoHandler::class,
      \TangibleDDD\Application\Exceptions\SelfHandlingCommandWrapsHandler::class,
      \TangibleDDD\Application\Exceptions\UnresolvableHandleDependency::class,
      \TangibleDDD\Application\Process\ProcessStartedInsideCommand::class,
      \TangibleDDD\Application\Process\ProcessStartedInsideProcess::class,
      \TangibleDDD\Application\Process\AwaitedEventNotRegistered::class,
      \TangibleDDD\Infra\Services\FactPublishedInsideProcess::class,
      \TangibleDDD\Domain\Events\AlreadyIntegrated::class,
      \TangibleDDD\Domain\Events\TouchesNonAggregate::class,
      \TangibleDDD\Domain\Events\NonReversibleValue::class,
      IncorrectUsageException::class,
    ];
    return array_combine($classes, array_map(fn( $c ) => [$c], $classes));
  }

  #[DataProvider('incorrect_usages')]
  public function test_a_programming_error_is_an_incorrect_usage_error( string $class ): void {
    $this->assertTrue(is_subclass_of($class, IncorrectUsage::class), "$class must extend IncorrectUsage");
    $this->assertTrue(is_subclass_of($class, \Error::class), "$class must be an \\Error");
    $this->assertFalse(is_subclass_of($class, \Exception::class), "$class must not be an \\Exception");
  }

  public function test_catch_exception_does_not_swallow_it(): void {
    $this->expectException(IncorrectUsage::class);

    try {
      throw new IncorrectUsage('wired wrong');
    } catch( \Exception $e ) {
      $this->fail('catch (\Exception) caught an IncorrectUsage');
    }
  }

  /** @return array<string, array{class-string}> */
  public static function runtime_failures(): array {
    return [
      'domain invariant' => [InvariantException::class],
      'application failure' => [ApplicationException::class],
      // An absent plugin is survivable, so IntegrationHookName catches it (0.6.6)
      'unowned class' => [NoConsumerOwnsClass::class],
    ];
  }

  #[DataProvider('runtime_failures')]
  public function test_a_runtime_failure_stays_an_exception( string $class ): void {
    $this->assertTrue(is_subclass_of($class, \Exception::class), "$class must stay an \\Exception");
  }

  /**
   * Bare \LogicException throws the 0.7 code had when 0.6.12's rule was
   * merged into it, as file => count. They predate the rule on that line of
   * development. Whether each becomes an IncorrectUsage (an \Error, which
   * catch (\Exception) and catch (\LogicException) no longer see) is an open
   * 0.7 decision; until then this list may only shrink.
   */
  private const PREDATING_THE_RULE = [
    'packages/ddd-core/src/Application/BehaviourWorkflows/WorkflowIgniter.php' => 1,
    'packages/ddd-core/src/Application/CommandHandlers/RetryDeliveryHandler.php' => 1,
    'packages/ddd-core/src/Application/Process/LongProcess.php' => 1,
    'packages/ddd-core/src/Application/Process/ProcessRunner.php' => 5,
    'packages/ddd-core/src/Application/Process/Repair/StrandedRepair.php' => 3,
    'packages/ddd-core/src/Defaults/Pdo/Internal/HandlerMiddleware.php' => 2,
    'packages/ddd-core/src/Infra/Persistence/Shared/AggregateRootRepository.php' => 1,
    'packages/ddd-core/src/Runtime/Delivery/SubscriptionRegistrar.php' => 1,
    'packages/ddd-core/src/Runtime/Drain.php' => 1,
    'packages/ddd-core/src/Runtime/Effects/RecordEffect.php' => 1,
    'packages/ddd-core/src/Runtime/Outbox/OutboxAdministrationFor.php' => 1,
    'packages/ddd-core/src/Runtime/Process/LegacyProcessStore.php' => 1,
    'packages/ddd-core/src/Testing/InMemoryProcessStore.php' => 1,
    'packages/ddd-symfony/src/DependencyInjection/Compiler/MessengerHealthPass.php' => 1,
    'packages/ddd-symfony/src/Ops/CoreStrandedRepairs.php' => 2,
    'packages/ddd-symfony/src/Runtime/CompiledSubscriptionRegistry.php' => 2,
    'packages/ddd-symfony/src/Workflow/ReschedulesThroughWakeups.php' => 1,
    'packages/ddd-wp/wordpress/Adapter/ActionSchedulerWakeupScheduler.php' => 1,
    'packages/ddd-wp/wordpress/Adapter/WpStrandedRepairs.php' => 1,
    'packages/ddd-wp/wordpress/Adapter/WpdbWakeupScheduler.php' => 1,
  ];

  public function test_the_framework_never_throws_a_bare_logic_exception(): void {
    $root = dirname(__DIR__, 3);
    $found = [];

    foreach( ['packages/ddd-core/src', 'packages/ddd-wp/src', 'packages/ddd-wp/wordpress', 'packages/ddd-symfony/src'] as $dir ) {
      $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS));
      foreach( $files as $file ) {
        if( $file->getExtension() !== 'php' ) continue;
        $count = preg_match_all('/throw new \\\\?LogicException\b/', (string) file_get_contents($file->getPathname()));
        if( $count > 0 ) {
          $found[substr($file->getPathname(), strlen($root) + 1)] = $count;
        }
      }
    }

    $offenders = [];
    foreach( $found as $path => $count ) {
      $allowed = self::PREDATING_THE_RULE[$path] ?? 0;
      if( $count > $allowed ) {
        $offenders[] = "$path: $count (allowed: $allowed)";
      }
    }

    $this->assertSame([], $offenders, 'Throw IncorrectUsage for a programming error, not \\LogicException');
  }
}
