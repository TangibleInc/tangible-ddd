<?php

namespace TangibleDDD\WordPress;

use TangibleDDD\Infra\IDDDConfig;

/**
 * Whether command auditing is enabled: the audit table is installed. Read
 * from the schema version, not probed: see ddd_schema_at_least().
 */
function command_audit_enabled(IDDDConfig $config): bool {
  return ddd_schema_at_least($config, 1);
}

/**
 * Whether command_audit has its intents column (schema v8). A consumer that
 * has not migrated yet must keep finalising its audit rows, so the intents
 * write is skipped until the migration has run.
 */
function command_audit_has_intents_column(IDDDConfig $config): bool {
  return ddd_schema_at_least($config, 8);
}

/**
 * Write the initial audit record when command starts.
 */
function command_audit_preflight(IDDDConfig $config, array $data): void {
  global $wpdb;
  $table = $config->table('command_audit');

  $row = [
    'command_id' => (string) ($data['command_id'] ?? ''),
    'correlation_id' => isset($data['correlation_id']) ? (string) $data['correlation_id'] : null,
    'command_name' => (string) ($data['command_name'] ?? ''),
    'status' => 'in_progress',
    'source' => (string) ($data['source'] ?? 'system'),
    'source_id' => (string) ($data['source_id'] ?? ''),
    'causation_id' => isset($data['causation_id']) ? (string) $data['causation_id'] : null,
    'causation_type' => isset($data['causation_type']) ? (string) $data['causation_type'] : null,
    'blog_id' => (int) ($data['blog_id'] ?? (is_multisite() ? get_current_blog_id() : 1)),
    'started_at' => gmdate('Y-m-d H:i:s'),
    'parameters' => wp_json_encode($data['parameters'] ?? null, JSON_UNESCAPED_SLASHES),
    'environment' => wp_json_encode($data['environment'] ?? null, JSON_UNESCAPED_SLASHES),
  ];

  $wpdb->insert($table, $row);
}

/**
 * Complete the audit record when command finishes.
 */
function command_audit_finalise(IDDDConfig $config, array $data): void {
  global $wpdb;
  $table = $config->table('command_audit');

  $row = [
    'status' => (string) ($data['status'] ?? 'success'),
    'ended_at' => gmdate('Y-m-d H:i:s'),
    'duration_ms' => (int) ($data['duration_ms'] ?? 0),
    'peak_memory_bytes' => (int) ($data['peak_memory_bytes'] ?? 0),
    'events' => wp_json_encode($data['events'] ?? null, JSON_UNESCAPED_SLASHES),
    'error' => wp_json_encode($data['error'] ?? null, JSON_UNESCAPED_SLASHES),
  ];
  if( !empty($data['intents']) && command_audit_has_intents_column($config) ) {
    $row['intents'] = wp_json_encode($data['intents'], JSON_UNESCAPED_SLASHES);
  }

  $wpdb->update($table, $row, ['command_id' => (string) $data['command_id']]);
}
