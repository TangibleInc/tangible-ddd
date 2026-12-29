<?php

declare(strict_types=1);

namespace TangibleDDD\Conformance\Scenarios;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\TestWith;
use TangibleDDD\Application\BehaviourWorkflows\RunInterrupted;
use TangibleDDD\Application\BehaviourWorkflows\WaitLimit;
use TangibleDDD\Application\BehaviourWorkflows\WaitState;
use TangibleDDD\Application\BehaviourWorkflows\WakeNotAnswered;
use TangibleDDD\Application\BehaviourWorkflows\WorkflowWaits;
use TangibleDDD\Application\Correlation\Correlation;
use TangibleDDD\Application\Correlation\TraceContext;
use TangibleDDD\Conformance\ConformanceTestCase;
use TangibleDDD\Conformance\Fixtures\Workflow\AnswerGiven;
use TangibleDDD\Conformance\Fixtures\Workflow\ContinueReport;
use TangibleDDD\Conformance\Fixtures\Workflow\ReportConfig;
use TangibleDDD\Conformance\Fixtures\Workflow\WaitingReport;
use TangibleDDD\Conformance\ProcessHost;
use TangibleDDD\Conformance\Support\ConformanceConfig;
use TangibleDDD\Conformance\WorkflowWaitHost;
use TangibleDDD\Domain\BehaviourWorkflow;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\WorkItemStatus;
use TangibleDDD\Runtime\Scheduling\WakeupIntent;

/**
 * A saga phase that waits (Saga::wait()), on the host's own stores. Every
 * dispatch builds a new handler, so whatever carries over came from storage.
 * The rules themselves are unit tested in ddd-core (SagaWaitTest); here it is
 * the storage: what commits together, what round-trips, who wins.
 */
abstract class WorkflowWaitScenarios extends ConformanceTestCase {

  /** @var array<string, WakeupIntent> wakes that must not be tried again by themselves */
  private array $for_operator = [];

  protected function setUp(): void {
    WaitingReport::reset();
    parent::setUp();
    $this->for_operator = [];
    BaseBehaviourConfig::register_type(ReportConfig::TYPE, ReportConfig::class);
    $host = $this->waiting();
    WaitingReport::$bus = $this->host->command_bus([
      ContinueReport::class => function (ContinueReport $command) use ($host): void {
        $handler = new WaitingReport($host->workflows(), $host->work_items(), new ConformanceConfig('conformance'));
        $handler->use_waits($this->waits());
        $handler->handle($command);
      },
    ]);
  }

  protected function tearDown(): void {
    parent::tearDown();
    WaitingReport::reset();
  }

  #[TestDox('a waiting run is stored with its item, its wait and its look; the event wakes it in another process and it goes on once')]
  public function test_a_run_waits_and_goes_on(): void {
    WaitingReport::$limit = WaitLimit::leave_after(3600);
    $id = $this->start('zoë');

    $wait = $this->waiting()->wait_store()->open_wait_of($id);
    self::assertNotNull($wait);
    self::assertSame([$id, WaitingReport::class, 0, 2, false, 'story-1'], [$wait->workflow_id, $wait->handler, $wait->behaviour_idx, $wait->phase, $wait->goes_on, $wait->correlation_id]);
    self::assertSame(3600, $wait->due_at?->getTimestamp() - $wait->opened_at->getTimestamp());
    self::assertSame(WorkItemStatus::waiting, $this->item_status($id, 2));
    self::assertSame(['due', 'look'], $this->scheduled());
    $this->work();
    self::assertSame(['due'], $this->scheduled(), 'the look found nothing');
    (new ContinueReport($id))->send();
    self::assertEquals($wait, $this->waiting()->wait_store()->find($wait->id), 'a dispatch that is no wake leaves it alone');

    WaitingReport::$answers['zoë'] = 'oui';
    $event = new AnswerGiven('zoë', 'oui "bien" 100% \\ sûr', ['nested' => ['n' => 1.5, 'yes' => true]]);
    self::assertSame(1, $this->waits()->notice($event, 'aaaaaaaa-0000-4000-8000-000000000001'));
    $this->waits()->notice($event, 'aaaaaaaa-0000-4000-8000-000000000002');
    self::assertSame([], $this->work());

    self::assertEquals($event, WaitingReport::$handed[2] ?? null, 'the event survives its wake');
    self::assertSame(['ask:hello', 'resend:oui'], WaitingReport::$trace);
    $run = $this->waiting()->workflows()->get_by_id($id);
    self::assertTrue($run->is_complete());
    self::assertSame(WorkItemStatus::done, $this->item_status($id, 2));
    self::assertNull($this->waiting()->wait_store()->find($wait->id));
    self::assertSame([], $this->scheduled(), 'its limit went with it');
  }

  #[TestDox('at its limit a run that nobody answered leaves the saga or goes on, as its author said')]
  #[TestWith([true, ['ask:hello', 'resend:as it was']])]
  #[TestWith([false, ['ask:hello']])]
  public function test_the_limit(bool $goes_on, array $trace): void {
    WaitingReport::$limit = $goes_on ? WaitLimit::go_on_after(3600) : WaitLimit::leave_after(3600);
    $id = $this->start('ann');
    $this->work();
    $this->host->advance_clock(3601);

    self::assertSame([], $this->work());

    self::assertSame($trace, WaitingReport::$trace);
    self::assertTrue($this->waiting()->workflows()->get_by_id($id)->is_complete());
    self::assertNull($this->waiting()->wait_store()->open_wait_of($id));
  }

  #[TestDox('a commit that fails while a run parks stores nothing of it, and the next dispatch parks it')]
  public function test_parking_is_all_or_nothing(): void {
    $run = new BehaviourWorkflow(null, 1, 'conformance.report', [new ReportConfig('hello', ['ann'])]);
    $this->waiting()->workflows()->save($run);
    $id = (int) $run->get_id();
    $this->host->fail_next_commit('server has gone away');

    self::assertNotNull(self::thrown(static fn () => (new ContinueReport($id))->send()));

    self::assertNull($this->waiting()->wait_store()->open_wait_of($id));
    self::assertSame([], $this->scheduled());
    self::assertSame(WorkItemStatus::pending, $this->item_status($id, 2));
    (new ContinueReport($id))->send();
    self::assertNotNull($this->waiting()->wait_store()->open_wait_of($id));
    self::assertSame(['ask:hello'], array_values(array_unique(WaitingReport::$trace)));
  }

  #[TestDox('a commit that fails while a wait ends leaves it open, and the retry of the wake ends it')]
  public function test_ending_a_wait_is_all_or_nothing(): void {
    $id = $this->start('ann');
    $this->work();
    $before = $this->waiting()->wait_store()->open_wait_of($id);
    WaitingReport::$answers['ann'] = 'yes';
    $this->waits()->notice(new AnswerGiven('ann'), 'aaaaaaaa-0000-4000-8000-000000000001');
    $claims = $this->claim();
    $this->host->fail_next_commit('server has gone away');

    $error = self::thrown(fn () => $this->waits()->wake($claims[0]->intent));

    self::assertInstanceOf(WakeNotAnswered::class, $error);
    self::assertEquals($before, $this->waiting()->wait_store()->open_wait_of($id));
    self::assertSame(WorkItemStatus::waiting, $this->item_status($id, 2));
    self::assertSame(['ask:hello'], WaitingReport::$trace);
    $this->waits()->wake($claims[0]->intent);
    self::assertSame(['ask:hello', 'resend:yes'], WaitingReport::$trace);
  }

  #[TestDox('a run that stops behind its wait is stored as interrupted, and goes on when its own wake is re-armed, once')]
  public function test_an_interrupted_run(): void {
    $id = $this->start('ann');
    $this->work();
    WaitingReport::$answers['ann'] = 'yes';
    WaitingReport::$breaks = new \RuntimeException('timed out after sending');
    $wait = $this->waiting()->wait_store()->open_wait_of($id);
    $this->waits()->notice(new AnswerGiven('ann'), 'aaaaaaaa-0000-4000-8000-000000000001');

    [$error] = $this->work();

    self::assertInstanceOf(RunInterrupted::class, $error);
    self::assertSame(WaitState::Interrupted, $this->waiting()->wait_store()->find((string) $wait?->id)?->state);
    self::assertNull($this->waiting()->wait_store()->open_wait_of($id));
    self::assertSame([0, 3], [$this->waiting()->workflows()->get_by_id($id)->get_current_idx(), $this->waiting()->workflows()->get_by_id($id)->get_current_phase()]);

    [$wake] = array_values($this->for_operator);
    self::assertInstanceOf(RunInterrupted::class, self::thrown(fn () => $this->waits()->wake($wake)));
    self::assertSame(['ask:hello', 'resend:yes'], WaitingReport::$trace, 'a wake that comes back by itself does nothing');
    WorkflowWaits::rearm($this->waiting()->wait_store(), $wake->key);
    self::assertSame(WaitState::Rearmed, $this->waiting()->wait_store()->find((string) $wait?->id)?->state);
    $this->waits()->wake($wake);
    self::assertSame(['ask:hello', 'resend:yes', 'resend:yes'], WaitingReport::$trace);
    self::assertTrue($this->waiting()->workflows()->get_by_id($id)->is_complete());
    self::assertNull($this->waiting()->wait_store()->find((string) $wait?->id));
  }

  #[TestDox('a wait is found by its event class and key, exactly; a run has one open wait; one wake ends it')]
  public function test_the_store(): void {
    $store = $this->waiting()->wait_store();
    $ann = $this->start('ann');
    $this->start('Ann');
    $found = static fn (array $classes, ?string $key): array => array_map(static fn ($w) => $w->workflow_id, $store->awaiting($classes, $key));

    self::assertCount(2, $found([AnswerGiven::class], 'ann'), 'each also waits for "everyone", which has no key');
    self::assertContains($ann, $found([AnswerGiven::class], 'ann'));
    self::assertTrue($this->waits()->is_awaited(AnswerGiven::class, 'ann'));
    self::assertSame([], $found([ContinueReport::class], 'ann'));
    self::assertSame([], $found(['Some\Other\Event', 'Another'], null));
    self::assertSame(1, $this->waits()->notice(new AnswerGiven('ann'), 'aaaaaaaa-0000-4000-8000-000000000001'), 'a key in another case is another key');
    self::assertSame(2, $this->waits()->notice(new AnswerGiven('everyone'), 'aaaaaaaa-0000-4000-8000-000000000002'));

    $wait = $store->open_wait_of($ann);
    self::assertNotNull($wait);
    $second = new ($wait::class)(str_repeat('b', 32), $ann, $wait->handler, 0, 2, $wait->on, false, null, $wait->opened_at);
    self::assertNotNull(self::thrown(fn () => $this->host->boundary()->run(static fn () => $store->open($second))));
    self::assertEquals($wait, $store->open_wait_of($ann));

    self::assertTrue($store->settle($wait->id, 'wake-1'));
    self::assertFalse($store->settle($wait->id, 'wake-2'));
    self::assertSame([WaitState::Settled, 'wake-1'], [$store->find($wait->id)?->state, $store->find($wait->id)?->settled_by]);
    self::assertTrue($store->move($wait->id, WaitState::Settled, WaitState::Interrupted));
    self::assertFalse($store->move($wait->id, WaitState::Settled, WaitState::Interrupted), 'one caller moves it');
    self::assertSame([WaitState::Interrupted, 'wake-1'], [$store->find($wait->id)?->state, $store->find($wait->id)?->settled_by]);
    self::assertSame([], array_values(array_intersect([$ann], $found([AnswerGiven::class], 'ann'))), 'a finished wait is not awaiting');
    $this->host->boundary()->run(static fn () => $store->open($second));
    $store->forget_finished($ann);
    self::assertNull($store->find($wait->id));
    self::assertNotNull($store->find($second->id), 'the open one stays');
  }

  // ── the worker ───────────────────────────────────────────────────────────

  private function start(string $who): int {
    $run = new BehaviourWorkflow(null, 1, 'conformance.report', [new ReportConfig('hello', [$who])]);
    $this->waiting()->workflows()->save($run);
    Correlation::within(new TraceContext('story-1'), static fn () => (new ContinueReport((int) $run->get_id()))->send());
    return (int) $run->get_id();
  }

  private function waits(): WorkflowWaits {
    return new WorkflowWaits('conformance', $this->waiting()->wait_store(), $this->scheduler()->wakeups(), $this->host->boundary(), $this->host->clock());
  }

  /** @return list<\TangibleDDD\Runtime\Scheduling\ClaimedWakeup> */
  private function claim(): array {
    return $this->scheduler()->wakeups()->claim_due($this->host->clock()->now(), 50, 60);
  }

  /** @return list<\Throwable> what the due wakes threw */
  private function work(): array {
    $errors = [];
    foreach ($this->claim() as $claim) {
      try {
        $this->waits()->wake($claim->intent);
        $this->scheduler()->wakeups()->complete($claim);
      } catch (RunInterrupted $e) {
        $errors[] = $e;
        $this->for_operator[$claim->intent->key] = $claim->intent;
        $this->scheduler()->wakeups()->complete($claim);
      }
    }
    return $errors;
  }

  /** @return list<string> pending wakes without their wait's id, sorted */
  private function scheduled(): array {
    $keys = array_map(static fn (WakeupIntent $i) => (string) preg_replace('/^wait:[0-9a-f]{32}:/', '', $i->key), $this->scheduler()->live_intents());
    sort($keys);
    return $keys;
  }

  private function item_status(int $id, int $phase): ?WorkItemStatus {
    return $this->waiting()->work_items()->find_by_unique($id, 0, $phase, 'report')?->status;
  }

  private function waiting(): WorkflowWaitHost {
    if (!$this->host instanceof WorkflowWaitHost) {
      self::markTestSkipped('This host does not keep workflow waits');
    }
    return $this->host;
  }

  private function scheduler(): ProcessHost {
    assert($this->host instanceof ProcessHost);
    return $this->host;
  }
}
