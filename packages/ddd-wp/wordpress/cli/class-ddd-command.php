<?php

namespace TangibleDDD\WordPress\CLI;

use WP_CLI;
use WP_CLI\Utils;

/**
 * Scaffolds DDD framework files for a consumer plugin.
 *
 * ## EXAMPLES
 *
 *     # Initialize DDD in current directory
 *     wp ddd init --prefix=my_plugin --namespace=MyPlugin
 *
 *     # Initialize in a specific directory
 *     wp ddd init --prefix=acme_orders --namespace=Acme\\Orders --plugin-path=/path/to/plugin
 */
class DDD_Command {

  /**
   * Initialize DDD framework scaffolding for a plugin.
   *
   * ## OPTIONS
   *
   * --prefix=<prefix>
   * : Plugin prefix for database tables, hooks, and options (e.g., 'tgbl_cred').
   *
   * [--namespace=<namespace>]
   * : PHP namespace for generated classes (e.g., 'MyPlugin' or 'Acme\\Orders').
   * Defaults to PascalCase of prefix.
   *
   * [--plugin-path=<path>]
   * : Path to the plugin directory. Defaults to current directory.
   *
   * [--version-const=<name>]
   * : Name of the PHP constant holding the plugin version. Used in the
   * post-scaffold "wiring snippet" that you paste into your main plugin file.
   * Defaults to '{PREFIX_UPPER}_VERSION' (e.g. 'TGBL_CRED_VERSION').
   *
   * [--force]
   * : Overwrite existing files without prompting.
   *
   * ## EXAMPLES
   *
   *     wp ddd init --prefix=my_plugin --namespace=MyPlugin
   *     wp ddd init --prefix=acme_orders --namespace=Acme\\Orders --plugin-path=./plugins/acme-orders
   *
   * @when before_wp_load
   */
  public function init( $args, $assoc_args ) {
    $this->run_init( $args, $assoc_args );
  }

  /**
   * Announce an integration event — the human cold-start door.
   *
   * The ctor-as-schema codec makes every integration event JSON-constructible:
   * the payload keys are the constructor parameter names. The event is
   * published on its owning consumer's bus, so it rides the outbox exactly
   * like an organic fact — durable, journey-stamped, and indistinguishable
   * to whatever reacts (listeners, #[StartsOn] ignitions, #[Awaits] resumes).
   *
   * You never cold-start a process from here; you announce the fact that
   * ignites it.
   *
   * ## OPTIONS
   *
   * <event>
   * : Fully-qualified integration event class name.
   *
   * --payload=<json>
   * : JSON object whose keys are the event's constructor parameter names.
   *
   * ## EXAMPLES
   *
   *     wp ddd announce 'Tangible\Cred\Domain\Events\Completion\DeadlineCompletionStarted' \
   *       --payload='{"user_id":3,"course_ids":[22,23],"deadline_hours":72,"reason":"manual"}'
   */
  public function announce( $args, $assoc_args ) {
    [ $event_class ] = $args;
    $event_class = ltrim( (string) $event_class, '\\' );

    if ( ! class_exists( $event_class ) ) {
      \WP_CLI::error( "Class not found: $event_class" );
    }
    if ( ! is_a( $event_class, \TangibleDDD\Domain\Events\IIntegrationEvent::class, true ) ) {
      \WP_CLI::error( "$event_class is not an integration event." );
    }

    $payload = json_decode( (string) ( $assoc_args['payload'] ?? '' ), true );
    if ( ! is_array( $payload ) ) {
      \WP_CLI::error( '--payload must be a JSON object (keys = constructor parameter names).' );
    }

    $event = $event_class::from_payload( $payload );

    // Find the owning consumer: its config prefixes the event's wire action.
    $action = $event_class::integration_action();
    $owner = null;
    foreach ( \TangibleDDD\WordPress\consumers() as $prefix => $handle ) {
      if ( str_starts_with( $action, $prefix . '_' ) ) {
        $owner = $handle;
        break;
      }
    }
    if ( $owner === null ) {
      \WP_CLI::error( "No registered consumer owns '$action' — is the plugin boot()ed?" );
    }

    $bus = $owner->container()->get( \TangibleDDD\Application\Events\IIntegrationEventBus::class );
    $bus->publish( $event );

    \WP_CLI::success( sprintf(
      "Announced %s on '%s' (consumer %s) — riding the outbox; reactions fire at drain.",
      $event_class,
      $action,
      $owner->prefix()
    ) );
  }

  /**
   * Run one relay tick now: the outbox relay batch, wakeup re-projection
   * and the stranded scan (WpRelayTick), for each consumer or one.
   *
   * There is no daemon: `--once` is required. A host that wants a loop
   * runs this from cron or its own supervisor.
   *
   * ## OPTIONS
   *
   * --once
   * : Run exactly one tick and exit.
   *
   * [--consumer=<prefix>]
   * : Only this consumer.
   *
   * ## EXAMPLES
   *
   *     wp ddd relay --once
   *     wp ddd relay --once --consumer=tgbl_cred
   */
  public function relay( $args, $assoc_args ) {
    if ( ! Utils\get_flag_value( $assoc_args, 'once', false ) ) {
      \WP_CLI::error( 'wp ddd relay runs one tick per call: pass --once (there is no daemon mode).' );
    }

    $failed = false;
    foreach ( $this->selected_consumers( $assoc_args ) as $handle ) {
      $report = \TangibleDDD\WordPress\Adapter\WpRelayTick::for( $handle->config(), $handle->container() )->run();
      \WP_CLI::log( $report->summary() );
      $failed = $failed || ! $report->ok();
    }

    $failed ? \WP_CLI::error( 'relay tick finished with errors (see above).' ) : \WP_CLI::success( 'relay tick done.' );
  }

  /**
   * The operator view: every retry layer (relay, delivery, wakeup,
   * process, workflow, effect) with attempts against budget and the
   * applicable repairs. Each repair is a flag that takes the key of its row.
   *
   * ## OPTIONS
   *
   * [--consumer=<prefix>]
   * : Only this consumer.
   *
   * [--layer=<layer>]
   * : One layer.
   * ---
   * options:
   *   - relay
   *   - delivery
   *   - wakeup
   *   - process
   *   - workflow
   *   - effect
   * ---
   *
   * [--limit=<n>]
   * : Rows per consumer.
   * ---
   * default: 100
   * ---
   *
   * [--format=<format>]
   * : Output format.
   * ---
   * default: table
   * options:
   *   - table
   *   - json
   *   - csv
   * ---
   *
   * [--retry=<event-id>]
   * : Repair: relay the outbox row of this event now, with its attempts
   *   reset. Refused while a worker holds it. Needs --consumer.
   *
   * [--replay=<dead-letter>]
   * : Repair: put this dead letter (its number, or the key as listed) back in
   *   the outbox under its original event id. Needs --consumer.
   *
   * [--discard=<dead-letter>]
   * : Repair: delete this dead letter, so its event is never delivered.
   *   Needs --consumer.
   *
   * [--redeliver=<pair>]
   * : Repair: run the listener of this delivery pair again, with all its
   *   attempts back, after it ran out of them. Its command may have partly
   *   run before, and a failure command may have been sent. Needs --consumer.
   *
   * [--rearm=<key>]
   * : Repair: re-arm the exhausted wakeup intent with this idempotency key
   *   (fresh budget, due now). Needs --consumer.
   *
   * [--abandon=<pair>]
   * : Repair: end the failed delivery pair with this key (as `wp ddd ops`
   *   lists it, `<subscriber id> @ <event id>`) without a compensation; its
   *   pending redelivery then skips it. Needs --consumer.
   *
   * [--resume-stranded=<id>]
   * : Repair: resume the stranded `running` process with this id (core
   *   ResumeStrandedProcess: a worker re-runs its step with the same command
   *   ids). Refused while a worker holds its lock. Needs --consumer.
   *
   * [--fail-stranded=<id>]
   * : Repair: fail the stranded process with this id (core
   *   FailStrandedProcess, with --reason; --compensate undoes its completed
   *   steps first). Needs --consumer.
   *
   * [--invalidate=<key>]
   * : Repair: forget the stored result of the external effect with this
   *   idempotency key, so its next dispatch calls the provider AGAIN. Only
   *   for an effect that was undone there; to record a result that is still
   *   good, dispatch the effect again without this. Needs --consumer.
   *
   * [--reason=<reason>]
   * : The operator reason --fail-stranded and --invalidate record.
   *
   * [--compensate]
   * : With --fail-stranded: compensate the completed steps before failing.
   *
   * ## EXAMPLES
   *
   *     wp ddd ops
   *     wp ddd ops --layer=delivery --format=json
   *     wp ddd ops --consumer=tgbl_cred --replay=12
   *     wp ddd ops --consumer=tgbl_cred --redeliver='listener:Tangible\Cred\Listeners\SendWelcome @ 0b6f…'
   *     wp ddd ops --consumer=tgbl_cred --rearm=timeout:42:3
   *     wp ddd ops --consumer=tgbl_cred --abandon='action:Closure@wp-content/plugins/x/x.php:12 @ 0b6f…'
   *     wp ddd ops --consumer=tgbl_cred --resume-stranded=42
   *     wp ddd ops --consumer=tgbl_cred --fail-stranded=42 --reason='card expired' --compensate
   *     wp ddd ops --consumer=tgbl_cred --invalidate='stripe:customer:7' --reason='customer deleted in Stripe'
   */
  public function ops( $args, $assoc_args ) {
    foreach( ['retry', 'replay', 'discard'] as $flag ) {
      if( isset($assoc_args[$flag]) ) {
        $this->repair_outbox($flag, (string) $assoc_args[$flag], $assoc_args);
        return;
      }
    }

    if( isset($assoc_args['redeliver']) ) {
      if( !isset($assoc_args['consumer']) ) {
        \WP_CLI::error('--redeliver needs --consumer=<prefix>.');
      }
      [$handle] = $this->selected_consumers($assoc_args);
      if( !\TangibleDDD\WordPress\Adapter\WpSchema::is_v10($handle->config()) ) {
        \WP_CLI::error("Consumer '{$handle->prefix()}' has no delivery ledger (schema v10 not installed).");
      }
      [$subscriber, $event] = $this->delivery_pair('redeliver', (string) $assoc_args['redeliver']);
      if( !\TangibleDDD\WordPress\Adapter\WpLedgeredDelivery::redeliver_exhausted($handle->config(), $subscriber, $event) ) {
        \WP_CLI::error("No delivery out of attempts $subscriber @ $event for '{$handle->prefix()}', or its event was not kept.");
      }
      \WP_CLI::warning('What it did before it failed may run a second time.');
      \WP_CLI::success("$subscriber runs again on the next queue run.");
      return;
    }

    if ( isset( $assoc_args['resume-stranded'] ) || isset( $assoc_args['fail-stranded'] ) ) {
      $resume = isset( $assoc_args['resume-stranded'] );
      $flag = $resume ? 'resume-stranded' : 'fail-stranded';
      if ( ! isset( $assoc_args['consumer'] ) ) {
        \WP_CLI::error( "--$flag needs --consumer=<prefix>." );
      }
      [ $handle ] = $this->selected_consumers( $assoc_args );
      $id = (int) $assoc_args[ $flag ];
      try {
        $repairs = new \TangibleDDD\WordPress\Adapter\WpStrandedRepairs( $handle->config() );
        $resume
          ? $repairs->resume( $id )
          : $repairs->fail( $id, (string) ( $assoc_args['reason'] ?? 'failed by an operator (wp ddd ops --fail-stranded)' ), (bool) Utils\get_flag_value( $assoc_args, 'compensate', false ) );
      } catch ( \Throwable $e ) {
        \WP_CLI::error( "--$flag=$id refused: " . $e->getMessage() );
      }
      \WP_CLI::success( $resume ? "Process #$id resumed: a worker re-runs its step." : "Process #$id failed." );
      return;
    }

    if ( isset( $assoc_args['abandon'] ) ) {
      if ( ! isset( $assoc_args['consumer'] ) ) {
        \WP_CLI::error( '--abandon needs --consumer=<prefix>.' );
      }
      [ $handle ] = $this->selected_consumers( $assoc_args );
      if ( ! \TangibleDDD\WordPress\Adapter\WpSchema::is_v10( $handle->config() ) ) {
        \WP_CLI::error( "Consumer '{$handle->prefix()}' has no delivery ledger (schema v10 not installed)." );
      }
      [$subscriber, $event] = $this->delivery_pair('abandon', (string) $assoc_args['abandon']);
      ( new \TangibleDDD\WordPress\Adapter\WpDeliveryLedger( $handle->prefix() ) )->abandon( $subscriber, $event, 'abandoned by an operator (wp ddd ops --abandon)' )
        ? \WP_CLI::success( "Abandoned delivery $subscriber @ $event." )
        : \WP_CLI::error( "No failed delivery $subscriber @ $event for '{$handle->prefix()}'." );
      return;
    }

    if ( isset( $assoc_args['rearm'] ) ) {
      if ( ! isset( $assoc_args['consumer'] ) ) {
        \WP_CLI::error( '--rearm needs --consumer=<prefix>.' );
      }
      [ $handle ] = $this->selected_consumers( $assoc_args );
      $scheduler = \TangibleDDD\Runtime\HostDefaults::for( \TangibleDDD\Runtime\Scheduling\IWakeupScheduler::class, $handle->config() );
      if ( ! $scheduler instanceof \TangibleDDD\WordPress\Adapter\WpdbWakeupScheduler ) {
        \WP_CLI::error( "Consumer '{$handle->prefix()}' has no wakeup intents (schema v10 not installed)." );
      }
      $scheduler->rearm( (string) $assoc_args['rearm'] )
        ? \WP_CLI::success( "Re-armed wakeup {$assoc_args['rearm']}." )
        : \WP_CLI::error( "No exhausted wakeup {$assoc_args['rearm']} for '{$handle->prefix()}'." );
      return;
    }

    if( isset($assoc_args['invalidate']) ) {
      if( !isset($assoc_args['consumer']) ) {
        \WP_CLI::error('--invalidate needs --consumer=<prefix>.');
      }
      [$handle] = $this->selected_consumers($assoc_args);
      $key = (string) $assoc_args['invalidate'];
      $reason = (string) ($assoc_args['reason'] ?? 'invalidated by an operator (wp ddd ops --invalidate)');
      try {
        $invalidated = (new \TangibleDDD\WordPress\Adapter\WpEffectRepair($handle->config()))->invalidate($key, $reason);
      } catch( \Throwable $e ) {
        \WP_CLI::error("--invalidate=$key refused: " . $e->getMessage());
      }
      $invalidated
        ? \WP_CLI::success("Invalidated effect $key: its next dispatch performs it again.")
        : \WP_CLI::error("No stored effect $key for '{$handle->prefix()}'.");
      return;
    }

    $layer = $assoc_args['layer'] ?? null;
    $limit = (int) ( $assoc_args['limit'] ?? 100 );
    $rows = [];
    foreach ( $this->selected_consumers( $assoc_args ) as $handle ) {
      foreach ( ( new \TangibleDDD\WordPress\Adapter\WpOperatorView( $handle->config() ) )->list( $layer, $limit ) as $row ) {
        $row['repair_actions'] = implode( ',', $row['repair_actions'] );
        $rows[] = $row;
      }
    }

    if ( $rows === [] ) {
      \WP_CLI::success( 'Nothing needs attention.' );
      return;
    }
    Utils\format_items(
      $assoc_args['format'] ?? 'table',
      $rows,
      [ 'layer', 'consumer', 'key', 'attempts', 'budget', 'last_error', 'first_seen', 'repair_actions' ]
    );
  }

  /** The outbox repairs, through the framework's own command bus as the dashboard's are, so each is audited. */
  private function repair_outbox( string $flag, string $key, array $assoc_args ): void {
    if( !isset($assoc_args['consumer']) ) {
      \WP_CLI::error("--$flag needs --consumer=<prefix>.");
    }
    [$handle] = $this->selected_consumers($assoc_args);
    $prefix = $handle->prefix();
    try {
      if( $flag === 'retry' ) {
        $row = (new \TangibleDDD\WordPress\Adapter\WpdbOutboxAdministration($prefix))->row_id_of(trim($key))
          ?? throw new \RuntimeException("no outbox row with this event id for '$prefix'");
        (new \TangibleDDD\Application\Commands\RetryDeliveryCommand($prefix, $row))->send();
      } else {
        // The number alone, or the key as listed: `dlq#12 <event id>`.
        if( preg_match('/^(?:dlq#)?(\d+)(?:\s|$)/', trim($key), $m) !== 1 ) {
          throw new \RuntimeException('it takes a dead letter number');
        }
        $flag === 'replay'
          ? (new \TangibleDDD\Application\Commands\ReplayDeadLetterCommand($prefix, (int) $m[1]))->send()
          : (new \TangibleDDD\Application\Commands\DiscardDeadLetterCommand($prefix, (int) $m[1]))->send();
      }
    } catch( \Throwable $e ) {
      \WP_CLI::error("--$flag=$key refused: " . $e->getMessage());
    }
    \WP_CLI::success($flag === 'discard' ? "Discarded $key." : "$key is relayed on the next relay tick.");
  }

  /** @return array{0: string, 1: string} subscriber id and event id of a pair as the list shows it */
  private function delivery_pair( string $flag, string $key ): array {
    $at = strrpos($key, '@'); // subscriber ids may contain '@', event ids never do
    if( $at === false ) {
      \WP_CLI::error("--$flag takes <subscriber id> @ <event id>.");
    }
    return [trim(substr($key, 0, $at)), trim(substr($key, $at + 1))];
  }

  /**
   * Drain the work a 0.6 winner cannot run, before a rollback: pending
   * `{prefix}_ddd_redeliver` handler retries and `{prefix}_ddd_wakeup`
   * intents run now, round after round, until none is left (each retry
   * ends delivered or exhausted). The rollback runbook requires this; the
   * command fails while anything remains.
   *
   * ## OPTIONS
   *
   * --before-rollback
   * : Confirms the purpose (the only mode).
   *
   * [--consumer=<prefix>]
   * : Only this consumer.
   *
   * [--max-rounds=<n>]
   * : Give up after this many rounds.
   * ---
   * default: 10
   * ---
   *
   * ## EXAMPLES
   *
   *     wp ddd drain --before-rollback
   */
  public function drain( $args, $assoc_args ) {
    if ( ! Utils\get_flag_value( $assoc_args, 'before-rollback', false ) ) {
      \WP_CLI::error( 'wp ddd drain only runs with --before-rollback.' );
    }

    $remaining = 0;
    foreach ( $this->selected_consumers( $assoc_args ) as $handle ) {
      $result = ( new \TangibleDDD\WordPress\Adapter\WpRollbackDrain( $handle->config() ) )->run( (int) ( $assoc_args['max-rounds'] ?? 10 ) );
      \WP_CLI::log( sprintf( '[%s] ran %d actions in %d rounds; %d remain', $handle->prefix(), $result['ran'], $result['rounds'], $result['remaining'] ) );
      $remaining += $result['remaining'];
    }

    $remaining > 0
      ? \WP_CLI::error( "$remaining N-only actions remain; they would be lost on rollback. Re-run or inspect with `wp ddd ops`." )
      : \WP_CLI::success( 'Nothing a 0.6 winner cannot run is pending. Safe to roll back.' );
  }

  /** @return list<\TangibleDDD\Infra\Consumers\ConsumerHandle> */
  private function selected_consumers( array $assoc_args ): array {
    $all = \TangibleDDD\WordPress\consumers();
    $only = $assoc_args['consumer'] ?? null;
    if ( $only !== null ) {
      if ( ! isset( $all[ $only ] ) ) {
        \WP_CLI::error( "No registered consumer '$only'." );
      }
      return [ $all[ $only ] ];
    }
    return array_values( array_filter(
      $all,
      static fn ( $handle ) => $handle->identity() instanceof \TangibleDDD\Infra\IDDDConfig
    ) );
  }

  /**
   * Settle the async work that is already due, now.
   *
   * Relays every consumer's outbox and runs their due Action Scheduler
   * actions (outbox delivery, process steps, recurring sweeps), pass after
   * pass, until a pass finds nothing left. Work scheduled for later, held
   * rows and rows waiting out a retry backoff are left alone.
   *
   * ## OPTIONS
   *
   * [--max-passes=<n>]
   * : Stop after this many passes even if work remains.
   * ---
   * default: 25
   * ---
   *
   * ## EXAMPLES
   *
   *     wp ddd settle
   */
  public function settle( $args, $assoc_args ) {
    $max_passes = (int) ( $assoc_args['max-passes'] ?? \TangibleDDD\Infra\Services\DueWorkSettler::DEFAULT_MAX_PASSES );
    if( $max_passes < 1 ) {
      WP_CLI::error('--max-passes must be at least 1.');
    }

    $result = \TangibleDDD\WordPress\settle($max_passes);
    $summary = sprintf(
      'Outbox rows relayed: %d. Actions run: %d. Passes: %d.',
      $result->outbox_rows,
      $result->actions_run,
      $result->passes
    );

    if( !$result->settled ) {
      WP_CLI::warning('Stopped at the pass limit with work still due. ' . $summary);
      return;
    }

    WP_CLI::success('Settled. ' . $summary);
  }

  private function run_init( $args, $assoc_args ) {
    $prefix = $assoc_args['prefix'] ?? null;
    $path = $assoc_args['plugin-path'] ?? getcwd();
    $force = Utils\get_flag_value( $assoc_args, 'force', false );

    if ( ! $prefix ) {
      WP_CLI::error( 'The --prefix argument is required.' );
    }

    // Validate prefix format
    if ( ! preg_match( '/^[a-z][a-z0-9_]*$/', $prefix ) ) {
      WP_CLI::error( 'Prefix must start with a letter and contain only lowercase letters, numbers, and underscores.' );
    }

    // Default namespace from prefix
    $namespace = $assoc_args['namespace'] ?? $this->prefix_to_namespace( $prefix );

    // Default version constant from prefix (e.g. 'tgbl_cred' -> 'TGBL_CRED_VERSION')
    $version_const = $assoc_args['version-const'] ?? ( strtoupper( $prefix ) . '_VERSION' );

    // Normalize path
    $path = rtrim( realpath( $path ) ?: $path, '/' );

    if ( ! is_dir( $path ) ) {
      WP_CLI::error( "Directory does not exist: {$path}" );
    }

    WP_CLI::log( "Initializing DDD framework in: {$path}" );
    WP_CLI::log( "Prefix: {$prefix}" );
    WP_CLI::log( "Namespace: {$namespace}" );
    WP_CLI::log( '' );

    $files_created = 0;

    // Create directory structure
    $dirs = $this->get_directories();

    foreach ( $dirs as $dir ) {
      $full_path = "{$path}/{$dir}";
      if ( ! is_dir( $full_path ) ) {
        if ( ! mkdir( $full_path, 0755, true ) ) {
          WP_CLI::warning( "Could not create directory: {$dir}" );
        } else {
          WP_CLI::log( "Created directory: {$dir}" );
        }
      }
    }

    // Generate files
    $templates = $this->get_templates( $prefix, $namespace, $version_const );

    foreach ( $templates as $file => $content ) {
      $full_path = "{$path}/{$file}";

      if ( file_exists( $full_path ) && ! $force ) {
        WP_CLI::warning( "File exists, skipping: {$file} (use --force to overwrite)" );
        continue;
      }

      if ( file_put_contents( $full_path, $content ) !== false ) {
        WP_CLI::log( "Created: {$file}" );
        $files_created++;
      } else {
        WP_CLI::warning( "Could not create: {$file}" );
      }
    }

    WP_CLI::log( '' );
    WP_CLI::success( "DDD scaffolding complete! {$files_created} files created." );
    WP_CLI::log( '' );
    WP_CLI::log( 'Next steps:' );
    WP_CLI::log( '' );
    WP_CLI::log( '  1. Ensure tangible-ddd is required via composer:' );
    WP_CLI::log( '       composer require tangible/ddd' );
    WP_CLI::log( '' );
    WP_CLI::log( '  2. Map the generated namespace in your composer.json and dump the autoloader:' );
    WP_CLI::log( "       \"autoload\": { \"psr-4\": { \"{$namespace}\\\\\\\\\": \"ddd-src/\" } }" );
    WP_CLI::log( '       composer dump-autoload' );
    WP_CLI::log( '' );
    WP_CLI::log( '  3. Schedule the generated DI index from your main plugin file' );
    WP_CLI::log( "     (after {$version_const} is defined and the autoloader is loaded)." );
    WP_CLI::log( '     The wrapper waits for the framework loader; the index carries' );
    WP_CLI::log( '     the whole handshake — container, boot(),' );
    WP_CLI::log( '     consumer registration, table migrations:' );
    WP_CLI::log( '' );
    WP_CLI::log( $this->template_main_plugin_snippet( $prefix, $namespace, $version_const ) );
    WP_CLI::log( '' );
    WP_CLI::log( '  4. Start creating domain events, commands, and queries!' );
  }

  /**
   * Convert prefix to PascalCase namespace.
   */
  private function prefix_to_namespace( string $prefix ): string {
    $parts = explode( '_', $prefix );
    return implode( '', array_map( 'ucfirst', $parts ) );
  }

  /** @return list<string> */
  private function get_directories(): array {
    return [
      'ddd-src/Domain/Events',
      'ddd-src/Domain/Shared',
      'ddd-src/Domain/Exceptions',
      'ddd-src/Domain/Repositories',
      'ddd-src/Application/Commands',
      'ddd-src/Application/CommandHandlers',
      'ddd-src/Application/Queries',
      'ddd-src/Application/QueryHandlers',
      'ddd-src/Application/EventHandlers',
      'ddd-src/Application/IntegrationListeners',
      'ddd-src/Application/Process',
      'ddd-src/Application/Services',
      'ddd-src/Infra/Persistence',
      'ddd-src/Infra/Services',
      'ddd-wordpress/di',
      'ddd-wordpress/tables',
      '.claude/skills/tangible-ddd',
    ];
  }

  /**
   * Render the post-scaffold wiring wrapper for the consumer's main plugin.
   * The winning framework copy defines boot() at plugins_loaded:1. The
   * generated wrapper follows the fleet convention of priority 10 before
   * carrying the whole handshake (container, boot(), registration, migrations).
   *
   * Intentionally emitted to stdout (not written to disk) so we never touch
   * the consumer's user-owned plugin entry file.
   */
  private function template_main_plugin_snippet( string $prefix, string $namespace, string $version_const ): string {
    return <<<PHP
// tangible-ddd: wait for the winning framework copy, then boot this consumer.
add_action( 'plugins_loaded', static function (): void {
  require_once __DIR__ . '/ddd-wordpress/di/index.php';
}, 10 );
PHP;
  }

  /**
   * Get all template files.
   */
  private function get_templates( string $prefix, string $namespace, string $version_const ): array {
    // 0.2.5c: the scaffold stamps NO classes. Identity is data (DDDConfig in
    // the boot declaration + services.yaml, resolved at runtime by
    // ConsumerRegistry::owner_of()) — events/commands/queries/VOs extend the
    // framework bases directly, and the bus convention ships once
    // (TangibleDDD\Application\CQRS\HandlerClassNameInflector). What remains
    // is the consumer's own wiring and the directory skeleton.
    return [
      'ddd-src/Domain/Events/.gitkeep' => '',
      'ddd-src/Domain/Services/.gitkeep' => '',
      'ddd-src/Domain/Exceptions/.gitkeep' => '',
      'ddd-src/Domain/Repositories/.gitkeep' => '',
      'ddd-src/Application/Commands/.gitkeep' => '',
      'ddd-src/Application/CommandHandlers/.gitkeep' => '',
      'ddd-src/Application/Queries/.gitkeep' => '',
      'ddd-src/Application/QueryHandlers/.gitkeep' => '',
      'ddd-src/Application/EventHandlers/.gitkeep' => '',
      'ddd-src/Application/IntegrationListeners/.gitkeep' => '',
      'ddd-src/Application/Process/.gitkeep' => '',
      'ddd-src/Application/Services/.gitkeep' => '',
      'ddd-src/Infra/Persistence/.gitkeep' => '',
      'ddd-src/Infra/Services/.gitkeep' => '',
      'ddd-wordpress/tables/.gitkeep' => '',
      'ddd-wordpress/di/index.php' => $this->template_di_index( $prefix, $namespace, $version_const ),
      'ddd-wordpress/di/services.yaml' => $this->template_services_yaml( $prefix, $namespace, $version_const ),
      'ddd-wordpress/di/tactician.yaml' => $this->template_tactician_yaml( $prefix, $namespace ),
      '.claude/skills/tangible-ddd/SKILL.md' => $this->template_consumer_skill(),
    ];
  }








  /** Keep consumer-local guidance tied to the installed framework copy. */
  private function template_consumer_skill(): string {
    return <<<'MARKDOWN'
---
name: tangible-ddd
description: Use when changing domain, application, event, process, workflow, or DDD container code in this WordPress plugin.
---

# Tangible DDD consumer handoff

Before changing this consumer:

1. Verify the installed `tangible/ddd` version with Composer. Do not assume the
   repository's newest docs match the consumer's lockfile or vendored copy.
2. Read the installed canonical guide at
   `vendor/tangible/ddd/.claude/skills/tangible-ddd/SKILL.md`. If Composer uses
   another install path, locate that package's copy instead.
3. When guidance conflicts, inspect that installed package's current source and
   tests. Runtime code and executable contracts win over remembered examples.
4. Then read this consumer's architecture docs, DI YAML, tests, and local
   conventions. Local guidance may specialize the framework contract; it must
   not silently replace it.

This file is only the handoff. Do not grow it into a copied framework manual.
MARKDOWN;
  }

  /**
   * Template: DI container setup.
   */
  private function template_di_index( string $prefix, string $namespace, string $version_const ): string {
    return <<<PHP
<?php

namespace {$namespace}\\WordPress\\DI;

use Symfony\\Component\\DependencyInjection\\ContainerBuilder;
use Symfony\\Component\\Config\\FileLocator;
use Symfony\\Component\\DependencyInjection\\Loader\\YamlFileLoader;
use TangibleDDD\\Infra\\DependencyInjection\\DDDCompilerPasses;

\$container_builder = new ContainerBuilder();

// Expose the plugin version to the container as a parameter so services.yaml
// can reference it via %{$prefix}.version% instead of hardcoding 'dev'.
\$container_builder->setParameter(
  '{$prefix}.version',
  defined( '{$version_const}' ) ? constant( '{$version_const}' ) : 'dev'
);

\$loader = new YamlFileLoader( \$container_builder, new FileLocator( __DIR__ ) );
\$loader->load( 'tactician.yaml' );
\$loader->load( 'services.yaml' );
DDDCompilerPasses::register( \$container_builder );

/**
 * Get the DI container.
 *
 * @param ContainerBuilder|null \$container_instance Override container (for testing)
 * @return ContainerBuilder
 */
function di( ?ContainerBuilder \$container_instance = null ): ContainerBuilder {
  static \$container;

  // Allow override in tests
  if ( defined( 'DOING_TANGIBLE_TESTS' ) && \$container_instance ) {
    \$container = \$container_instance;
  }

  return \$container ?: ( \$container = \$container_instance );
}
di( \$container_builder );

/**
 * Compile the container on WordPress init.
 */
function compile_container() {
  \$container = di();

  do_action( '{$prefix}_pre_compile_di', \$container );
  \$container->compile();
  do_action( '{$prefix}_post_compile_di', \$container );
}

add_action( 'init', __NAMESPACE__ . '\\compile_container', 1 );

// The whole tangible-ddd handshake: announces this plugin to the consumer
// registry and defers register_hooks() to init:2 (after the compile above).
// Framework tables are created/healed by the migration lane on the first
// init tick — no activation hook needed. The generated main-plugin wrapper
// includes this file at plugins_loaded:10, after framework initialization.
\\TangibleDDD\\WordPress\\boot(
  new \\TangibleDDD\\Infra\\DDDConfig(
    prefix: '{$prefix}',
    namespace_root: '{$namespace}',
    version: defined( '{$version_const}' ) ? constant( '{$version_const}' ) : 'dev',
  ),
  static fn () => di()
);

PHP;
  }

  /**
   * Template: Services YAML.
   */
  private function template_services_yaml( string $prefix, string $namespace, string $version_const ): string {
    return <<<YAML
services:
  _defaults:
    autowire: true
    autoconfigure: true
    public: true

  # Every registered LongProcess subclass is auto-tagged. The DDD compiler
  # pass materializes these process types into a runtime catalog before the
  # container is dumped; discovery definitions are never resolved as objects.
  _instanceof:
    TangibleDDD\\Application\\Process\\LongProcess:
      tags: ['ddd.long_process']

  # Config — the framework's concrete, parameterized with THIS consumer's
  # identity (0.2.5c: no stamped Infra\\Config class). Version is wired via
  # the {$prefix}.version container parameter set in di/index.php.
  TangibleDDD\\Infra\\DDDConfig:
    arguments:
      \$prefix: '{$prefix}'
      \$namespace_root: '{$namespace}'
      \$version: '%{$prefix}.version%'

  TangibleDDD\\Infra\\IDDDConfig:
    alias: TangibleDDD\\Infra\\DDDConfig

  # Correlation (the act bracket: guard + scope + audit record)
  TangibleDDD\\Application\\Correlation\\CorrelationMiddleware: ~

  # Transaction middleware
  TangibleDDD\\Application\\Persistence\\TransactionMiddleware: ~

  # Intents (sends captured from foreign code; checked at the act's end)
  TangibleDDD\\Application\\Intents\\IntentsMiddleware: ~

  # Domain Event Dispatcher (no constructor — arguments here would be
  # silently discarded by PHP)
  TangibleDDD\\Application\\Events\\IDomainEventDispatcher:
    class: TangibleDDD\\Infra\\Services\\WordPressEventDispatcher

  # Events Unit of Work and Router
  TangibleDDD\\Application\\Events\\EventsUnitOfWork: ~
  TangibleDDD\\Application\\Events\\EventRouter: ~
  TangibleDDD\\Application\\Events\\DomainEventsPublishMiddleware:
    arguments:
      - '@TangibleDDD\\Application\\Events\\EventsUnitOfWork'
      - '@TangibleDDD\\Application\\Events\\EventRouter'

  # Outbox
  TangibleDDD\\Application\\Outbox\\OutboxConfig:
    factory: ['TangibleDDD\\Application\\Outbox\\OutboxConfig', 'from_options']
    arguments:
      - '@TangibleDDD\\Infra\\IDDDConfig'

  TangibleDDD\\Infra\\IOutboxRepository:
    class: TangibleDDD\\Infra\\Persistence\\OutboxRepository
    arguments:
      - '@TangibleDDD\\Infra\\IDDDConfig'
      - '@TangibleDDD\\Application\\Outbox\\OutboxConfig'

  TangibleDDD\\Application\\Outbox\\IOutboxPublisher:
    class: TangibleDDD\\Infra\\Services\\ActionSchedulerOutboxPublisher
    arguments:
      - '@TangibleDDD\\Application\\Outbox\\OutboxConfig'

  # Resolved by the outbox processing cron (ddd hooks.php) every tick.
  # Autowired (~) by type so it can't drift from the constructor arg order.
  TangibleDDD\\Infra\\Services\\OutboxProcessor: ~

  # Integration Event Bus
  TangibleDDD\\Application\\Events\\IIntegrationEventBus:
    class: TangibleDDD\\Infra\\Services\\OutboxIntegrationEventBus

  # Long-running Processes
  TangibleDDD\\Infra\\IProcessRepository:
    class: TangibleDDD\\Infra\\Persistence\\ProcessRepository
    arguments:
      - '@TangibleDDD\\Infra\\IDDDConfig'

  # Autowired — hand-listed args drifted from the real constructor once
  # already and shipped to every consumer; don't reintroduce them.
  TangibleDDD\\Application\\Process\\ProcessRunner: ~

  {$namespace}\\Application\\Process\\:
    resource: '../../ddd-src/Application/Process'
    autowire: false
    shared: false
    public: false

  # Command Audit (optional - configure Redactor separately)
  TangibleDDD\\Application\\Logging\\Redactor: ~

  # Plugin-specific service autoloading
  {$namespace}\\Application\\CommandHandlers\\:
    public: true
    resource: '../../ddd-src/Application/CommandHandlers'
    shared: false

  {$namespace}\\Application\\QueryHandlers\\:
    public: true
    resource: '../../ddd-src/Application/QueryHandlers'
    shared: false

  {$namespace}\\Application\\EventHandlers\\:
    public: true
    resource: '../../ddd-src/Application/EventHandlers'

  # Integration listeners: fact-in, command-out translators for the async
  # surface — eager-booted by register_hooks() alongside event handlers.
  {$namespace}\\Application\\IntegrationListeners\\:
    public: true
    resource: '../../ddd-src/Application/IntegrationListeners'

  {$namespace}\\Application\\Services\\:
    public: true
    resource: '../../ddd-src/Application/Services'

  {$namespace}\\Domain\\Services\\:
    public: true
    resource: '../../ddd-src/Domain/Services'

  {$namespace}\\Infra\\Services\\:
    public: true
    resource: '../../ddd-src/Infra/Services'

  {$namespace}\\Infra\\Persistence\\:
    public: true
    resource: '../../ddd-src/Infra/Persistence'

YAML;
  }

  /**
   * Template: Tactician bus YAML.
   */
  private function template_tactician_yaml( string $prefix, string $namespace ): string {
    return <<<YAML
services:
  # Tactician Command Bus
  # Middleware order:
  # 1. CorrelationMiddleware - THE ACT BRACKET: guard + scope + audit record
  # 2. EffectMiddleware - performs an effect command's external call outside
  #    the transaction and keeps its result (other commands pass through)
  # 3. TransactionMiddleware - starts database transaction (for ITransactionalCommand)
  # 4. IntentsMiddleware - watches the act so Intents::capture() can open a
  #    window; fails the act (inside the transaction) on undecided intents
  # 5. DomainEventsPublishMiddleware - publishes events (writes to outbox inside transaction)
  # 6. SelfExecutingCommandMiddleware - runs a SelfHandlingCommand's own handle()
  #    (terminal for those; short-circuits before the naming-convention resolver)
  # 7. CommandHandlerMiddleware - executes the handler (plain commands)
  League\\Tactician\\CommandBus:
    public: true
    arguments:
      - '@TangibleDDD\\Application\\Correlation\\CorrelationMiddleware'
      - '@TangibleDDD\\Runtime\\Effects\\EffectMiddleware'
      - '@TangibleDDD\\Application\\Persistence\\TransactionMiddleware'
      - '@TangibleDDD\\Application\\Intents\\IntentsMiddleware'
      - '@TangibleDDD\\Application\\Events\\DomainEventsPublishMiddleware'
      - '@TangibleDDD\\Application\\CQRS\\SelfExecutingCommandMiddleware'
      - '@tactician.middleware.command_handler'

  # Runs a SelfHandlingCommand's or SelfHandlingQuery's own handle() by
  # reflection, method-injecting its dependencies (one middleware serves both
  # buses). Explicit @service_container (not autowired by type).
  TangibleDDD\\Application\\CQRS\\SelfExecutingCommandMiddleware:
    arguments: ['@service_container']

  # External effects: \$consumer selects this plugin's own effect journal and
  # lock; \$handlers and \$mapping find the handler of an effect that has one.
  TangibleDDD\\Runtime\\Effects\\EffectMiddleware:
    arguments:
      \$consumer: '@TangibleDDD\\Infra\\IDDDConfig'
      \$handlers: '@service_container'
      \$mapping: '@tactician.command_to_handler_mapping'

  # Dedicated Query Bus (read-only pipeline — no act bracket: queries are
  # reads, not moments). The self-executing middleware is terminal for a
  # SelfHandlingQuery and returns the read result; nothing else belongs here.
  tactician.query_bus:
    class: League\\Tactician\\CommandBus
    public: true
    arguments:
      - '@TangibleDDD\\Application\\CQRS\\SelfExecutingCommandMiddleware'
      - '@tactician.middleware.query_handler'

  tactician.middleware.command_handler:
    class: League\\Tactician\\Handler\\CommandHandlerMiddleware
    arguments:
      - '@service_container'
      - '@tactician.command_to_handler_mapping'

  tactician.middleware.query_handler:
    class: League\\Tactician\\Handler\\CommandHandlerMiddleware
    arguments:
      - '@service_container'
      - '@tactician.query_to_handler_mapping'

  tactician.command_to_handler_mapping:
    class: League\\Tactician\\Handler\\Mapping\\MapByNamingConvention
    arguments:
      - '@tactician.class_name_inflector'
      - '@tactician.method_name_inflector'

  tactician.query_to_handler_mapping:
    class: League\\Tactician\\Handler\\Mapping\\MapByNamingConvention
    arguments:
      - '@tactician.class_name_inflector'
      - '@tactician.method_name_inflector'

  tactician.class_name_inflector:
    class: TangibleDDD\\Application\\CQRS\\HandlerClassNameInflector

  tactician.method_name_inflector:
    class: League\\Tactician\\Handler\\Mapping\\MethodName\\Handle

YAML;
  }

}
