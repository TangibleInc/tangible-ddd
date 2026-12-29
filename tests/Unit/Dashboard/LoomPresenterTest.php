<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Unit\Dashboard;

use PHPUnit\Framework\TestCase;
use TangibleDDD\WordPress\Admin\Dashboard\Query\LoomPresenter;

/**
 * The Loom: a run as segments (its behaviours, each with a cell per item and
 * phase) and brackets (its passes over those cells). Cells come from the work
 * items, brackets from the recorded passes; neither is guessed from the other.
 */
final class LoomPresenterTest extends TestCase {

  public function test_a_pass_can_span_two_behaviours_and_the_next_one_takes_the_rest(): void {
    $loom = (new LoomPresenter())->present([
      'behaviour_configs' => [
        ['type' => 'validate_evidence', 'batch' => ['a', 'b']],
        ['type' => 'submit_earnings', 'batch' => ['x', 'y', 'z']],
      ],
      'items' => [
        self::item(0, 'a'), self::item(0, 'b'),
        self::item(1, 'x'), self::item(1, 'y'), self::item(1, 'z'),
      ],
    ], [
      self::pass('cmd-1', self::step(0, 1, 'completed', ['a' => 'done', 'b' => 'done']), self::step(1, 1, 'batched', ['x' => 'done', 'y' => 'done'])),
      self::pass('cmd-2', self::step(1, 1, 'completed', ['z' => 'done'])),
    ]);

    self::assertSame(['validate evidence', 'submit earnings'], array_column($loom['segments'], 'label'));
    self::assertSame([2, 3], array_column($loom['segments'], 'done'));
    self::assertSame(['x', 'y', 'z'], array_column($loom['segments'][1]['items'], 'key'));
    self::assertSame([
      [
        'pass' => 1, 'command_id' => 'cmd-1',
        'from' => ['seg' => 0, 'cell' => 0], 'to' => ['seg' => 1, 'cell' => 1],
        'keys' => ['a', 'b', 'x', 'y'], 'spans' => [['seg' => 0, 'count' => 2], ['seg' => 1, 'count' => 2]],
        'errors' => 0, 'cut' => true, 'waiting' => false,
      ],
      [
        'pass' => 2, 'command_id' => 'cmd-2',
        'from' => ['seg' => 1, 'cell' => 2], 'to' => ['seg' => 1, 'cell' => 2],
        'keys' => ['z'], 'spans' => [['seg' => 1, 'count' => 1]],
        'errors' => 0, 'cut' => false, 'waiting' => false,
      ],
    ], $loom['brackets']);
  }

  /** The phases of a saga work on the same item key, so the key alone does not say which cell. */
  public function test_each_phase_of_a_saga_has_its_own_cell(): void {
    $loom = (new LoomPresenter())->present([
      'behaviour_configs' => [['type' => 'correction']],
      'items' => [self::item(0, '42', phase: 1), self::item(0, '42', phase: 2), self::item(0, '42', phase: 3)],
    ], [
      self::pass('starts', self::step(0, 1, 'completed', [42 => 'done']), self::step(0, 2, 'waiting', [42 => 'waiting'])),
      self::pass('wakes', self::step(0, 2, 'completed', [42 => 'done']), self::step(0, 3, 'completed', [42 => 'done'])),
    ]);

    self::assertSame([1, 2, 3], array_column($loom['segments'][0]['items'], 'phase'));
    self::assertSame([[0, 1], [1, 2]], array_map(static fn (array $b) => [$b['from']['cell'], $b['to']['cell']], $loom['brackets']));
    self::assertSame([true, false], array_column($loom['brackets'], 'waiting'));
    self::assertSame(['42', '42'], $loom['brackets'][0]['keys']);
  }

  public function test_what_failed_in_a_pass_is_counted_there_even_when_a_later_one_put_it_right(): void {
    $loom = (new LoomPresenter())->present([
      'behaviour_configs' => [['type' => 'notify', 'batch' => ['m', 'n']]],
      'items' => [self::item(0, 'm'), self::item(0, 'n', attempts: 2)],
    ], [
      self::pass('cmd-1', self::step(0, 1, 'failed', ['m' => 'done', 'n' => 'failed'])),
      self::pass('cmd-2', self::step(0, 1, 'completed', ['n' => 'done'])),
    ]);

    self::assertSame([1, 0], array_column($loom['brackets'], 'errors'));
    self::assertSame([0, 2], [$loom['segments'][0]['failed'], $loom['segments'][0]['items'][1]['attempts']]);
  }

  /** The step threw, so no item is marked failed; the pass did not go well all the same. */
  public function test_a_step_that_failed_as_a_whole_counts_as_one_error(): void {
    $loom = (new LoomPresenter())->present(
      ['behaviour_configs' => [['type' => 'notify']], 'items' => [self::item(0, 'm'), self::item(0, 'n', 'pending')]],
      [self::pass('cmd-1', self::step(0, 1, 'failed', ['m' => 'done']))],
    );

    self::assertSame(1, $loom['brackets'][0]['errors']);
  }

  /** One pass can take several chunks: the failure is in the first, and the last one closes the step. */
  public function test_a_step_that_took_several_chunks_is_judged_by_how_it_ended(): void {
    $workflow = ['behaviour_configs' => [['type' => 'notify']], 'items' => [self::item(0, 'm', 'failed'), self::item(0, 'n')]];

    [$failed] = (new LoomPresenter())->present($workflow, [
      self::pass('cmd-1', self::step(0, 1, 'batched', ['m' => 'failed']), self::step(0, 1, 'failed', ['n' => 'done'])),
    ])['brackets'];
    [$stopped] = (new LoomPresenter())->present($workflow, [
      self::pass('cmd-1', self::step(0, 1, 'batched', ['m' => 'done']), self::step(0, 1, 'batched', ['n' => 'done'])),
    ])['brackets'];

    self::assertSame([1, false], [$failed['errors'], $failed['cut']], 'one item failed, and nothing was left to do');
    self::assertSame([0, true], [$stopped['errors'], $stopped['cut']]);
  }

  /** A partial failure moves the failed item to a child run, and its cell with it. */
  public function test_an_item_that_moved_to_a_fork_is_still_named_by_its_pass(): void {
    $loom = (new LoomPresenter())->present(
      ['behaviour_configs' => [['type' => 'notify']], 'items' => [self::item(0, 'm')]],
      [self::pass('cmd-1', self::step(0, 1, 'forked', ['m' => 'done', 'n' => 'failed']))],
    );

    [$pass] = $loom['brackets'];
    self::assertSame([['m', 'n'], 1], [$pass['keys'], $pass['errors']]);
    self::assertSame([['seg' => 0, 'cell' => 0], ['seg' => 0, 'cell' => 0]], [$pass['from'], $pass['to']]);
  }

  public function test_a_pass_that_ran_no_item_is_listed_without_cells(): void {
    $loom = (new LoomPresenter())->present(
      ['behaviour_configs' => [['type' => 'review']], 'items' => [self::item(0, 'i1')]],
      [self::pass('cmd-1', self::step(0, 1, 'batched', ['i1' => 'done'])), self::pass('cmd-2', self::step(0, 1, 'completed', []))],
    );

    self::assertSame(['cmd-1', 'cmd-2'], array_column($loom['brackets'], 'command_id'));
    self::assertSame([null, null, [], []], array_values(array_intersect_key($loom['brackets'][1], ['from' => 1, 'to' => 1, 'keys' => 1, 'spans' => 1])));
  }

  public function test_a_behaviour_the_run_has_not_reached_shows_the_items_its_config_names(): void {
    $loom = (new LoomPresenter())->present([
      'behaviour_configs' => [
        ['type' => 'validate', 'batch' => ['a']],
        ['type' => 'archive', 'batch' => ['p', 'q', 'r']],
      ],
      'items' => [self::item(0, 'a', 'pending', attempts: 0)],
    ], []);

    self::assertSame([false, true], array_column($loom['segments'], 'ghost'));
    self::assertSame(3, $loom['segments'][1]['total'], 'known from the config');
    self::assertSame('ghost', $loom['segments'][1]['items'][0]['status']);
  }

  /** Before 0.9.7 nothing recorded passes, and audit can be off: cells, no brackets, no guess. */
  public function test_a_run_without_recorded_passes_shows_its_items_only(): void {
    $loom = (new LoomPresenter())->present([
      'behaviour_configs' => [['type' => 'validate']],
      'behaviour_results' => [['type' => 'validate', 'status' => 'completed', 'timestamp' => '2026-07-25T12:00:05+00:00', 'batch_success' => ['a'], 'history' => []]],
      'items' => [self::item(0, 'a')],
    ], []);

    self::assertSame([1, []], [$loom['segments'][0]['done'], $loom['brackets']]);
  }

  private static function item(int $idx, string $key, string $status = 'done', int $phase = 1, int $attempts = 1): array {
    return ['behaviour_idx' => $idx, 'phase' => $phase, 'item_key' => $key, 'status' => $status, 'attempts' => $attempts];
  }

  private static function step(int $idx, int $phase, string $status, array $items): array {
    return ['behaviour_idx' => $idx, 'phase' => $phase, 'status' => $status, 'items' => $items];
  }

  private static function pass(string $command_id, array ...$steps): array {
    return ['command_id' => $command_id, 'steps' => $steps];
  }
}
