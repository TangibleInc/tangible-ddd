<?php

declare(strict_types=1);

namespace TangibleDDD\Core\Tests\Unit\Fixtures\Workflow;

use TangibleDDD\Application\BehaviourWorkflows\AttributedWorkflowHandler;
use TangibleDDD\Application\BehaviourWorkflows\Behaviour;
use TangibleDDD\Application\BehaviourWorkflows\Honours;
use TangibleDDD\Application\BehaviourWorkflows\Saga;
use TangibleDDD\Application\BehaviourWorkflows\StartsFromFacts;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowHandler;
use TangibleDDD\Application\Commands\ICommand;
use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\Exceptions\InvariantException;
use TangibleDDD\Domain\Repositories\IBehaviourWorkflowRepository;
use TangibleDDD\Domain\Repositories\IWorkItemRepository;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BatchableBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionStatus;
use TangibleDDD\Domain\ValueObjects\Behaviours\ISagaBehaviour;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItem;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemList;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemStatus;
use TangibleDDD\Testing\InMemoryTransactional;

/** What happened, in order: effects, saves and schedules in one list. */
final class Journal {

  /** @var list<string> */
  public array $lines = [];

  public function add(string $line): void {
    $this->lines[] = $line;
  }

  /** @return list<string> the lines that start with one of the prefixes */
  public function only(string ...$prefixes): array {
    return array_values(array_filter(
      $this->lines,
      static fn (string $line) => array_filter($prefixes, static fn (string $p) => str_starts_with($line, $p)) !== [],
    ));
  }
}

/** Rows that roll back with an InMemoryTransactionBoundary they are enlisted in, and writes that can go wrong. */
trait RollsBack {

  /** @var array<int, string> */
  public array $rows = [];

  /** 'throw': the next save fails; 'ignore': the next save is lost without a word, as wpdb does it. */
  public ?string $next_save = null;

  public function snapshot(): mixed {
    return $this->rows;
  }

  public function restore(mixed $state): void {
    $this->rows = $state;
  }

  /** @return bool false when this write is lost */
  private function may_write(): bool {
    [$fate, $this->next_save] = [$this->next_save, null];
    return match ($fate) {
      null => true,
      'ignore' => false,
      default => throw new \RuntimeException('disk full'),
    };
  }
}

/** Stores serialized copies, so every read is what a fresh process would load. */
final class JournaledRuns implements IBehaviourWorkflowRepository, InMemoryTransactional {
  use RollsBack;

  public function __construct(private readonly Journal $journal) {}

  public function get_by_id(int $id): BehaviourWorkflow {
    return unserialize($this->rows[$id] ?? throw new \RuntimeException("no workflow $id"));
  }

  public function get_by_ref_id(int $ref_id, string $ref_type): array {
    return [];
  }

  public function save(BehaviourWorkflow $workflow): void {
    if ($workflow->get_id() === null) {
      $workflow->set_id(count($this->rows) + 1);
    }
    $this->journal->add('save-run#' . $workflow->get_id());
    if ($this->may_write()) {
      $this->rows[(int) $workflow->get_id()] = serialize($workflow);
    }
  }

  /** Put a row in place without journaling it: it was there before the test began. */
  public function seed(BehaviourWorkflow $workflow): int {
    $workflow->set_id(count($this->rows) + 1);
    $this->rows[(int) $workflow->get_id()] = serialize($workflow);
    return (int) $workflow->get_id();
  }
}

/** The work item ledger, as serialized copies. */
final class JournaledItems implements IWorkItemRepository, InMemoryTransactional {
  use RollsBack;

  public function get_by_id(int $id): WorkItem {
    return unserialize($this->rows[$id]);
  }

  public function find_by_unique(int $workflow_id, int $behaviour_idx, int $phase, string $item_key): ?WorkItem {
    foreach ($this->get_for_step($workflow_id, $behaviour_idx, $phase) as $item) {
      if ($item->item_key === $item_key) {
        return $item;
      }
    }
    return null;
  }

  public function get_for_step(int $workflow_id, int $behaviour_idx, int $phase): WorkItemList {
    return new WorkItemList(array_values(array_filter(
      array_map(unserialize(...), $this->rows),
      static fn (WorkItem $i) => [$i->workflow_id, $i->behaviour_idx, $i->phase] === [$workflow_id, $behaviour_idx, $phase],
    )));
  }

  public function save(WorkItem $item): void {
    if ($item->get_id() === null) {
      $item->set_id(count($this->rows) + 1);
    }
    if ($this->may_write()) {
      $this->rows[(int) $item->get_id()] = serialize($item);
    }
  }
}

/** One item per key in the batch; a partial failure forks. */
final class NoticeConfig extends BatchableBehaviourConfig {

  public function get_behaviour_type(): string { return 'notice'; }
  public function get_default_batch_size(): int { return 10; }
  public function clone_with_batch(array $batch): static { return new static($batch); }

  protected static function from_json_instance(\stdClass|array $rendered_data, ...$params): static {
    return new static((array) ($rendered_data->batch ?? []));
  }
}

/** Phase 1 waits for a timer, phase 2 resends. */
final class ResendConfig extends BaseBehaviourConfig implements ISagaBehaviour {

  public function __construct(public readonly int $delay = 120) {
    parent::__construct();
  }

  public function get_behaviour_type(): string { return 'resend'; }
  public function no_phases(): int { return 2; }

  protected static function from_json_instance(\stdClass|array $rendered_data, ...$params): static {
    return new static((int) $rendered_data->delay);
  }
}

/** Phase 1 asks, phase 2 waits for someone else, phase 3 resends, phase 4 tells. */
final class CorrectionConfig extends BaseBehaviourConfig implements ISagaBehaviour {

  /** @param list<string> $fields */
  public function __construct(public readonly array $fields = ['email']) {
    parent::__construct();
  }

  public function get_behaviour_type(): string { return 'correction'; }
  public function no_phases(): int { return 4; }

  protected static function from_json_instance(\stdClass|array $rendered_data, ...$params): static {
    return new static((array) $rendered_data->fields);
  }
}

/** A registered config that belongs to some other handler. */
final class ForeignConfig extends BaseBehaviourConfig {

  public function get_behaviour_type(): string { return 'foreign'; }

  protected static function from_json_instance(\stdClass|array $rendered_data, ...$params): static {
    return new static();
  }
}

/** The lifecycle and phase bodies shared by every way of dispatching them. */
trait ReportingSteps {
  use StartsFromFacts;

  public Journal $journal;

  /** @var list<BehaviourWorkflow> what get_workflows() answers */
  public array $answer = [];

  /** @var list<string> item keys whose notice fails, and phase bodies ('ask', 'resend') that fail */
  public array $failing = [];

  /** The item key whose notice throws. */
  public ?string $throwing = null;

  /** Every chunk stops after one item, as when the time limit is reached. */
  public bool $out_of_time = false;

  public static function on(JournaledRuns $runs, JournaledItems $items, Journal $journal): static {
    $handler = new static($runs, $items);
    $handler->journal = $journal;
    return $handler;
  }

  public function workflow_from_fact(\TangibleDDD\Domain\Events\IIntegrationEvent $fact): ?BehaviourWorkflow {
    return null;
  }

  /** What a consumer does on a wake: check the run, release the waiting items, then run. */
  public function wake(int $id): void {
    $run = $this->workflow_repo->get_by_id($id);
    $this->validate_workflow($run);
    foreach ($this->item_repo->get_for_step($id, $run->get_current_idx(), $run->get_current_phase())->waiting() as $item) {
      $item->status = WorkItemStatus::pending;
      $this->item_repo->save($item);
    }
    $this->redeliver($id);
  }

  /** A dispatch that releases nothing. */
  public function redeliver(int $id): void {
    $this->handle_workflow($this->workflow_repo->get_by_id($id));
  }

  protected function get_workflows(ICommand $command): array {
    return $this->answer;
  }

  protected function resources_exceeded(): bool {
    return $this->out_of_time;
  }

  protected function generate_work_items(BehaviourWorkflow $workflow, BaseBehaviourConfig $config): WorkItemList {
    $keys = $config instanceof NoticeConfig && $config->batch !== [] ? $config->batch : ['42'];
    return new WorkItemList(array_map(
      static fn (string $key) => new WorkItem(null, 0, 0, 1, $key, payload: ['seed' => $key]),
      $keys,
    ));
  }

  protected function reschedule(BehaviourWorkflow $workflow, int $delay_seconds): void {
    $this->journal->add("schedule#{$workflow->get_id()}+$delay_seconds");
  }

  private function done(BaseBehaviourConfig $config, WorkItem $item, BehaviourExecutionStatus $status, bool $success = true): BehaviourExecutionResult {
    return BehaviourExecutionResult::builder($config, $item->phase)($success, $status->value, $status);
  }

  private function send_notice(NoticeConfig $config, WorkItem $item): BehaviourExecutionResult {
    $this->journal->add('notice:' . $item->item_key . ':' . ($item->payload['seed'] ?? 'none'));
    if ($item->item_key === $this->throwing) {
      throw new \DomainException('the mail server is gone');
    }
    return in_array($item->item_key, $this->failing, true)
      ? $this->done($config, $item, BehaviourExecutionStatus::failed, false)
      : $this->done($config, $item, BehaviourExecutionStatus::completed);
  }

  private function wait_for_timer(ResendConfig $config, WorkItem $item, ?BehaviourExecutionResult $previous): BehaviourExecutionResult {
    if ($previous?->status === BehaviourExecutionStatus::waiting) {
      return $this->done($config, $item, BehaviourExecutionStatus::completed);
    }
    $this->reschedule($this->current_workflow, $config->delay);
    return $this->done($config, $item, BehaviourExecutionStatus::waiting);
  }

  private function resend(BaseBehaviourConfig $config, WorkItem $item, ?BehaviourExecutionResult $previous): BehaviourExecutionResult {
    $this->journal->add("resend:phase{$item->phase}:after-phase{$previous?->phase}-{$previous?->status->value}");
    return $this->done_unless_failing('resend', $config, $item, BehaviourExecutionStatus::completed);
  }

  private function ask(CorrectionConfig $config, WorkItem $item): BehaviourExecutionResult {
    $this->journal->add('ask');
    return $this->done_unless_failing('ask', $config, $item, BehaviourExecutionStatus::skipped);
  }

  private function done_unless_failing(string $body, BaseBehaviourConfig $config, WorkItem $item, BehaviourExecutionStatus $status): BehaviourExecutionResult {
    return in_array($body, $this->failing, true)
      ? $this->done($config, $item, BehaviourExecutionStatus::failed, false)
      : $this->done($config, $item, $status);
  }

  private function wait_for_correction(CorrectionConfig $config, WorkItem $item, ?BehaviourExecutionResult $previous): BehaviourExecutionResult {
    if ($previous?->status === BehaviourExecutionStatus::waiting) {
      return $this->done($config, $item, BehaviourExecutionStatus::completed);
    }
    $this->journal->add('prime');
    return $this->done($config, $item, BehaviourExecutionStatus::waiting);
  }

  private function tell(CorrectionConfig $config, WorkItem $item): BehaviourExecutionResult {
    $this->journal->add('tell');
    return $this->done($config, $item, BehaviourExecutionStatus::completed);
  }
}

/** The 0.9.4 way: one execute_one() with type and phase switches. */
final class ImperativeReporting extends WorkflowHandler {
  use ReportingSteps;

  protected function execute_one(BaseBehaviourConfig $config, WorkItem $item, ?BehaviourExecutionResult $previous): BehaviourExecutionResult {
    if ($config instanceof NoticeConfig) {
      return $this->send_notice($config, $item);
    }
    if ($config instanceof ResendConfig) {
      return $item->phase === 1 ? $this->wait_for_timer($config, $item, $previous) : $this->resend($config, $item, $previous);
    }
    if ($config instanceof CorrectionConfig) {
      return match ($item->phase) {
        1 => $this->ask($config, $item),
        2 => $this->wait_for_correction($config, $item, $previous),
        3 => $this->resend($config, $item, $previous),
        4 => $this->tell($config, $item),
        default => throw new InvariantException('Invalid phase'),
      };
    }
    throw new InvariantException('Invalid behaviour');
  }
}

final class ReportingVocabulary {
  public const TYPES = [
    ['notice', NoticeConfig::class],
    ['resend', ResendConfig::class],
    ['correction', CorrectionConfig::class],
  ];
}

/** The same bodies, declared. */
#[Honours(ReportingVocabulary::class)]
class AttributedReporting extends AttributedWorkflowHandler {
  use ReportingSteps;

  #[Behaviour]
  protected function notice(NoticeConfig $config, WorkItem $item): BehaviourExecutionResult {
    return $this->send_notice($config, $item);
  }

  #[Behaviour]
  protected function resend_later(ResendConfig $config, WorkItem $item, ?BehaviourExecutionResult $previous): Saga {
    return Saga::sequence(
      fn () => $this->wait_for_timer($config, $item, $previous),
      fn () => $this->resend($config, $item, $previous),
    );
  }

  #[Behaviour]
  protected function correct(CorrectionConfig $config, WorkItem $item, ?BehaviourExecutionResult $previous): Saga {
    return Saga::sequence(
      fn () => $this->ask($config, $item),
      fn () => $this->wait_for_correction($config, $item, $previous),
      fn () => $this->resend($config, $item, $previous),
      fn () => $this->tell($config, $item),
    );
  }
}

/** A deploy that lost a phase: ResendConfig still says two. */
#[Honours(ReportingVocabulary::class)]
final class ShortenedReporting extends AttributedReporting {
  #[Behaviour]
  protected function resend_later(ResendConfig $config, WorkItem $item, ?BehaviourExecutionResult $previous): Saga {
    return Saga::sequence(function (): never { throw new \RuntimeException('ran a phase'); });
  }
}

/** Its notice throws whatever the test put in $throws. */
#[Honours(ReportingVocabulary::class)]
final class ThrowingReporting extends AttributedReporting {
  public \Throwable $throws;

  #[Behaviour]
  protected function notice(NoticeConfig $config, WorkItem $item): BehaviourExecutionResult {
    throw $this->throws;
  }
}

/** Records the command id each notice would dispatch under (W4). */
#[Honours(ReportingVocabulary::class)]
final class DispatchingReporting extends AttributedReporting {
  /** @var list<?string> */
  public array $ids = [];

  #[Behaviour]
  protected function notice(NoticeConfig $config, WorkItem $item): BehaviourExecutionResult {
    $this->ids[] = \TangibleDDD\Runtime\Ids\DeterministicCommandId::take();
    return parent::notice($config, $item);
  }
}

/** Writes NoticeConfig's type. */
final class ImpostorConfig extends BaseBehaviourConfig {
  public function get_behaviour_type(): string { return 'notice'; }

  protected static function from_json_instance(\stdClass|array $rendered_data, ...$params): static {
    return new static();
  }
}

final class NoticeVocabulary {
  public const TYPES = [['notice', NoticeConfig::class]];
}

final class ForeignVocabulary {
  public const TYPES = [['foreign', ForeignConfig::class]];
}

/** Its behaviour has the name of a private method of AttributedWorkflowHandler. */
#[Honours(NoticeVocabulary::class)]
final class ContractReporting extends AttributedWorkflowHandler {
  use ReportingSteps;

  #[Behaviour]
  protected function contract(NoticeConfig $config, WorkItem $item): BehaviourExecutionResult {
    return $this->send_notice($config, $item);
  }
}

#[Honours(ForeignVocabulary::class)]
final class ForeignReporting extends AttributedWorkflowHandler {
  use ReportingSteps;

  #[Behaviour]
  protected function foreign(ForeignConfig $config, WorkItem $item): BehaviourExecutionResult {
    return $this->done($config, $item, BehaviourExecutionStatus::completed);
  }
}
