<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Admin\Dashboard\Query;

use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\WordPress\Admin\Dashboard\Database;

/** The passes the audit recorded for a consumer's workflow runs. */
final class WorkflowPassReader {

  public function __construct(
    private readonly IDDDConfig $config,
    private readonly Database $db,
  ) {}

  /**
   * @param list<int> $workflow_ids
   * @return array<int, list<array{command_id: string, steps: list<array{behaviour_idx: int, phase: int, status: string, items: array<array-key, string>}>}>> workflow id => its passes, oldest first
   */
  public function of(array $workflow_ids): array {
    $table = $this->config->table('behaviour_workflow_passes');
    if( $workflow_ids === [] || !$this->db->tableExists($table) ) {
      return [];
    }
    $rows = $this->db->results($this->db->prepare(
      "SELECT workflow_id,command_id,steps FROM `{$table}` "
      . 'WHERE workflow_id IN (' . implode(',', array_fill(0, count($workflow_ids), '%d')) . ') ORDER BY id',
      $workflow_ids,
    ));

    $passes = [];
    foreach( $rows as $row ) {
      $steps = json_decode((string) $row['steps'], true);
      if( is_array($steps) ) {
        $passes[(int) $row['workflow_id']][] = ['command_id' => (string) $row['command_id'], 'steps' => $steps];
      }
    }
    return $passes;
  }
}
