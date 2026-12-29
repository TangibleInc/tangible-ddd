<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Admin\Dashboard\Query;

/**
 * The Loom: a workflow run as SEGMENTS (each behaviour, with a cell per item
 * and phase) and BRACKETS (each pass, over the cells it worked on).
 *
 *  - Cells are the work items as they are now (status, attempts). A behaviour
 *    the run has not reached has ghost cells when its config names its batch.
 *  - Brackets are the passes the audit recorded (WorkflowPassReader), in the
 *    order they ended. A run without any, because it is older than 0.9.7 or
 *    because audit was off, has none: they are never inferred.
 */
final class LoomPresenter {

  /**
   * @param array<string, mixed> $workflow decoded behaviour_configs, and items rows
   * @param list<array{command_id: string, steps: list<array{behaviour_idx: int, phase: int, status: string, items: array<array-key, string>}>}> $passes oldest first
   * @return array{segments: list<array<string, mixed>>, brackets: list<array<string, mixed>>}
   */
  public function present(array $workflow, array $passes): array {
    $segments = $this->segments($workflow);
    $cells = $this->cell_index($segments);

    return [
      'segments' => $segments,
      'brackets' => array_map(
        fn(int $i): array => ['pass' => $i + 1, 'command_id' => $passes[$i]['command_id']] + $this->bracket($passes[$i]['steps'], $cells),
        array_keys($passes),
      ),
    ];
  }

  /**
   * @param list<array{behaviour_idx: int, phase: int, status: string, items: array<array-key, string>}> $steps
   * @param array<int, array<int, array<array-key, int>>> $cells
   * @return array<string, mixed>
   */
  private function bracket(array $steps, array $cells): array {
    $keys = $reached = $counts = [];
    $errors = 0;
    foreach( $steps as $step ) {
      $seg = $step['behaviour_idx'];
      foreach( $step['items'] as $key => $status ) {
        $keys[] = (string) $key;
        // An item that has moved to a fork since has no cell here any more.
        if( isset($cells[$seg][$step['phase']][$key]) ) {
          $reached[] = ['seg' => $seg, 'cell' => $cells[$seg][$step['phase']][$key]];
          $counts[$seg] = ($counts[$seg] ?? 0) + 1;
        }
      }
      // A step can fail as a whole, by an exception, with no item to blame.
      $errors += count(array_keys($step['items'], 'failed', true)) ?: (int) ($step['status'] === 'failed');
    }
    usort($reached, static fn(array $a, array $b): int => [$a['seg'], $a['cell']] <=> [$b['seg'], $b['cell']]);

    return [
      'from' => $reached[0] ?? null,
      'to' => $reached === [] ? null : $reached[array_key_last($reached)],
      'keys' => $keys,
      'spans' => array_map(static fn(int $seg): array => ['seg' => $seg, 'count' => $counts[$seg]], array_keys($counts)),
      'errors' => $errors,
      'cut' => in_array('batched', array_column($steps, 'status'), true),
      'waiting' => ($steps[array_key_last($steps)]['status'] ?? null) === 'waiting',
    ];
  }

  /** @return list<array<string, mixed>> */
  private function segments(array $workflow): array {
    $items_by_segment = [];
    foreach( ($workflow['items'] ?? []) as $item ) {
      $items_by_segment[(int) $item['behaviour_idx']][] = [
        'key' => (string) $item['item_key'],
        'phase' => (int) ($item['phase'] ?? 1),
        'status' => (string) $item['status'],
        'attempts' => (int) $item['attempts'],
      ];
    }

    $segments = [];
    foreach( ($workflow['behaviour_configs'] ?? []) as $idx => $config ) {
      $items = $items_by_segment[$idx] ?? [];
      $ghost = $items === [];
      if( $ghost ) {
        // Known before the run gets there only when the config carries its batch.
        foreach( (array) ($config['batch'] ?? []) as $key ) {
          $items[] = ['key' => (string) $key, 'phase' => 1, 'status' => 'ghost', 'attempts' => 0];
        }
      }

      $counts = ['done' => 0, 'failed' => 0, 'waiting' => 0, 'pending' => 0];
      foreach( $items as $item ) {
        $bucket = match( $item['status'] ) {
          'done', 'skipped' => 'done',
          'failed' => 'failed',
          'waiting' => 'waiting',
          default => 'pending',
        };
        $counts[$bucket]++;
      }

      $segments[] = [
        'idx' => $idx,
        'type' => (string) ($config['type'] ?? ''),
        'label' => str_replace('_', ' ', (string) ($config['type'] ?? '')),
        'ghost' => $ghost,
        'total' => count($items),
        'items' => $items,
      ] + $counts;
    }

    return $segments;
  }

  /** @return array<int, array<int, array<array-key, int>>> segment => phase => item key => cell position */
  private function cell_index(array $segments): array {
    $index = [];
    foreach( $segments as $segment ) {
      foreach( $segment['items'] as $position => $item ) {
        $index[$segment['idx']][$item['phase']][$item['key']] = $position;
      }
    }
    return $index;
  }
}
