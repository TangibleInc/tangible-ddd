<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Admin\Dashboard\Query;

use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\WordPress\Admin\Dashboard\Database;

final class WorkflowQuery
{
    public function __construct(
        private readonly IDDDConfig $config,
        private readonly Database $db,
    ) {
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function list(array $filters): array
    {
        $workflows = $this->config->table('behaviour_workflows');
        $items = $this->config->table('behaviour_workflow_items');
        $where = ['1=1'];
        $state = $filters['state'] ?? '';
        if ($state === 'failed') {
            $where[] = 'is_failed=1';
        } elseif ($state === 'running') {
            $where[] = 'is_complete=0 AND is_failed=0';
        } elseif ($state === 'complete') {
            $where[] = 'is_complete=1';
        }
        $whereSql = implode(' AND ', $where);
        $perPage = min(max((int) ($filters['per_page'] ?? 20), 1), 100);
        $page = max((int) ($filters['page'] ?? 1), 1);
        $offset = ($page - 1) * $perPage;

        $total = (int) $this->db->value("SELECT COUNT(*) FROM `{$workflows}` WHERE {$whereSql}");
        $available = $this->db->column("SHOW COLUMNS FROM `{$workflows}`");
        $wanted = [
            'id', 'ref_id', 'ref_type', 'root_workflow_id', 'behaviour_configs', 'behaviour_results',
            'current_idx', 'current_phase', 'is_complete', 'is_failed', 'correlation_id', 'meta', 'created_at', 'updated_at',
        ];
        $columns = array_values(array_intersect($wanted, $available));
        $columnSql = implode(',', array_map(static fn (string $column): string => "`{$column}`", $columns));
        // Legacy consumer repositories (cred's datatables writer) left
        // updated_at as the zero-date on every row; a plain updated_at sort
        // therefore collapses. Fall back per row to created_at.
        $hasUpdated = in_array('updated_at', $available, true);
        $hasCreated = in_array('created_at', $available, true);
        if ($hasUpdated && $hasCreated) {
            $order = "COALESCE(NULLIF(updated_at,'0000-00-00 00:00:00'), created_at)";
        } elseif ($hasUpdated || $hasCreated) {
            $order = $hasUpdated ? 'updated_at' : 'created_at';
        } else {
            $order = 'id';
        }
        $rows = $this->db->results($this->db->prepare(
            "SELECT {$columnSql} FROM `{$workflows}` WHERE {$whereSql} "
            . "ORDER BY {$order} DESC LIMIT %d OFFSET %d",
            [$perPage, $offset],
        ));

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $itemsByWorkflow = [];
        $forksByWorkflow = [];
        $metaByWorkflow = [];
        $waitByWorkflow = [];
        if ($ids !== []) {
            $placeholders = implode(',', array_fill(0, count($ids), '%d'));
            $itemRows = $this->db->results($this->db->prepare(
                "SELECT workflow_id,behaviour_idx,phase,item_key,status,attempts FROM `{$items}` "
                . "WHERE workflow_id IN ({$placeholders}) ORDER BY behaviour_idx,phase,id",
                $ids,
            ));
            foreach ($itemRows as $item) {
                $itemsByWorkflow[(int) $item['workflow_id']][] = [
                    'behaviour_idx' => (int) $item['behaviour_idx'],
                    'phase' => (int) $item['phase'],
                    'item_key' => $item['item_key'],
                    'status' => $item['status'],
                    'attempts' => (int) $item['attempts'],
                ];
            }
            $forkRows = $this->db->results($this->db->prepare(
                "SELECT id,root_workflow_id,is_complete,is_failed,current_idx FROM `{$workflows}` "
                . "WHERE root_workflow_id IN ({$placeholders})",
                $ids,
            ));
            foreach ($forkRows as $fork) {
                $forksByWorkflow[(int) $fork['root_workflow_id']][] = [
                    'id' => (int) $fork['id'],
                    'is_complete' => (int) $fork['is_complete'],
                    'is_failed' => (int) $fork['is_failed'],
                    'current_idx' => (int) $fork['current_idx'],
                ];
            }
            // Schema v7: meta lives in the side table; the row's JSON column
            // only serves unbackfilled legacy rows (fallback below).
            $metaTable = $this->config->table('behaviour_workflows_meta');
            if ($this->db->tableExists($metaTable)) {
                $metaRows = $this->db->results($this->db->prepare(
                    "SELECT id,meta_key,meta_value FROM `{$metaTable}` "
                    . "WHERE id IN ({$placeholders}) ORDER BY meta_id",
                    $ids,
                ));
                foreach ($metaRows as $metaRow) {
                    $metaByWorkflow[(int) $metaRow['id']][(string) $metaRow['meta_key']] = $metaRow['meta_value'];
                }
            }
            $waitByWorkflow = $this->waitsOf($ids, $placeholders);
        }

        foreach ($rows as &$row) {
            foreach (['behaviour_configs', 'behaviour_results', 'meta'] as $column) {
                $value = $row[$column] ?? null;
                $row[$column] = ($value !== null && $value !== '') ? json_decode((string) $value, true) : null;
            }
            foreach (['id', 'ref_id', 'current_idx', 'current_phase', 'is_complete', 'is_failed'] as $column) {
                $row[$column] = (int) $row[$column];
            }
            $row['root_workflow_id'] = $row['root_workflow_id'] !== null
                ? (int) $row['root_workflow_id']
                : null;
            if (isset($metaByWorkflow[$row['id']])) {
                $row['meta'] = $metaByWorkflow[$row['id']];
            }
            $row['items'] = $itemsByWorkflow[$row['id']] ?? [];
            $row['forks'] = $forksByWorkflow[$row['id']] ?? [];
            $row['wait'] = $waitByWorkflow[$row['id']] ?? null;
            // The loom, correlation-less: no command windows here, so brackets
            // come back unbound — renumber them by time as EXECUTIONS (the
            // trace view owns real pass binding).
            $loom = (new LoomPresenter())->present([
                'behaviour_configs' => $row['behaviour_configs'] ?? [],
                'behaviour_results' => $row['behaviour_results'] ?? [],
                'items' => $row['items'],
            ], []);
            foreach ($loom['brackets'] as $ordinal => &$bracket) {
                $bracket['pass'] = $ordinal + 1;
            }
            unset($bracket);
            $row['loom'] = $loom;
        }
        unset($row);

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => (int) ceil($total / $perPage),
        ];
    }

    /**
     * The newest wait of each run. Only the names of the awaited events: what
     * an event has to match can be personal data.
     *
     * @param list<int> $ids
     * @return array<int, array{state: string, opened_at: string, due_at: ?string, events: list<string>}>
     */
    private function waitsOf(array $ids, string $placeholders): array
    {
        $waits = $this->config->table('behaviour_workflow_waits');
        $routes = $this->config->table('behaviour_workflow_wait_routes');
        if (! $this->db->tableExists($waits)) {
            return [];
        }
        $rows = $this->db->results($this->db->prepare(
            'SELECT w.workflow_id,w.id,w.state,w.opened_at,w.due_at,r.event_class '
            . "FROM `{$waits}` w LEFT JOIN `{$routes}` r ON r.wait_id=w.id "
            . "WHERE w.workflow_id IN ({$placeholders}) "
            . "ORDER BY w.opened_at,w.state='open',w.id,r.event_class",
            $ids,
        ));
        $newest = [];
        foreach ($rows as $row) {
            $run = (int) $row['workflow_id'];
            if (($newest[$run]['id'] ?? null) !== $row['id']) {
                $newest[$run] = [
                    'id' => $row['id'],
                    'state' => (string) $row['state'],
                    'opened_at' => (string) $row['opened_at'],
                    'due_at' => $row['due_at'],
                    'events' => [],
                ];
            }
            // One class can be awaited under several keys.
            if ($row['event_class'] !== null && ! in_array($row['event_class'], $newest[$run]['events'], true)) {
                $newest[$run]['events'][] = (string) $row['event_class'];
            }
        }

        return array_map(static function (array $wait): array {
            unset($wait['id']);

            return $wait;
        }, $newest);
    }
}
