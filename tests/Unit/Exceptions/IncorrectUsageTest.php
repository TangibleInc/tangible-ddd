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
   * The two throws the rule leaves alone, as file => count.
   * - The in-memory process store of TangibleDDD\Testing guards a test
   *   helper's own precondition and never runs in production.
   * - MessengerHealthPass throws Symfony's container LogicException (a
   *   different class, imported by name) at compile time, which is Symfony's
   *   convention for a compiler pass rejecting configuration.
   */
  private const LEFT_ALONE = [
    'packages/ddd-core/src/Testing/InMemoryProcessStore.php' => 1,
    'packages/ddd-symfony/src/DependencyInjection/Compiler/MessengerHealthPass.php' => 1,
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
      $allowed = self::LEFT_ALONE[$path] ?? 0;
      if( $count > $allowed ) {
        $offenders[] = "$path: $count (allowed: $allowed)";
      }
    }

    $this->assertSame([], $offenders, 'Throw IncorrectUsage for a programming error, not \\LogicException');
  }
}
