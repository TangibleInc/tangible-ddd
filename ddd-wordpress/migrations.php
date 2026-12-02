<?php

namespace TangibleDDD\WordPress;

use TangibleDDD\Infra\IDDDConfig;

/**
 * Schema migrations — hybrid auto-heal (Option D).
 *
 * Two mechanisms, version-gated so they run at most ONCE per increment
 * (no per-request dbDelta churn):
 *
 *   1. dbDelta(install_tables) — creates fresh tables and heals ADDITIVE
 *      changes (new columns / indexes) automatically from the canonical
 *      schema in tables.php.
 *   2. Explicit migrations — deterministic ALTERs for what dbDelta can't or
 *      shouldn't guess: renames, type narrowing, data backfills. Keyed by
 *      schema version, run in order. Additive adds here are guarded so they
 *      are idempotent and safe alongside dbDelta.
 *
 * Trigger: admin_init, per consumer config (see register_migration_hooks).
 * This is robust to non-WP-updater deploys (tar+scp) where
 * upgrader_process_complete never fires.
 *
 * Per-prefix: the schema SHAPE + DDD_SCHEMA_VERSION are framework-owned (one
 * constant); the INSTALLED version is stored per prefix, so each consumer
 * (cred / datastream / lms) heals independently on its next admin_init.
 */

/**
 * Current framework schema version. Bump when the canonical schema changes.
 *  - 1: original 6 tables
 *  - 2: command_audit gains causation_id + causation_type (+ idx_causation)
 *  - 3: behaviour_workflows gains correlation_id (+ idx_correlation)
 *  - 4: long_processes gains await_mechanism
 *  - 7: behaviour_workflows_meta side table; JSON meta column write-dead,
 *       existing values pivoted into rows
 *  - 8: command_audit gains intents
 *  - 9: no table change; the schema version and outbox pause options become
 *       autoloaded, so the version gate costs no query per request
 */
const DDD_SCHEMA_VERSION = 9;

/**
 * Per-prefix option holding the installed schema version.
 */
function ddd_schema_version_key(IDDDConfig $config): string {
  return $config->prefix() . '_ddd_schema_version';
}

/**
 * Whether this consumer's installed schema has reached $version.
 *
 * The framework's feature gates (outbox, processes, command audit, audit
 * intents) ask this instead of probing tables: the migration creates every
 * framework table together and records the version only after it has run,
 * so the version says everything a probe would. The option is autoloaded
 * (schema v9), so this is a lookup in memory, not a query. Not cached here:
 * get_option() already caches, and a long-lived worker must see a migration
 * that its own init ran.
 */
function ddd_schema_at_least(IDDDConfig $config, int $version): bool {
  return (int) get_option(ddd_schema_version_key($config), 0) >= $version;
}

/**
 * PURE: the schema versions to apply, in order, for (installed, current].
 *
 * @return int[]
 */
function ddd_pending_migrations(int $installed, int $current): array {
  $pending = [];
  for ($v = $installed + 1; $v <= $current; $v++) {
    $pending[] = $v;
  }
  return $pending;
}

/**
 * Explicit, deterministic migrations keyed by schema version.
 *
 * Each is callable(IDDDConfig $config): void. Use the guarded helpers so the
 * migration is idempotent (safe if dbDelta already applied an additive change,
 * or if it runs twice).
 *
 * @return array<int, callable>
 */
function ddd_explicit_migrations(): array {
  return [
    // v2 — causation edge on command_audit. Additive, so dbDelta also covers
    // it; pinned here as the deterministic guarantee while dbDelta idempotency
    // is being verified. Safe to drop once dbDelta is confirmed on this schema.
    2 => static function (IDDDConfig $config): void {
      $table = $config->table('command_audit');
      ddd_add_column_if_missing($table, 'causation_id', 'VARCHAR(64) NULL', 'source_id');
      ddd_add_column_if_missing($table, 'causation_type', 'VARCHAR(32) NULL', 'causation_id');
      ddd_add_index_if_missing($table, 'idx_causation', '`causation_id`');
    },

    // v3 — correlation_id on behaviour_workflows. Additive; dbDelta covers
    // fresh installs; explicit entry guarantees the column for existing consumers.
    3 => static function (IDDDConfig $config): void {
      $table = $config->table('behaviour_workflows');
      ddd_add_column_if_missing($table, 'correlation_id', 'CHAR(36) NULL', 'is_failed');
      ddd_add_index_if_missing($table, 'idx_correlation', '`correlation_id`');
    },

    // v4 — await_mechanism on long_processes. Additive; dbDelta covers fresh
    // installs; explicit entry guarantees the column for consumers already at
    // v3, whose fast-path in ddd_maybe_migrate() would otherwise never
    // re-run dbDelta and leave ProcessRepository writing to a missing column.
    4 => static function (IDDDConfig $config): void {
      $table = $config->table('long_processes');
      ddd_add_column_if_missing($table, 'await_mechanism', 'JSON NULL', 'match_criteria');
    },

    // v6 — the touches table (0.5.0). A NEW table, so dbDelta covers both
    // fresh installs and existing consumers; the explicit entry guarantees
    // it for consumers already at v5 whose fast-path would otherwise skip
    // dbDelta. (v5 had no explicit entry — schema columns only.)
    6 => static function (IDDDConfig $config): void {
      if (!function_exists('dbDelta')) {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
      }
      install_touches_table($config);
    },

    // v7 — behaviour_workflows_meta side table + backfill. The JSON `meta`
    // column on behaviour_workflows goes write-dead: existing values are
    // pivoted into rows here, the repository writes rows from now on. The
    // column itself stays (never destructive in a migration); hydration
    // falls back to it only for rows with no meta rows at all.
    7 => static function (IDDDConfig $config): void {
      global $wpdb;

      if (!function_exists('dbDelta')) {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
      }
      install_behaviour_workflow_meta_table($config);

      $wf_table = $config->table('behaviour_workflows');
      $meta_table = $config->table('behaviour_workflows_meta');

      // Idempotent: only rows that have JSON meta and no side-table rows yet.
      $rows = $wpdb->get_results(
        "SELECT w.id, w.meta FROM `{$wf_table}` w
         WHERE w.meta IS NOT NULL AND w.meta <> '' AND w.meta <> 'null'
           AND NOT EXISTS (SELECT 1 FROM `{$meta_table}` m WHERE m.id = w.id)"
      );

      foreach ($rows ?: [] as $row) {
        $meta = json_decode((string) $row->meta, true);
        if (!is_array($meta)) {
          continue;
        }
        foreach ($meta as $key => $value) {
          $wpdb->insert($meta_table, [
            'id' => (int) $row->id,
            'meta_key' => (string) $key,
            'meta_value' => is_scalar($value) || $value === null
              ? (string) $value
              : wp_json_encode($value, JSON_UNESCAPED_SLASHES),
          ]);
        }
      }
    },

    // v8 — intents on command_audit: the decisions an act made about the
    // commands it captured. Additive; dbDelta covers fresh installs, the
    // explicit entry guarantees the column for consumers already at v7.
    8 => static function (IDDDConfig $config): void {
      ddd_add_column_if_missing($config->table('command_audit'), 'intents', 'JSON NULL', 'environment');
    },

    // v9 — no table change. Options written with autoload off keep it off
    // until something sets it explicitly; update_option() only touches the
    // flag when the value changes. The version option flips when
    // ddd_maybe_migrate() writes 9 over 8; the pause option is flipped here
    // (a no-op if it was never written).
    9 => static function (IDDDConfig $config): void {
      wp_set_option_autoload($config->option('outbox_pauses'), true);
    },
  ];
}

/**
 * Whether $table has $column, read from information_schema. Uncached.
 */
function ddd_column_exists(string $table, string $column): bool {
  global $wpdb;

  return (int) $wpdb->get_var($wpdb->prepare(
    'SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
    $table,
    $column
  )) > 0;
}

/**
 * Add a column only if it is absent. Idempotent.
 */
function ddd_add_column_if_missing(string $table, string $column, string $definition, ?string $after = null): void {
  global $wpdb;

  if( ddd_column_exists($table, $column) ) {
    return;
  }

  $after_sql = $after ? " AFTER `{$after}`" : '';
  // Identifiers are framework-owned constants, not user input.
  $wpdb->query("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}{$after_sql}");
}

/**
 * Add an index only if it is absent. Idempotent.
 */
function ddd_add_index_if_missing(string $table, string $index, string $columns): void {
  global $wpdb;

  $exists = (int) $wpdb->get_var($wpdb->prepare(
    'SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = %s',
    $table,
    $index
  ));

  if ($exists > 0) {
    return;
  }

  $wpdb->query("ALTER TABLE `{$table}` ADD KEY `{$index}` ({$columns})");
}

/**
 * Run pending migrations for one consumer, if any. Version-gated: bails fast
 * when already current, so it is cheap on every init.
 *
 * The version is trusted: tables are not probed. A site whose tables were
 * lost while its options survived (a partial restore or site copy) recovers
 * by deleting the version option, which re-runs the whole migration on the
 * next request; every step is idempotent.
 */
function ddd_maybe_migrate(IDDDConfig $config): void {
  $key = ddd_schema_version_key($config);
  $installed = (int) get_option($key, 0);

  if( $installed >= DDD_SCHEMA_VERSION ) {
    return;
  }

  if (!function_exists('dbDelta')) {
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
  }

  // 1. dbDelta: create fresh + heal additive changes from the canonical schema.
  install_tables($config);

  // 2. explicit migrations for the hard cases, in version order.
  $migrations = ddd_explicit_migrations();
  foreach (ddd_pending_migrations($installed, DDD_SCHEMA_VERSION) as $version) {
    if (isset($migrations[$version])) {
      $migrations[$version]($config);
    }
  }

  update_option($key, DDD_SCHEMA_VERSION, true);
}

/**
 * Register the per-consumer migration trigger. Called from register_hooks().
 *
 * Hooked on BOTH admin_init and init: admin_init alone never fires under
 * WP-CLI or on activation-less installs (boot() has no activation hook), so
 * fresh consumers would never get their tables. The up-to-date fast path in
 * ddd_maybe_migrate() reads one autoloaded option, so the init tick costs no
 * query.
 */
function register_migration_hooks(IDDDConfig $config): void {
  $trigger = static function () use ($config) {
    ddd_maybe_migrate($config);
  };
  add_action('init', $trigger, 3);
  add_action('admin_init', $trigger);
}
