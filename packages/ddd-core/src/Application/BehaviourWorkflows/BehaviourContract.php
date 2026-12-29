<?php

declare(strict_types=1);

namespace TangibleDDD\Application\BehaviourWorkflows;

use TangibleDDD\Domain\Events\IIntegrationEvent;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult;
use TangibleDDD\Domain\ValueObjects\Behaviours\ISagaBehaviour;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItem;
use TangibleDDD\Domain\ValueObjects\Behaviours\IPlannedSagaBehaviour;
use TangibleDDD\Domain\ValueObjects\Behaviours\SagaPlan;
use TangibleDDD\IncorrectUsage;

/**
 * A workflow handler's checked promise: it #[Honours] a vocabulary and has
 * exactly one #[Behaviour] method for every config class in it.
 *
 * compile() reads declarations only. It builds no handler, runs no domain
 * code and does not look at the type registry, so a consumer can call it at
 * boot and in a test. assert_registered() is the separate check of the
 * registry, which other plugins can change at any time.
 *
 * What it cannot see: whether a config's get_behaviour_type() writes the
 * declared type, and the length and order of a Saga. Test those with stored
 * rows.
 */
final readonly class BehaviourContract {

  private const PARAMETERS = [1 => WorkItem::class, 2 => BehaviourExecutionResult::class];

  /**
   * @param class-string<AttributedWorkflowHandler> $handler
   * @param array<string, class-string<BaseBehaviourConfig>> $types stored type => config class
   * @param array<class-string<BaseBehaviourConfig>, array{string, int}> $methods config class => [method, parameter count]
   */
  private function __construct(
    public string $handler,
    public array $types,
    public array $methods,
    /** @var array<class-string, list<list<string>>> */
    public array $plans,
  ) {}

  /**
   * @param class-string $handler
   * @throws IncorrectUsage naming the handler and the offending type, config or method
   */
  public static function compile(string $handler): self {
    $types = self::types_of($handler);
    $methods = self::methods_of($handler, array_values($types));
    self::assert_can_be_woken($handler);

    foreach( $types as $type => $config ) {
      if( !isset($methods[$config]) ) {
        throw new IncorrectUsage(sprintf('%s promises "%s" but has no #[Behaviour] method for %s', $handler, $type, $config));
      }
    }
    $plans = [];
    foreach( $methods as $config => [$name] ) {
      $method = new \ReflectionMethod($handler, $name);
      $orders = $method->getAttributes(Behaviour::class)[0]->newInstance()->plans;
      if( !array_is_list($orders) || (bool) $orders !== is_subclass_of($config, IPlannedSagaBehaviour::class) ) {
        throw new IncorrectUsage("$handler::$name must declare plans exactly for planned Saga configs");
      }
      foreach( $orders as $order ) {
        try {
          new SagaPlan($order);
        } catch( \InvalidArgumentException|\TypeError $e ) {
          throw new IncorrectUsage("$handler::$name has an invalid Saga plan", 0, $e);
        }
      }
      if( $orders ) {
        $plans[$config] = $orders;
      }
    }
    return new self($handler, $types, $methods, $plans);
  }

  /**
   * One type map for several handlers. Handlers may share a binding; two
   * classes for one type are refused.
   *
   * It sees only the contracts it is given. Register the result, then call
   * assert_registered() once every plugin has registered.
   *
   * @return array<string, class-string<BaseBehaviourConfig>>
   */
  public static function bindings(self ...$contracts): array {
    $types = [];
    $owners = [];
    foreach( $contracts as $contract ) {
      foreach( $contract->types as $type => $config ) {
        if( isset($types[$type]) && $types[$type] !== $config ) {
          throw new IncorrectUsage(sprintf(
            'Behaviour type "%s" is %s for %s and %s for %s',
            $type, $types[$type], $owners[$type], $config, $contract->handler
          ));
        }
        $types[$type] = $config;
        $owners[$type] ??= $contract->handler;
      }
    }
    return $types;
  }

  /**
   * Check that stored rows of every declared type decode to the declared
   * class right now.
   */
  public function assert_registered(): void {
    foreach( $this->types as $type => $config ) {
      try {
        $registered = BaseBehaviourConfig::class_for_type($type);
      } catch( \InvalidArgumentException $e ) {
        throw new IncorrectUsage(sprintf('%s needs behaviour type "%s" (%s), which is not registered', $this->handler, $type, $config), 0, $e);
      }
      if( $registered !== $config ) {
        throw new IncorrectUsage(sprintf('%s needs behaviour type "%s" to be %s, but it is registered as %s', $this->handler, $type, $config, $registered));
      }
    }
  }

  /** A handler that names events to wait for needs a command to be woken with. Whether a phase waits at all shows only when its saga is built. */
  private static function assert_can_be_woken(string $handler): void {
    $events = WorkflowWaits::events_of($handler);
    foreach( $events as $event ) {
      if( !is_a($event, IIntegrationEvent::class, true) ) {
        throw new IncorrectUsage("$handler #[Awaits($event)]: $event must implement " . IIntegrationEvent::class);
      }
    }
    if( $events !== [] && !is_subclass_of($handler, IWakesByCommand::class) ) {
      throw new IncorrectUsage("$handler declares #[Awaits], so it must implement IWakesByCommand");
    }
  }

  /** @return array<string, class-string<BaseBehaviourConfig>> */
  private static function types_of(string $handler): array {
    if( !is_subclass_of($handler, AttributedWorkflowHandler::class) ) {
      throw new IncorrectUsage("$handler is not an AttributedWorkflowHandler");
    }
    $class = new \ReflectionClass($handler);
    if( $class->isAbstract() ) {
      throw new IncorrectUsage("$handler is abstract; compile the concrete handler");
    }
    // The nearest declaration: a test double or a lazy proxy is a subclass that
    // declares nothing. Its methods are still checked as they are.
    for( $declaring = $class; $declaring && !$declaring->getAttributes(Honours::class); ) {
      $declaring = $declaring->getParentClass();
    }
    if( !$declaring ) {
      throw new IncorrectUsage("$handler declares no vocabulary: add #[Honours(...)] to the class");
    }
    $honours = $declaring->getAttributes(Honours::class);

    $vocabulary = $honours[0]->newInstance()->vocabulary;
    if( !class_exists($vocabulary) ) {
      throw new IncorrectUsage("$handler honours $vocabulary, which does not exist");
    }
    $constant = (new \ReflectionClass($vocabulary))->getReflectionConstant('TYPES');
    if( $constant === false || !$constant->isPublic() ) {
      throw new IncorrectUsage("$handler honours $vocabulary, which has no public const TYPES");
    }
    $pairs = $constant->getValue();
    if( !is_array($pairs) || $pairs === [] || !array_is_list($pairs) ) {
      throw new IncorrectUsage("$handler: $vocabulary::TYPES must be a nonempty list of [type, config class] pairs");
    }

    $types = [];
    foreach( $pairs as $i => $pair ) {
      if( !is_array($pair) || !array_is_list($pair) || count($pair) !== 2
        || !is_string($pair[0]) || trim($pair[0]) === '' || is_int(array_key_first([$pair[0] => 0])) || !is_string($pair[1]) ) {
        throw new IncorrectUsage("$handler: $vocabulary::TYPES entry $i is not a [type, config class] pair, with a type that is not a number");
      }
      [$type, $config] = $pair;
      if( !is_subclass_of($config, BaseBehaviourConfig::class) || (new \ReflectionClass($config))->isAbstract() ) {
        throw new IncorrectUsage(sprintf('%s: %s::TYPES "%s" names %s, which is not a concrete behaviour config', $handler, $vocabulary, $type, $config));
      }
      $config = (new \ReflectionClass($config))->getName(); // as declared, whatever case or alias was written
      if( isset($types[$type]) ) {
        throw new IncorrectUsage(sprintf('%s: %s::TYPES lists type "%s" twice', $handler, $vocabulary, $type));
      }
      if( in_array($config, $types, true) ) {
        throw new IncorrectUsage(sprintf('%s: %s::TYPES lists %s twice', $handler, $vocabulary, $config));
      }
      $types[$type] = $config;
    }
    return $types;
  }

  /**
   * @param list<class-string<BaseBehaviourConfig>> $promised
   * @return array<class-string<BaseBehaviourConfig>, array{string, int}>
   */
  private static function methods_of(string $handler, array $promised): array {
    $methods = [];
    // The effective methods: an override that dropped the attribute is not a behaviour.
    foreach( (new \ReflectionClass($handler))->getMethods() as $method ) {
      if( $method->getAttributes(Behaviour::class) === [] ) {
        continue;
      }
      $label = $handler . '::' . $method->name;
      if( !$method->isProtected() || $method->isStatic() ) {
        throw new IncorrectUsage("$label: a #[Behaviour] method is protected and not static");
      }
      $config = self::config_of($method, $label);
      $config = class_exists($config) ? (new \ReflectionClass($config))->getName() : $config;
      if( !in_array($config, $promised, true) ) {
        throw new IncorrectUsage("$label executes $config, which is outside the handler's vocabulary");
      }
      if( isset($methods[$config]) ) {
        throw new IncorrectUsage(sprintf('%s: both %s and %s execute %s', $handler, $methods[$config][0], $method->name, $config));
      }
      $answers = is_subclass_of($config, ISagaBehaviour::class) ? [Saga::class] : [BehaviourExecutionResult::class, Result::class];
      if( !array_filter($answers, static fn(string $answer) => self::is_exactly($method->getReturnType(), $answer)) ) {
        throw new IncorrectUsage("$label must return " . implode(' or ', $answers));
      }
      $methods[$config] = [$method->name, $method->getNumberOfParameters()];
    }
    return $methods;
  }

  /** Check the parameters: (ExactConfig, WorkItem, ?BehaviourExecutionResult), the last two optional to declare. */
  private static function config_of(\ReflectionMethod $method, string $label): string {
    $parameters = $method->getParameters();
    if( $parameters === [] || count($parameters) > 3 ) {
      throw new IncorrectUsage("$label takes one to three parameters: the config, the WorkItem, the previous result");
    }
    foreach( $parameters as $i => $parameter ) {
      $type = $parameter->getType();
      $expected = self::PARAMETERS[$i] ?? ($type instanceof \ReflectionNamedType ? $type->getName() : '');
      if( $parameter->isVariadic() || $parameter->isPassedByReference() || !self::is_exactly($type, $expected, $i === 2) ) {
        throw new IncorrectUsage(sprintf('%s: parameter %d must be %s', $label, $i + 1, match( $i ) {
          0 => 'one config class',
          1 => WorkItem::class,
          default => '?' . BehaviourExecutionResult::class,
        }));
      }
    }
    return $parameters[0]->getType()->getName();
  }

  private static function is_exactly(?\ReflectionType $type, string $class, bool $nullable = false): bool {
    return $type instanceof \ReflectionNamedType && $type->getName() === $class && $type->allowsNull() === $nullable;
  }
}
