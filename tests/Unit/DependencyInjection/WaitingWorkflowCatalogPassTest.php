<?php

namespace TangibleDDD\Tests\Unit\DependencyInjection;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use TangibleDDD\Application\BehaviourWorkflows\ICarriesWorkflowWake;
use TangibleDDD\Application\BehaviourWorkflows\IWakesByCommand;
use TangibleDDD\Application\BehaviourWorkflows\WaitingWorkflowCatalog;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowWake;
use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Infra\DependencyInjection\DDDCompilerPasses;
use TangibleDDD\Infra\DependencyInjection\WaitingWorkflowCatalogPass;

/** Handlers whose runs wait are known to a container without being built: they have dependencies that need a database. */
class WaitingWorkflowCatalogPassTest extends TestCase {

  public function test_a_container_without_waiting_handlers_has_an_empty_public_catalogue(): void {
    $builder = new ContainerBuilder();
    DDDCompilerPasses::register($builder);
    $builder->compile();

    $this->assertSame([], $builder->get(WaitingWorkflowCatalog::class)->all());
  }

  public function test_the_documented_instanceof_line_is_enough(): void {
    $builder = new ContainerBuilder();
    $builder->registerForAutoconfiguration(IWakesByCommand::class)->addTag('ddd.waiting_workflow');
    $builder->register(WaitingReporting::class)->setAutoconfigured(true);
    DDDCompilerPasses::register($builder);
    $builder->compile();

    $this->assertSame([WaitingReporting::class], $builder->get(WaitingWorkflowCatalog::class)->all());
  }

  public function test_a_handler_registered_twice_is_listed_once_and_a_child_definition_by_its_real_class(): void {
    $builder = new ContainerBuilder();
    $builder->setParameter('reporting', WaitingReporting::class);
    $builder->register('first', '%reporting%')->addTag(WaitingWorkflowCatalog::TAG);
    $builder->register('prototype', WaitingReporting::class)->setAbstract(true);
    $builder->setDefinition('second', (new ChildDefinition('prototype'))->addTag(WaitingWorkflowCatalog::TAG));
    DDDCompilerPasses::register($builder);
    $builder->compile();

    $this->assertSame([WaitingReporting::class], $builder->get(WaitingWorkflowCatalog::class)->all());
  }

  public function test_a_container_that_is_still_a_builder_can_be_asked_directly(): void {
    $builder = new ContainerBuilder();
    $builder->register(WaitingReporting::class)->addTag(WaitingWorkflowCatalog::TAG);

    $this->assertSame([WaitingReporting::class], WaitingWorkflowCatalogPass::handlers($builder));
  }

  public function test_the_tag_on_anything_else_is_refused(): void {
    $builder = new ContainerBuilder();
    $builder->register('not_a_handler', \stdClass::class)->addTag(WaitingWorkflowCatalog::TAG);
    DDDCompilerPasses::register($builder);

    $this->expectException(InvalidArgumentException::class);
    $this->expectExceptionMessage('stdClass is tagged ddd.waiting_workflow but does not implement ' . IWakesByCommand::class);
    $builder->compile();
  }
}

/** Never built here. */
final class WaitingReporting implements IWakesByCommand {

  public function __construct(public readonly \PDO $needs_a_database) {}

  public static function wake_command(WorkflowWake $wake): ICommand&ICarriesWorkflowWake {
    throw new \LogicException('unused');
  }
}
