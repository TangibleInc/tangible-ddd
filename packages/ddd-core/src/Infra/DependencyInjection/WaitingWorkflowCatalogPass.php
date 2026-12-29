<?php

declare(strict_types=1);

namespace TangibleDDD\Infra\DependencyInjection;

use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use TangibleDDD\Application\BehaviourWorkflows\IWakesByCommand;
use TangibleDDD\Application\BehaviourWorkflows\WaitingWorkflowCatalog;

/** Collects the services tagged `ddd.waiting_workflow` into a WaitingWorkflowCatalog. */
final class WaitingWorkflowCatalogPass implements CompilerPassInterface {

  public function process(ContainerBuilder $container): void {
    $container->register(WaitingWorkflowCatalog::class, WaitingWorkflowCatalog::class)
      ->setArguments([self::handlers($container)])
      ->setPublic(true);
  }

  /**
   * Also for a consumer that keeps its ContainerBuilder and never registered
   * the pass.
   *
   * @return list<class-string<IWakesByCommand>>
   */
  public static function handlers(ContainerBuilder $container): array {
    $handlers = [];
    foreach( array_keys($container->findTaggedServiceIds(WaitingWorkflowCatalog::TAG)) as $id ) {
      $class = $container->getParameterBag()->resolveValue($container->getDefinition($id)->getClass() ?? $id);
      if( !is_string($class) || !is_subclass_of($class, IWakesByCommand::class) ) {
        throw new InvalidArgumentException((is_string($class) ? $class : $id) . ' is tagged ' . WaitingWorkflowCatalog::TAG . ' but does not implement ' . IWakesByCommand::class);
      }
      $handlers[] = $class;
    }
    return array_values(array_unique($handlers));
  }
}
