<?php

declare(strict_types=1);

namespace TangibleDDD\Core\Tests\Unit\BehaviourWorkflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TangibleDDD\Application\BehaviourWorkflows\AttributedWorkflowHandler;
use TangibleDDD\Application\BehaviourWorkflows\Behaviour;
use TangibleDDD\Application\BehaviourWorkflows\BehaviourContract;
use TangibleDDD\Application\BehaviourWorkflows\Honours;
use TangibleDDD\Application\BehaviourWorkflows\Saga;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowHandler;
use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ForeignConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\NoticeConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ResendConfig;
use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult as Result;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourTypes;
use TangibleDDD\Domain\ValueObjects\Behaviours\IBehaviourTypes;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItem;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemList;
use TangibleDDD\IncorrectUsage;
use TangibleDDD\Runtime\HostDefaults;

require_once dirname(__DIR__) . '/Fixtures/Workflow/ReportingFixtures.php';

// ── Vocabularies ─────────────────────────────────────────────────────────────

final class Both {
  public const TYPES = [
    ['notice', NoticeConfig::class],
    ['resend', ResendConfig::class],
  ];
}

final class OnlyNotice {
  public const TYPES = [['notice', NoticeConfig::class]];
}

/** The same type as Both, for another class. */
final class RivalNotice {
  public const TYPES = [['notice', ForeignConfig::class]];
}

final class NoTypes {}
final class PrivateTypes { private const TYPES = [['notice', NoticeConfig::class]]; }
final class EmptyTypes { public const TYPES = []; }
final class KeyedTypes { public const TYPES = ['notice' => NoticeConfig::class]; }
final class ShortPair { public const TYPES = [['notice']]; }
final class LongPair { public const TYPES = [['notice', NoticeConfig::class, 'extra']]; }
final class BareString { public const TYPES = ['notice']; }
final class BlankType { public const TYPES = [['', NoticeConfig::class]]; }
final class IntegerLikeType { public const TYPES = [['7', NoticeConfig::class]]; }
final class Miscased { public const TYPES = [['notice', 'tangibleddd\core\tests\unit\fixtures\workflow\noticeconfig']]; }
final class Factories { public const TYPES = [['factory', FactoryConfig::class]]; }
final class FactoryConfig extends BaseBehaviourConfig {
  private function __construct() { parent::__construct(); }
  public function get_behaviour_type(): string { return 'factory'; }
}
final class NumericType { public const TYPES = [[7, NoticeConfig::class]]; }
final class AbstractConfig { public const TYPES = [['any', BaseBehaviourConfig::class]]; }
final class NotAConfig { public const TYPES = [['any', \stdClass::class]]; }
final class MissingConfig { public const TYPES = [['any', 'No\Such\Config']]; }
final class TwiceTheType { public const TYPES = [['notice', NoticeConfig::class], ['notice', ForeignConfig::class]]; }
final class TwiceTheClass { public const TYPES = [['notice', NoticeConfig::class], ['alias', NoticeConfig::class]]; }

// ── Handlers. The constructor throws: nothing here may be built. ─────────────

abstract class Unbuildable extends AttributedWorkflowHandler {
  public function __construct() { throw new \RuntimeException('built during inspection'); }
  protected function get_workflows(ICommand $command): array { return []; }
  protected function generate_work_items(BehaviourWorkflow $workflow, BaseBehaviourConfig $config): WorkItemList { return new WorkItemList([]); }
  protected function reschedule(BehaviourWorkflow $workflow, int $delay_seconds): void {}
}

abstract class BothMethods extends Unbuildable {
  #[Behaviour]
  protected function notify(NoticeConfig $config): Result { throw new \RuntimeException('executed'); }
  #[Behaviour]
  protected function resend(ResendConfig $config, WorkItem $item, ?Result $previous): Saga { throw new \RuntimeException('executed'); }
}

#[Honours(Both::class)]
final class Complete extends BothMethods {}

#[Honours(Both::class)]
#[\TangibleDDD\Application\Process\Awaits(\TangibleDDD\Core\Tests\Unit\Fixtures\OrderPlaced::class)]
final class AwaitsWithoutWake extends BothMethods {}

#[Honours(Both::class)]
#[\TangibleDDD\Application\Process\Awaits(\stdClass::class)]
final class AwaitsNoEvent extends BothMethods implements \TangibleDDD\Application\BehaviourWorkflows\IWakesByCommand {
  public static function wake_command(\TangibleDDD\Application\BehaviourWorkflows\WorkflowWake $wake): ICommand&\TangibleDDD\Application\BehaviourWorkflows\ICarriesWorkflowWake {
    throw new \RuntimeException('executed');
  }
}

#[Honours(Both::class)]
class Overriding extends BothMethods {
  #[Behaviour]
  protected function notify(NoticeConfig $config, ?WorkItem $unused = null): Result { throw new \RuntimeException('executed'); }
}

#[Honours(Both::class)]
final class HoleInOverride extends BothMethods {
  protected function resend(ResendConfig $config, WorkItem $item, ?Result $previous): Saga { throw new \RuntimeException('executed'); }
}

/** What a test double or a lazy proxy is: a subclass that declares nothing. */
class PlainSubclass extends BothMethods {}
#[Honours(Both::class)]
class Declared extends BothMethods {}
final class Doubled extends Declared {}

#[Honours(OnlyNotice::class)]
final class Redeclared extends Declared {}

/** It has the attributes, but its execute_one() would never read them. */
#[Honours(OnlyNotice::class)]
final class NotDispatched extends WorkflowHandler {
  #[Behaviour]
  protected function notify(NoticeConfig $config): Result { throw new \RuntimeException('executed'); }
  protected function get_workflows(ICommand $command): array { return []; }
  protected function execute_one(BaseBehaviourConfig $config, WorkItem $item, ?Result $previous): Result { throw new \RuntimeException('executed'); }
  protected function generate_work_items(BehaviourWorkflow $workflow, BaseBehaviourConfig $config): WorkItemList { return new WorkItemList([]); }
  protected function reschedule(BehaviourWorkflow $workflow, int $delay_seconds): void {}
}

final class Undeclared extends BothMethods {}

#[Honours(Both::class)]
abstract class AbstractHandler extends BothMethods {}

#[Honours(Both::class)]
final class NotAHandler {}

#[Honours(Both::class)]
final class MissingResend extends Unbuildable {
  #[Behaviour]
  protected function notify(NoticeConfig $config): Result { throw new \RuntimeException('executed'); }
}

#[Honours(Both::class)]
final class DuplicateNotice extends BothMethods {
  #[Behaviour]
  protected function notify_again(NoticeConfig $config): Result { throw new \RuntimeException('executed'); }
}

#[Honours(Both::class)]
final class OutsideVocabulary extends BothMethods {
  #[Behaviour]
  protected function other(ForeignConfig $config): Result { throw new \RuntimeException('executed'); }
}

#[Honours(OnlyNotice::class)]
final class SharesNotice extends Unbuildable {
  #[Behaviour]
  protected function tell(NoticeConfig $config): Result { throw new \RuntimeException('executed'); }
}

#[Honours(RivalNotice::class)]
final class RivalHandler extends Unbuildable {
  #[Behaviour]
  protected function tell(ForeignConfig $config): Result { throw new \RuntimeException('executed'); }
}

final class BehaviourContractTest extends TestCase {

  protected function setUp(): void {
    HostDefaults::reset_for_tests();
    BaseBehaviourConfig::reset_types_for_tests();
  }

  protected function tearDown(): void {
    $this->setUp();
  }

  public function test_it_maps_types_and_methods_without_building_the_handler(): void {
    $contract = BehaviourContract::compile(Complete::class);

    self::assertSame(Complete::class, $contract->handler);
    self::assertSame(['notice' => NoticeConfig::class, 'resend' => ResendConfig::class], $contract->types);
    self::assertSame([NoticeConfig::class => ['notify', 1], ResendConfig::class => ['resend', 3]], $contract->methods);
  }

  public function test_a_subclass_inherits_the_nearest_vocabulary(): void {
    $contract = BehaviourContract::compile(Doubled::class);

    self::assertSame(Doubled::class, $contract->handler);
    self::assertCount(2, $contract->methods);
  }

  public function test_class_names_are_read_as_declared_whatever_their_case(): void {
    $handler = self::handler_with(
      '#[\TangibleDDD\Application\BehaviourWorkflows\Behaviour] protected function m(\\' . strtolower(NoticeConfig::class) . ' $c): \\' . Result::class . ' { throw new \RuntimeException(); }',
      '\TangibleDDD\Application\BehaviourWorkflows\Honours(\\' . Miscased::class . '::class)',
    );
    $contract = BehaviourContract::compile($handler);

    self::assertSame(['notice' => NoticeConfig::class], $contract->types);
    self::assertSame([NoticeConfig::class => ['m', 1]], $contract->methods);
  }

  public function test_an_ordinary_behaviour_may_return_the_short_result(): void {
    $handler = self::handler_with(
      '#[\TangibleDDD\Application\BehaviourWorkflows\Behaviour] protected function m(\\' . NoticeConfig::class . ' $c): \\' . \TangibleDDD\Application\BehaviourWorkflows\Result::class . ' { throw new \RuntimeException(); }',
    );

    self::assertSame([NoticeConfig::class => ['m', 1]], BehaviourContract::compile($handler)->methods);
  }

  public function test_a_config_built_by_a_factory_is_a_concrete_config(): void {
    $handler = self::handler_with(
      '#[\TangibleDDD\Application\BehaviourWorkflows\Behaviour] protected function m(\\' . FactoryConfig::class . ' $c): \\' . Result::class . ' { throw new \RuntimeException(); }',
      '\TangibleDDD\Application\BehaviourWorkflows\Honours(\\' . Factories::class . '::class)',
    );

    self::assertSame(['factory' => FactoryConfig::class], BehaviourContract::compile($handler)->types);
  }

  /** @return iterable<string, array{class-string, list<string>}> */
  public static function broken_handlers(): iterable {
    yield 'no vocabulary' => [Undeclared::class, ['Undeclared', 'Honours']];
    yield 'a subclass of a handler without one' => [PlainSubclass::class, ['PlainSubclass', 'Honours']];
    yield 'a subclass names a smaller vocabulary' => [Redeclared::class, ['Redeclared::resend', ResendConfig::class]];
    yield 'nothing dispatches to its methods' => [NotDispatched::class, ['NotDispatched', 'AttributedWorkflowHandler']];
    yield 'abstract handler' => [AbstractHandler::class, ['AbstractHandler', 'concrete']];
    yield 'not a workflow handler' => [NotAHandler::class, ['NotAHandler', 'AttributedWorkflowHandler']];
    yield 'missing method' => [MissingResend::class, ['MissingResend', 'resend', ResendConfig::class]];
    yield 'an override dropped the attribute' => [HoleInOverride::class, ['HoleInOverride', 'resend', ResendConfig::class]];
    yield 'two methods for one config' => [DuplicateNotice::class, ['DuplicateNotice', 'notify', 'notify_again', NoticeConfig::class]];
    yield 'outside the vocabulary' => [OutsideVocabulary::class, ['OutsideVocabulary::other', ForeignConfig::class]];
    yield 'an optional work item' => [Overriding::class, ['Overriding::notify', 'parameter 2']];
  }

  /**
   * @param class-string $handler
   * @param list<string> $mentions
   */
  #[DataProvider('broken_handlers')]
  public function test_a_handler_that_does_not_keep_its_promise_is_refused(string $handler, array $mentions): void {
    self::assert_refused(static fn () => BehaviourContract::compile($handler), $mentions);
  }

  /** @return iterable<string, array{class-string|string, string}> */
  public static function broken_vocabularies(): iterable {
    yield 'no such class' => ['No\Such\Vocabulary', 'does not exist'];
    yield 'no TYPES' => [NoTypes::class, 'public const TYPES'];
    yield 'private TYPES' => [PrivateTypes::class, 'public const TYPES'];
    yield 'empty' => [EmptyTypes::class, 'nonempty list'];
    yield 'keyed' => [KeyedTypes::class, 'nonempty list'];
    yield 'one element' => [ShortPair::class, 'entry 0'];
    yield 'three elements' => [LongPair::class, 'entry 0'];
    yield 'not a pair' => [BareString::class, 'entry 0'];
    yield 'blank type' => [BlankType::class, 'entry 0'];
    yield 'type PHP would turn into an integer key' => [IntegerLikeType::class, 'entry 0'];
    yield 'type is no string' => [NumericType::class, 'entry 0'];
    yield 'abstract config' => [AbstractConfig::class, BaseBehaviourConfig::class];
    yield 'not a config' => [NotAConfig::class, 'stdClass'];
    yield 'no such config' => [MissingConfig::class, 'No\Such\Config'];
    yield 'type twice' => [TwiceTheType::class, '"notice"'];
    yield 'class twice' => [TwiceTheClass::class, NoticeConfig::class];
  }

  #[DataProvider('broken_vocabularies')]
  public function test_a_malformed_vocabulary_is_refused(string $vocabulary, string $mention): void {
    $handler = self::handler_with('', "\\TangibleDDD\\Application\\BehaviourWorkflows\\Honours('" . addslashes($vocabulary) . "')");
    self::assert_refused(static fn () => BehaviourContract::compile($handler), [$handler, $mention]);
  }

  /** @return iterable<string, array{string, string}> */
  public static function broken_signatures(): iterable {
    $n = '\\' . NoticeConfig::class;
    $r = '\\' . Result::class;
    $i = '\\' . WorkItem::class;
    yield 'private' => ["private function m($n \$c): $r", 'protected'];
    yield 'public' => ["public function m($n \$c): $r", 'protected'];
    yield 'static' => ["protected static function m($n \$c): $r", 'static'];
    yield 'no parameters' => ["protected function m(): $r", 'parameter'];
    yield 'four parameters' => ["protected function m($n \$c, $i \$i, ?$r \$p, int \$x): $r", 'parameter'];
    yield 'untyped config' => ["protected function m(\$c): $r", 'parameter 1'];
    yield 'nullable config' => ["protected function m(?$n \$c): $r", 'parameter 1'];
    yield 'union config' => ["protected function m($n|\\" . ResendConfig::class . " \$c): $r", 'parameter 1'];
    yield 'config by reference' => ["protected function m($n &\$c): $r", 'parameter 1'];
    yield 'variadic config' => ["protected function m($n ...\$c): $r", 'parameter 1'];
    yield 'second is not the item' => ["protected function m($n \$c, string \$i): $r", 'parameter 2'];
    yield 'nullable item' => ["protected function m($n \$c, ?$i \$i): $r", 'parameter 2'];
    yield 'required previous' => ["protected function m($n \$c, $i \$i, $r \$p): $r", 'parameter 3'];
    yield 'no return type' => ["protected function m($n \$c)", 'must return ' . Result::class];
    yield 'nullable return' => ["protected function m($n \$c): ?$r", 'must return ' . Result::class];
    yield 'saga for an ordinary config' => ["protected function m($n \$c): \\" . Saga::class, 'must return ' . Result::class];
  }

  #[DataProvider('broken_signatures')]
  public function test_a_malformed_method_is_refused(string $signature, string $mention): void {
    $handler = self::handler_with("#[\\TangibleDDD\\Application\\BehaviourWorkflows\\Behaviour] $signature { throw new \\RuntimeException('executed'); }");
    self::assert_refused(static fn () => BehaviourContract::compile($handler), [$handler . '::m', $mention]);
  }

  public function test_a_multi_phase_config_must_return_a_saga(): void {
    $handler = self::handler_with(
      '#[\TangibleDDD\Application\BehaviourWorkflows\Behaviour] protected function m(\\' . ResendConfig::class . ' $c): \\' . Result::class . ' { throw new \RuntimeException(); }',
      '\TangibleDDD\Application\BehaviourWorkflows\Honours(\\' . Both::class . '::class)',
    );
    self::assert_refused(static fn () => BehaviourContract::compile($handler), [$handler . '::m', 'must return ' . Saga::class]);
  }

  public function test_a_handler_that_awaits_events_can_be_woken_by_them(): void {
    self::assert_refused(static fn () => BehaviourContract::compile(AwaitsWithoutWake::class), [AwaitsWithoutWake::class, 'IWakesByCommand']);
    self::assert_refused(static fn () => BehaviourContract::compile(AwaitsNoEvent::class), [AwaitsNoEvent::class, 'stdClass', 'IIntegrationEvent']);
  }

  public function test_bindings_merge_the_same_binding_and_refuse_a_conflict_in_either_order(): void {
    $complete = BehaviourContract::compile(Complete::class);
    $shares = BehaviourContract::compile(SharesNotice::class);
    $rival = BehaviourContract::compile(RivalHandler::class);

    self::assertSame(['notice' => NoticeConfig::class, 'resend' => ResendConfig::class], BehaviourContract::bindings($complete, $shares));
    self::assertSame(['notice' => NoticeConfig::class, 'resend' => ResendConfig::class], BehaviourContract::bindings($shares, $complete));
    self::assertSame([], BehaviourContract::bindings());
    $mentions = ['"notice"', Complete::class, NoticeConfig::class, RivalHandler::class, ForeignConfig::class];
    self::assert_refused(static fn () => BehaviourContract::bindings($complete, $rival), $mentions);
    self::assert_refused(static fn () => BehaviourContract::bindings($rival, $complete), $mentions);
  }

  public function test_assert_registered_reads_the_registry_as_it_is_now(): void {
    $contract = BehaviourContract::compile(Complete::class);
    self::assert_refused(static fn () => $contract->assert_registered(), [Complete::class, '"notice"', 'not registered']);

    foreach (BehaviourContract::bindings($contract) as $type => $class) {
      BaseBehaviourConfig::register_type($type, $class);
    }
    $contract->assert_registered();

    BaseBehaviourConfig::register_type('notice', ForeignConfig::class); // another plugin, later
    self::assert_refused(static fn () => $contract->assert_registered(), [Complete::class, '"notice"', NoticeConfig::class, ForeignConfig::class]);
  }

  public function test_assert_registered_sees_the_host_registry(): void {
    $contract = BehaviourContract::compile(Complete::class);
    foreach ($contract->types as $type => $class) {
      BaseBehaviourConfig::register_type($type, $class);
    }
    HostDefaults::provide(IBehaviourTypes::class, new BehaviourTypes(['notice' => ForeignConfig::class]));

    self::assert_refused(static fn () => $contract->assert_registered(), ['"notice"', ForeignConfig::class]);
  }

  /** @return class-string a new handler class honouring OnlyNotice unless told otherwise */
  private static function handler_with(string $body, ?string $honours = null): string {
    static $n = 0;
    $name = 'GeneratedHandler' . ++$n;
    $honours ??= '\TangibleDDD\Application\BehaviourWorkflows\Honours(\\' . OnlyNotice::class . '::class)';
    eval('namespace ' . __NAMESPACE__ . "; #[$honours] final class $name extends Unbuildable { $body }");
    return __NAMESPACE__ . '\\' . $name;
  }

  /** @param list<string> $mentions */
  private static function assert_refused(callable $work, array $mentions): void {
    try {
      $work();
    } catch (IncorrectUsage $e) {
      foreach ($mentions as $mention) {
        self::assertStringContainsString($mention, $e->getMessage());
      }
      return;
    }
    self::fail('expected IncorrectUsage');
  }
}
