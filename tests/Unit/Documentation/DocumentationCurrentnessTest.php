<?php

namespace TangibleDDD\Tests\Unit\Documentation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentationCurrentnessTest extends TestCase {

  private const OPERATIONAL = [
    'README.md',
    'AGENTS.md',
    'GLOSSARY.md',
    'docs/adr/README.md',
    'docs/consistency-and-recovery.md',
    'docs/eventing-lanes.md',
    'examples/symfony/README.md',
    'docs/README.md',
    'docs/wiring-a-consumer.md',
    'docs/consumer-design-interview.md',
    'docs/consumer-modules.md',
    'docs/modeling-rules.md',
    'docs/agents.md',
    'docs/migration-0.2-to-0.3.md',
    'docs/intents.md',
    '.claude/skills/tangible-ddd/SKILL.md',
  ];

  /**
   * Consumers' AGENTS.md files link to these inside vendor/tangible/ddd/, so
   * the Composer download must keep them.
   */
  private const SHIPPED_TO_CONSUMERS = [
    'docs/declared-behaviours.md',
    'docs/consumer-design-interview.md',
    'docs/consistency-and-recovery.md',
    'docs/eventing-lanes.md',
    'docs/consumer-modules.md',
    'docs/wiring-a-consumer.md',
    'docs/intents.md',
    'docs/agents.md',
    'docs/modeling-rules.md',
    '.claude/skills/tangible-ddd/SKILL.md',
  ];

  private const HISTORICAL = [
    'docs/0.3-trace-context.md',
    'docs/dashboard/BUILD-OUTLINE.md',
    'docs/ddd-drill-inspector-dashboard-plan.md',
    'docs/framework-issues-from-consumer-review.md',
    'docs/integration-event-evolution.md',
  ];

  private const TRANSACTION_GUIDES = [
    'docs/consistency-and-recovery.md',
    'README.md',
    'docs/wiring-a-consumer.md',
    'docs/consumer-design-interview.md',
    'docs/consumer-modules.md',
    'docs/modeling-rules.md',
    'docs/agents.md',
    '.claude/skills/tangible-ddd/SKILL.md',
  ];

  private const REMOVED_PATTERNS = [
    'CorrelationContext::',
    'extends AsyncWordPressActionHandler',
    'extends AsyncWordpressActionHandler',
    'new CommandAuditMiddleware',
    "'@TangibleDDD\\Application\\Logging\\CommandAuditMiddleware'",
    'TransportEnvelope::',
    'composer require tangible/ddd:^0.2',
  ];

  private static string $root;

  public static function setUpBeforeClass(): void {
    self::$root = dirname( __DIR__, 3 );
  }

  /** @return iterable<string, array{string}> */
  public static function operational_files(): iterable {
    foreach ( self::OPERATIONAL as $file ) {
      yield $file => [ $file ];
    }
  }

  /** @return iterable<string, array{string}> */
  public static function historical_files(): iterable {
    foreach ( self::HISTORICAL as $file ) {
      yield $file => [ $file ];
    }
  }

  /** @return iterable<string, array{string}> */
  public static function transaction_guides(): iterable {
    foreach ( self::TRANSACTION_GUIDES as $file ) {
      yield $file => [ $file ];
    }
  }

  #[DataProvider( 'operational_files' )]
  public function test_operational_document_exists( string $file ): void {
    $this->assertFileExists( self::$root . '/' . $file );
  }

  #[DataProvider( 'operational_files' )]
  public function test_operational_document_does_not_prescribe_removed_apis( string $file ): void {
    $path = self::$root . '/' . $file;
    if ( ! file_exists( $path ) ) {
      $this->markTestIncomplete( "$file does not exist yet" );
    }

    $contents = (string) file_get_contents( $path );
    foreach ( self::REMOVED_PATTERNS as $pattern ) {
      $this->assertStringNotContainsString(
        $pattern,
        $contents,
        "$file presents removed API '$pattern' as current guidance"
      );
    }
  }

  #[DataProvider( 'transaction_guides' )]
  public function test_transaction_guidance_names_the_opt_in_marker( string $file ): void {
    $contents = (string) file_get_contents( self::$root . '/' . $file );

    $this->assertStringContainsString(
      'ITransactionalCommand',
      $contents,
      "$file must not imply that every command automatically opens a transaction"
    );
  }

  /** @return iterable<string, array{string}> */
  public static function shipped_files(): iterable {
    foreach ( self::SHIPPED_TO_CONSUMERS as $file ) {
      yield $file => [ $file ];
    }
  }

  #[DataProvider( 'shipped_files' )]
  public function test_document_linked_from_consumers_ships_in_the_package( string $file ): void {
    if ( ! is_dir( self::$root . '/.git' ) && ! is_file( self::$root . '/.git' ) ) {
      $this->markTestSkipped( 'Not a git checkout; export attributes cannot be read' );
    }

    // An excluded directory drops everything under it, but check-attr on a
    // file does not report its directory's attribute, so ask about each one.
    // The trailing slash lets directory-only patterns such as `docs/` match.
    $paths = [];
    $prefix = '';
    foreach ( explode( '/', $file ) as $segment ) {
      $prefix  = $prefix === '' ? $segment : "$prefix/$segment";
      $paths[] = $prefix === $file ? $prefix : "$prefix/";
    }

    $output = [];
    $status = 0;
    exec(
      'git -C ' . escapeshellarg( self::$root ) . ' check-attr export-ignore -- '
        . implode( ' ', array_map( 'escapeshellarg', $paths ) ) . ' 2>&1',
      $output,
      $status
    );
    if ( $status !== 0 ) {
      $this->markTestSkipped( 'git check-attr failed: ' . implode( "\n", $output ) );
    }

    $excluded = array_values( array_filter(
      $output,
      static fn( string $line ): bool => ! str_ends_with( $line, ': export-ignore: unspecified' )
    ) );
    $this->assertSame(
      [],
      $excluded,
      "$file is excluded from the Composer download, which breaks every AGENTS.md that links to it"
    );
  }

  #[DataProvider( 'historical_files' )]
  public function test_historical_document_has_a_status_banner( string $file ): void {
    $path = self::$root . '/' . $file;
    $this->assertFileExists( $path );

    $contents = (string) file_get_contents( $path );
    $this->assertMatchesRegularExpression(
      '/^>\s*(?:\*\*)?Status:/mi',
      $contents,
      "$file must begin with an explicit Status banner"
    );
  }

  public function test_consumer_links_resolve_in_the_release_archive(): void {
    if( !file_exists(self::$root . '/.git') ) {
      $this->markTestSkipped('Requires a git checkout');
    }

    $dir = sys_get_temp_dir() . '/ddd-guides-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    try {
      $command = 'git -C ' . escapeshellarg(self::$root)
        . ' archive --format=tar HEAD | tar -xf - -C ' . escapeshellarg($dir);
      exec($command, $output, $status);
      $this->assertSame(0, $status);
      foreach( self::SHIPPED_TO_CONSUMERS as $file ) {
        $this->assert_links_resolve($dir . '/' . $file, $file);
      }
    } finally {
      $files = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
      );
      foreach( $files as $item ) {
        if( $item->isDir() && !$item->isLink() ) {
          rmdir($item->getPathname());
        } else {
          unlink($item->getPathname());
        }
      }
      rmdir($dir);
    }
  }

  #[DataProvider( 'operational_files' )]
  public function test_local_links_in_operational_documents_resolve( string $file ): void {
    $path = self::$root . '/' . $file;
    if ( ! file_exists( $path ) ) {
      $this->markTestIncomplete( "$file does not exist yet" );
    }

    $this->assert_links_resolve($path, $file);
  }

  private function assert_links_resolve(string $path, string $file): void {
    $this->assertFileExists($path);
    $contents = (string) file_get_contents( $path );
    $contents = preg_replace( '/^(?:```|~~~).*?^(?:```|~~~)\s*$/ms', '', $contents ) ?? $contents;
    preg_match_all( '/!?\[[^\]]*\]\(([^)]+)\)/', $contents, $matches );

    $broken = [];
    foreach ( $matches[1] as $raw_target ) {
      $target = $this->markdown_target( $raw_target );
      if ( $target === null ) {
        continue;
      }

      $resolved = dirname( $path ) . '/' . rawurldecode( $target );
      if ( ! file_exists( $resolved ) ) {
        $broken[] = $target;
      }
    }

    $this->assertSame(
      [],
      array_values( array_unique( $broken ) ),
      "$file contains broken local links:\n" . implode( "\n", $broken )
    );
  }

  private function markdown_target( string $raw_target ): ?string {
    $raw_target = trim( $raw_target );
    if ( str_starts_with( $raw_target, '<' ) ) {
      $closing = strpos( $raw_target, '>' );
      $target = $closing === false ? $raw_target : substr( $raw_target, 1, $closing - 1 );
    } else {
      $target = preg_split( '/\s+/', $raw_target, 2 )[0];
    }

    if (
      $target === ''
      || str_starts_with( $target, '#' )
      || str_starts_with( $target, '//' )
      || preg_match( '/^[a-z][a-z0-9+.-]*:/i', $target ) === 1
    ) {
      return null;
    }

    return explode( '#', $target, 2 )[0];
  }
}
