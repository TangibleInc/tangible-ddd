<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\V8\Fakes;

use TangibleDDD\Application\BehaviourWorkflows\AttributedWorkflowHandler;
use TangibleDDD\Application\BehaviourWorkflows\Behaviour;
use TangibleDDD\Application\BehaviourWorkflows\Honours;
use TangibleDDD\Application\BehaviourWorkflows\ICarriesWorkflowWake;
use TangibleDDD\Application\BehaviourWorkflows\IWakesByCommand;
use TangibleDDD\Application\BehaviourWorkflows\Result;
use TangibleDDD\Application\BehaviourWorkflows\Saga;
use TangibleDDD\Application\BehaviourWorkflows\WaitLimit;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowWake;
use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Application\Correlation\CorrelationMiddleware;
use TangibleDDD\Application\Events\EventsUnitOfWork;
use TangibleDDD\Application\Logging\Redactor;
use TangibleDDD\Application\Process\AwaitEvent;
use TangibleDDD\Application\Process\Awaits;
use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\ISagaBehaviour;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItem;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemList;
use TangibleDDD\Infra\DDDConfig;
use TangibleDDD\Infra\Persistence\BehaviourWorkflowRepository;
use TangibleDDD\Infra\Persistence\WorkItemRepository;

final class WaitingConfig extends BaseBehaviourConfig implements ISagaBehaviour {

  public function get_behaviour_type(): string { return 'v12_waiting'; }
  public function no_phases(): int { return 3; }

  protected static function from_json_instance(\stdClass|array $rendered_data, ...$params): static { return new static(); }
}

final class WaitingVocabulary {
  public const TYPES = [['v12_waiting', WaitingConfig::class]];
}

final class ContinueWaiting implements ICommand, ICarriesWorkflowWake {

  public function __construct(public readonly int $workflow_id, public readonly ?WorkflowWake $wake = null) {}

  public function workflow_wake(): ?WorkflowWake { return $this->wake; }

  /** The bus of a consumer, reduced to the bracket that audits the command. */
  public function send(): mixed {
    return (new CorrelationMiddleware(WaitingWorkflow::config(), new EventsUnitOfWork(), new Redactor()))
      ->execute($this, fn () => WaitingWorkflow::on_wordpress()->handle($this));
  }
}

/** Invites, waits until self::$answered, sends. On the framework's own WordPress repositories. */
#[Awaits(V8Fact::class)]
#[Honours(WaitingVocabulary::class)]
final class WaitingWorkflow extends AttributedWorkflowHandler implements IWakesByCommand {

  public static bool $answered = false;
  /** @var list<string> */
  public static array $did = [];
  /** @var list<\Throwable> thrown by the phase behind the wait, one per run of it */
  public static array $breaks = [];
  public static ?\Throwable $asking_breaks = null;

  public static function reset(): void {
    self::$answered = false;
    self::$did = self::$breaks = [];
    self::$asking_breaks = null;
  }

  public static function config(): DDDConfig {
    return new DDDConfig('ddd8it', __NAMESPACE__, '8.0-test');
  }

  public static function on_wordpress(): self {
    $config = self::config();
    return new self(new BehaviourWorkflowRepository(new EventsUnitOfWork(), $config), new WorkItemRepository($config), $config);
  }

  public static function wake_command(WorkflowWake $wake): ICommand&ICarriesWorkflowWake {
    return new ContinueWaiting($wake->workflow_id, $wake);
  }

  public static function begin(): int {
    $self = self::on_wordpress();
    $run = new BehaviourWorkflow(null, 1, 'v12', [new WaitingConfig()]);
    $self->workflow_repo->save($run);
    (new ContinueWaiting((int) $run->get_id()))->send();
    return (int) $run->get_id();
  }

  public static function stored(int $id): BehaviourWorkflow {
    return self::on_wordpress()->workflow_repo->get_by_id($id);
  }

  #[Behaviour]
  protected function run(WaitingConfig $config, WorkItem $item): Saga {
    return Saga::sequence(
      static function (): Result {
        self::$did[] = 'invite';
        return Result::completed();
      },
      Saga::wait(static function (): Result {
        [$breaks, self::$asking_breaks] = [self::$asking_breaks, null];
        if ($breaks !== null) {
          throw $breaks;
        }
        return self::$answered ? Result::completed() : Result::await(new AwaitEvent(V8Fact::class, ['n' => 7]), WaitLimit::go_on_after(3600));
      }),
      static function (): Result {
        self::$did[] = 'send';
        $breaks = array_shift(self::$breaks);
        return $breaks === null ? Result::completed() : throw $breaks;
      },
    );
  }

  protected function get_workflows(ICommand $command): array {
    return [$this->workflow_repo->get_by_id($command->workflow_id)];
  }

  protected function generate_work_items(BehaviourWorkflow $workflow, BaseBehaviourConfig $config): WorkItemList {
    return new WorkItemList([new WorkItem(null, 0, 0, 1, 'x')]);
  }

  protected function reschedule(BehaviourWorkflow $workflow, int $delay_seconds): void {}
}
