<?php

declare(strict_types=1);

namespace TangibleDDD\Core\Tests\Unit\BehaviourWorkflows;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowPasses;
use TangibleDDD\Application\Correlation\Correlation;
use TangibleDDD\Application\Correlation\CorrelationMiddleware;
use TangibleDDD\Application\Correlation\TraceContext;
use TangibleDDD\Application\Events\EventsUnitOfWork;
use TangibleDDD\Application\Logging\Redactor;
use TangibleDDD\Core\Tests\Unit\Fixtures\AcmeConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\RecordingLogger;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\AttributedReporting;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\CorrectionConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\FieldChanged;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\Journal;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\JournaledItems;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\JournaledRuns;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\NoticeConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ReportingVocabulary;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\ResendConfig;
use TangibleDDD\Core\Tests\Unit\Fixtures\Workflow\WaitBench;
use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Runtime\Audit\IAuditSink;
use TangibleDDD\Runtime\HostDefaults;
use TangibleDDD\Testing\InMemoryAuditSink;

require_once dirname(__DIR__) . '/Fixtures/Workflow/WorkflowFixtures.php';
require_once dirname(__DIR__) . '/Fixtures/Workflow/ReportingFixtures.php';
require_once dirname(__DIR__) . '/Fixtures/Workflow/WaitFixtures.php';

/**
 * A pass is what one command did to one run. The command's audit row takes it
 * along when the command ends; nothing in the run depends on it.
 */
final class WorkflowPassesTest extends TestCase {

  private Journal $journal;
  private JournaledRuns $runs;
  private JournaledItems $items;
  private InMemoryAuditSink $audit;

  protected function setUp(): void {
    HostDefaults::reset_for_tests();
    BaseBehaviourConfig::reset_types_for_tests();
    foreach (ReportingVocabulary::TYPES as [$type, $class]) {
      BaseBehaviourConfig::register_type($type, $class);
    }
    HostDefaults::provide(LoggerInterface::class, new RecordingLogger());
    $this->journal = new Journal();
    $this->runs = new JournaledRuns($this->journal);
    $this->items = new JournaledItems();
    $this->audit = new InMemoryAuditSink();
  }

  protected function tearDown(): void {
    WaitBench::$current = null;
    Correlation::reset();
    WorkflowPasses::reset();
    BaseBehaviourConfig::reset_types_for_tests();
    HostDefaults::reset_for_tests();
  }

  /** Run $work as one command. Returns the passes its audit row carries. */
  private function in_a_command(\Closure $work, ?IAuditSink $sink = null): array {
    $bracket = new CorrelationMiddleware(new AcmeConfig(), new EventsUnitOfWork(), new Redactor(), $sink ?? $this->audit);
    $bracket->execute(new class {}, $work);
    return array_map(
      static fn ($pass) => [$pass->workflow_id, $pass->steps],
      $this->audit->closed === [] ? [] : $this->audit->closed[array_key_last($this->audit->closed)]->workflow_passes,
    );
  }

  private function reporting(array $failing = [], bool $out_of_time = false): AttributedReporting {
    $reporting = AttributedReporting::on($this->runs, $this->items, $this->journal);
    $reporting->failing = $failing;
    $reporting->out_of_time = $out_of_time;
    return $reporting;
  }

  private function seed(BaseBehaviourConfig ...$configs): int {
    return $this->runs->seed(new BehaviourWorkflow(null, 7, 'request', $configs));
  }

  private static function step(int $idx, int $phase, string $status, array $items): array {
    return ['behaviour_idx' => $idx, 'phase' => $phase, 'status' => $status, 'items' => $items];
  }

  public function test_a_pass_names_every_step_it_worked_on_and_how_each_item_ended(): void {
    $id = $this->seed(new NoticeConfig(['a', 'b']), new CorrectionConfig());

    $passes = $this->in_a_command(fn () => $this->reporting()->redeliver($id));

    self::assertSame([[$id, [
      self::step(0, 1, 'completed', ['a' => 'done', 'b' => 'done']),
      self::step(1, 1, 'completed', ['42' => 'skipped']),
      self::step(1, 2, 'waiting', ['42' => 'waiting']),
    ]]], $passes);
  }

  public function test_the_command_that_goes_on_has_a_pass_of_its_own(): void {
    $id = $this->seed(new NoticeConfig(['a', 'b']));

    $first = $this->in_a_command(fn () => $this->reporting(out_of_time: true)->redeliver($id));
    $second = $this->in_a_command(fn () => $this->reporting()->redeliver($id));

    self::assertSame([[$id, [self::step(0, 1, 'batched', ['a' => 'done'])]]], $first);
    self::assertSame([[$id, [self::step(0, 1, 'completed', ['b' => 'done'])]]], $second);
    self::assertNotSame($this->audit->closed[0]->command_id, $this->audit->closed[1]->command_id);
  }

  /** The failed item moves to the child run and is reset there; what happened to it here stays on record. */
  public function test_a_fork_does_not_rewrite_the_pass_it_happened_in(): void {
    $id = $this->seed(new NoticeConfig(['a', 'b']));

    $passes = $this->in_a_command(fn () => $this->reporting(failing: ['b'])->redeliver($id));

    self::assertSame([[$id, [self::step(0, 1, 'forked', ['a' => 'done', 'b' => 'failed'])]]], $passes);
  }

  public function test_a_pass_that_finds_nothing_to_run_says_so(): void {
    $id = $this->seed(new NoticeConfig());
    $this->in_a_command(fn () => $this->reporting(out_of_time: true)->redeliver($id));

    self::assertSame([[$id, [self::step(0, 1, 'completed', [])]]], $this->in_a_command(fn () => $this->reporting()->redeliver($id)));
  }

  public function test_what_ran_before_an_exception_is_kept(): void {
    $id = $this->seed(new NoticeConfig(['a', 'b']));
    $reporting = $this->reporting();
    $reporting->throwing = 'b';

    try {
      $this->in_a_command(fn () => $reporting->redeliver($id));
      self::fail('the exception has to come through');
    } catch (\DomainException) {
    }

    self::assertSame('error', $this->audit->closed[0]->status);
    self::assertSame([self::step(0, 1, 'failed', ['a' => 'done'])], $this->audit->closed[0]->workflow_passes[0]->steps);
  }

  public function test_the_wake_of_a_wait_is_a_pass(): void {
    $passes = [];
    $bench = new WaitBench();
    $bench->bus = function (object $command, \Closure $handle) use (&$passes): void {
      $passes[] = $this->in_a_command($handle);
    };
    $id = $bench->start(new CorrectionConfig());
    $bench->work();
    $bench->email = 'right';
    $bench->arrives(new FieldChanged(5), 'e1');
    $bench->work();

    self::assertSame([
      'parks' => [[$id, [self::step(0, 1, 'completed', ['42' => 'skipped']), self::step(0, 2, 'waiting', ['42' => 'waiting'])]]],
      'the look' => [[$id, [self::step(0, 2, 'waiting', ['42' => 'waiting'])]]],
      'the event' => [[$id, [
        self::step(0, 2, 'completed', ['42' => 'done']),
        self::step(0, 3, 'completed', ['42' => 'done']),
        self::step(0, 4, 'completed', ['42' => 'done']),
      ]]],
    ], array_combine(['parks', 'the look', 'the event'], $passes));
  }

  public function test_a_run_does_the_same_with_no_audit_and_with_one_that_fails(): void {
    foreach ([null, new \TangibleDDD\Runtime\Audit\NullAuditSink(), new InMemoryAuditSink(failOnClose: new \RuntimeException('full'))] as $sink) {
      $id = $this->seed(new ResendConfig(), new NoticeConfig(['a', 'b']));
      $work = fn () => $this->reporting()->redeliver($id);
      $sink === null ? $work() : $this->in_a_command($work, $sink);
      $this->reporting()->wake($id);
      self::assertTrue($this->runs->get_by_id($id)->is_complete());
    }
    self::assertSame(array_fill(0, 3, ['notice:a:a', 'notice:b:b']), array_chunk($this->journal->only('notice'), 2));
  }

  public function test_nothing_is_kept_in_memory_after_the_command(): void {
    $id = $this->seed(new NoticeConfig());
    $this->in_a_command(fn () => $this->reporting()->redeliver($id));

    self::assertSame([], WorkflowPasses::of($this->audit->closed[0]->command_id));
  }

  /** No audit record will ever take these, so a long-lived worker would keep them for good. */
  public function test_nothing_is_kept_for_a_run_that_no_command_drives(): void {
    $id = $this->seed(new NoticeConfig());

    Correlation::within((new TraceContext('story'))->for_fact('evt-1', 'X'), fn () => $this->reporting()->redeliver($id));

    self::assertTrue($this->runs->get_by_id($id)->is_complete());
    self::assertSame([], WorkflowPasses::of('evt-1'));
  }
}
