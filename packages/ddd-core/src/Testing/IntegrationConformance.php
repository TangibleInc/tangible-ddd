<?php

namespace TangibleDDD\Testing;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use TangibleDDD\Application\EventHandlers\IntegrationTranslator;
use TangibleDDD\Domain\Events\IntegrationBehaviour;

/**
 * Doctrine conformance scanners, shift-left of the runtime enforcers.
 *
 * event_violations(): the ctor IS the wire schema (0.2.0 taxonomy), and
 * strict scalarise()/revive() enforce it — but only at FIRST PUBLISH, which
 * can be weeks after the class was written, on a live box. This scanner
 * applies the same law by reflection at test time. Legal param types mirror
 * the codec exactly: scalars (nullable ok), BackedEnum, date types that can
 * ACCEPT a DateTimeImmutable (revive() always constructs one — a mutable
 * DateTime param would TypeError), and arrays. Unions can't be revived;
 * untyped params have no schema.
 *
 * listener_violations(): a listener is a stateless translation policy —
 * fact in, intention out. Object ctor dependencies are the fat-listener
 * anti-pattern: the work they imply belongs in the command handler, where
 * audit/causation/retry live. Scalar ctor params (config) are tolerated.
 *
 * Both return violation arrays ({class, param, problem}) instead of
 * asserting, so consumer PHPUnit suites AND `wp ddd doctor` can share them:
 *
 *   $this->assertSame([], IntegrationConformance::event_violations(__DIR__ . '/../../src'),
 *     IntegrationConformance::describe(...));
 *
 * Wave 2 (register 1.4): this core form scans IntegrationTranslator
 * subclasses, which includes every WordPress listener (they extend it). A
 * host whose listener base declares a framework-owned constructor names that
 * base in listener_bases(); the WordPress subclass WpIntegrationConformance
 * (ddd-wp) does so for its self-registering base. No longer final, for that
 * subclass only.
 */
class IntegrationConformance {

  /**
   * Framework listener bases whose own constructor is exempt from the
   * thinness check (it is framework wiring, not a consumer dependency).
   *
   * @return list<class-string>
   */
  protected static function listener_bases(): array {
    return [IntegrationTranslator::class];
  }

  /** @return list<array{class: string, param: string, problem: string}> */
  public static function event_violations(string $src_dir): array {
    $violations = [];

    foreach (self::classes_in($src_dir) as $class) {
      $ref = new ReflectionClass($class);
      if ($ref->isAbstract()) {
        continue;
      }

      // #[Touches] well-formedness (the hard gate — the harvest never
      // throws, so THIS is where a bad declaration fails). Applies to any
      // event class, integration or plain domain.
      array_push($violations, ...self::touches_problems($ref));

      if (!self::uses_trait($ref, IntegrationBehaviour::class)) {
        continue;
      }

      foreach ($ref->getConstructor()?->getParameters() ?? [] as $param) {
        if (null !== $problem = self::schema_problem($param)) {
          $violations[] = ['class' => $class, 'param' => $param->getName(), 'problem' => $problem];
        }
      }
    }

    return $violations;
  }

  /**
   * Validate a class's #[Touches] declarations: instantiation trips the
   * attribute ctor guard (non-Aggregate references), and the subject id —
   * explicit `id:` or the {canonical_name}_id convention — must name a real
   * ctor param. Registry-free by design: the scan runs without boot().
   *
   * @param ReflectionClass<object> $ref
   * @return list<array{class: string, param: string, problem: string}>
   */
  private static function touches_problems(ReflectionClass $ref): array {
    $problems = [];

    foreach ($ref->getAttributes(\TangibleDDD\Domain\Events\Touches::class) as $attribute) {
      try {
        $touches = $attribute->newInstance();
      } catch (\Throwable $e) {
        $problems[] = ['class' => $ref->getName(), 'param' => 'touches', 'problem' => $e->getMessage()];
        continue;
      }

      // The gate must match the runtime read: Footprint::of_event() reads a
      // PUBLIC property (`$event->{$param}`). A ctor param that isn't a
      // public promoted property would pass a name check and silently skip
      // at harvest time.
      $id_param = $touches->id ?? $touches->aggregate::canonical_name() . '_id';
      $readable = $ref->hasProperty($id_param) && $ref->getProperty($id_param)->isPublic();

      if (!$readable) {
        $problems[] = [
          'class' => $ref->getName(),
          'param' => $id_param,
          'problem' => sprintf(
            'declares #[Touches(%s)] but has no public "%s" property to carry the subject id (the harvest reads $event->%s — promote it public, or name another with id:).',
            $touches->aggregate,
            $id_param,
            $id_param
          ),
        ];
      }
    }

    return $problems;
  }

  /** @return list<array{class: string, param: string, problem: string}> */
  public static function listener_violations(string $src_dir): array {
    $violations = [];

    foreach (self::classes_in($src_dir) as $class) {
      $ref = new ReflectionClass($class);
      if ($ref->isAbstract() || !$ref->isSubclassOf(IntegrationTranslator::class)) {
        continue;
      }

      $ctor = $ref->getConstructor();
      if ($ctor === null || in_array($ctor->getDeclaringClass()->getName(), static::listener_bases(), true)) {
        continue; // no own ctor — the happy path
      }

      foreach ($ctor->getParameters() as $param) {
        $type = $param->getType();
        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
          $violations[] = [
            'class' => $class,
            'param' => $param->getName(),
            'problem' => sprintf(
              'object dependency (%s) — a listener only translates fact to intention; '
              . 'the work this dependency implies belongs in the command handler',
              $type->getName(),
            ),
          ];
        }
      }
    }

    return $violations;
  }

  /**
   * pull_events() fence (hardening item 1): the harvest verb belongs to
   * EventsUnitOfWork::collect_from() alone — consumer code clearing a
   * freshly-loaded diary is a construction-path bug: hydration must not
   * record (gate birth events on identity — null === $id)
   * instead of walking off with the events. A TEXT scan, not reflection:
   * the sin is a call site, and the sources must not need to be loadable
   * to be judged. Declarations (`function pull_events`) do not trip it.
   *
   * Wire it like event_violations():
   *
   *   $this->assertSame([], IntegrationConformance::pull_events_violations(__DIR__ . '/../../src'),
   *     IntegrationConformance::describe(...));
   *
   * @return list<array{file: string, line: int, problem: string}>
   */
  public static function pull_events_violations(string $src_dir): array {
    return self::grep_sources(
      $src_dir,
      'pull_events(',
      static fn (string $line): bool => !str_contains($line, 'function pull_events'),
      'calls pull_events() — the framework\'s harvest verb (EventsUnitOfWork::collect_from '
      . 'is its only caller); a diary that needs clearing after load is a '
      . 'construction-path bug — hydration must not record (gate birth events on identity)',
    );
  }

  /**
   * Handler-raise fitness check (hardening item 5): every `$this->event(`
   * in a command handler — or in any class naming the RaisesEvents
   * trait — is an act-level raise. Legal, but never casual: ALLOWLISTING
   * IS THE POINT — each occurrence a consumer suite passes here is a
   * conscious, reviewed decision, and a new unreviewed raise fails CI.
   *
   * Scope: handler and command directories across slices, plus files
   * naming RaisesEvents or SelfHandlingCommand. Allowlist entries
   * cover an occurrence when they equal a class declared in the file or
   * appear as a substring of its path.
   *
   * @param list<string> $allowlist reviewed classes (FQCN) or path fragments
   * @return list<array{file: string, line: int, problem: string}>
   */
  public static function handler_raised_events(string $src_dir, array $allowlist = []): array {
    $occurrences = self::grep_sources(
      $src_dir,
      '$this->event(',
      null,
      'raises an act-level event — reschedules/process starts only; if this names something '
      . 'that happened to a thing with a repository, raise it on the aggregate. Reviewed? '
      . 'Add it to the allowlist.',
      static function (string $path, string $source): bool {
        $normalized = str_replace('\\', '/', $path);
        // Commands/ and EventHandlers/ are in scope because the 0.6.4 bases
        // (SelfHandlingCommand, WordPressActionHandler) carry the trait
        // invisibly — a raising handle() body never names RaisesEvents in
        // its own file.
        return str_contains($normalized, '/CommandHandlers/')
          || str_contains($normalized, '/Commands/')
          || str_contains($normalized, '/EventHandlers/')
          || str_contains($source, 'SelfHandlingCommand')
          || str_contains($source, 'RaisesEvents');
      },
    );

    return self::unreviewed_calls($occurrences, $allowlist);
  }

  /**
   * Review inventory only. Literal calls in files naming the corresponding
   * type can include unrelated receivers and miss aliases or dynamic calls.
   * Keep this allowlist independent from reviewed coordinator raises.
   *
   * @param list<string> $allowlist reviewed classes or path fragments
   * @return list<array{file: string, line: int, problem: string}>
   */
  public static function direct_event_calls(string $src_dir, array $allowlist = []): array {
    $published = self::grep_sources(
      $src_dir,
      '->publish(',
      null,
      'Review direct publication. Identify the transport source and replay identity.',
      static fn(string $path, string $source): bool => str_contains($source, 'IIntegrationEventBus'),
    );
    $recorded = self::grep_sources(
      $src_dir,
      '->record(',
      null,
      'Review direct recording. Identify the aggregate owner or justify a coordinator exception.',
      static fn(string $path, string $source): bool => str_contains($source, 'EventsUnitOfWork'),
    );
    return self::unreviewed_calls(array_merge($published, $recorded), $allowlist);
  }

  /**
   * @param list<array{file: string, line: int, problem: string}> $occurrences
   * @param list<string> $allowlist
   * @return list<array{file: string, line: int, problem: string}>
   */
  private static function unreviewed_calls(array $occurrences, array $allowlist): array {
    if ($allowlist === []) {
      return $occurrences;
    }

    return array_values(array_filter($occurrences, static function (array $o) use ($allowlist): bool {
      $source = (string) file_get_contents($o['file']);
      $declared = self::declared_in_source($source);
      foreach ($allowlist as $entry) {
        if (in_array(ltrim($entry, '\\'), $declared, true) || str_contains($o['file'], $entry)) {
          return false; // covered — a reviewed decision
        }
      }
      return true;
    }));
  }

  /**
   * One line per violation — ready for an assertion message or doctor output.
   * Handles both the reflection rows ({class, param, problem}) and the grep
   * rows ({file, line, problem}).
   *
   * @param list<array{class?: string, param?: string, file?: string, line?: int, problem: string}> $violations
   */
  public static function describe(array $violations): string {
    return implode("\n", array_map(
      static fn (array $v) => isset($v['file'])
        ? sprintf('%s:%d — %s', $v['file'], $v['line'], $v['problem'])
        : sprintf('%s::$%s — %s', $v['class'], $v['param'], $v['problem']),
      $violations,
    ));
  }

  /**
   * Shared text scanner for the call-site fences.
   *
   * @param callable(string): bool|null $line_ok extra per-line filter (true = keep flagging)
   * @param callable(string, string): bool|null $file_in_scope path+source scope gate
   * @return list<array{file: string, line: int, problem: string}>
   */
  private static function grep_sources(
    string $src_dir,
    string $needle,
    ?callable $line_ok,
    string $problem,
    ?callable $file_in_scope = null
  ): array {
    $real = realpath($src_dir);
    if ($real === false) {
      return [];
    }

    $violations = [];
    $files = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS),
    );

    foreach ($files as $file) {
      if ($file->getExtension() !== 'php') {
        continue;
      }

      $path = $file->getPathname();
      $source = (string) file_get_contents($path);
      if (!str_contains($source, $needle)) {
        continue;
      }
      if ($file_in_scope !== null && !$file_in_scope($path, $source)) {
        continue;
      }

      foreach (explode("\n", $source) as $i => $line) {
        if (!str_contains($line, $needle)) {
          continue;
        }
        if ($line_ok !== null && !$line_ok($line)) {
          continue;
        }
        $violations[] = ['file' => $path, 'line' => $i + 1, 'problem' => $problem];
      }
    }

    return $violations;
  }

  // ── the codec's law, as reflection ───────────────────────────────────

  private static function schema_problem(ReflectionParameter $param): ?string {
    $type = $param->getType();

    if ($type === null) {
      return 'no declared type — the ctor IS the wire schema; a schema-less param cannot round-trip';
    }

    if (!$type instanceof ReflectionNamedType) {
      return 'union/intersection type — revive() only coerces named types, this would pass through raw';
    }

    if ($type->isBuiltin()) {
      return in_array($type->getName(), ['int', 'float', 'string', 'bool', 'array'], true)
        ? null
        : sprintf('builtin "%s" is not publishable — the codec knows scalars and arrays only', $type->getName());
    }

    $t = $type->getName();

    if (is_a($t, BackedEnum::class, true)) {
      return null;
    }

    if (is_a($t, DateTimeInterface::class, true)) {
      // revive() always constructs a DateTimeImmutable; the declared type must accept one.
      return is_a(DateTimeImmutable::class, $t, true)
        ? null
        : sprintf('%s cannot hold the DateTimeImmutable revive() constructs — declare DateTimeImmutable (or the interface)', $t);
    }

    return sprintf(
      'entity/object param (%s) throws NonReversibleValue at first publish — '
      . 'carry the id and let the consumer rehydrate',
      $t,
    );
  }

  // ── discovery ─────────────────────────────────────────────────────────

  /** @return list<class-string> every class declared under $src_dir */
  private static function classes_in(string $src_dir): array {
    $real = realpath($src_dir);
    if ($real === false) {
      return [];
    }

    $classes = [];
    $files = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS),
    );

    foreach ($files as $file) {
      if ($file->getExtension() !== 'php') {
        continue;
      }

      // Load only files with a checked integration or touches surface.
      // Consumer src is full of classes that parse only inside WP; forcing
      // unrelated files through the autoloader can fatal the scan.
      $source = (string) file_get_contents($file->getPathname());
      if (!str_contains($source, 'Integration') && !str_contains($source, 'Touches')) {
        continue;
      }

      $declared = self::declared_in_source($source);

      // PSR-4 covers one-class-per-file; a file declaring several classes
      // (fixtures, grouped fakes) needs loading directly. Guarded: a
      // relevant-looking file that still can't parse outside WP is skipped,
      // not fatal (consumer suites run with WP loaded; the dry-run may not).
      try {
        if (array_filter($declared, static fn (string $c) => !class_exists($c))) {
          require_once $file->getPathname();
        }
      } catch (\Throwable) {
        continue;
      }

      foreach ($declared as $class) {
        if (class_exists($class, false)) {
          $classes[] = $class;
        }
      }
    }

    return $classes;
  }

  /** @return list<string> FQCNs declared in one source string (token scan, no execution) */
  private static function declared_in_source(string $source): array {
    $tokens = token_get_all($source);
    $namespace = '';
    $classes = [];

    foreach ($tokens as $i => $token) {
      if (!is_array($token)) {
        continue;
      }

      if ($token[0] === T_NAMESPACE) {
        for ($j = $i + 1; $j < count($tokens); $j++) {
          if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_NAME_QUALIFIED, T_STRING], true)) {
            $namespace = $tokens[$j][1];
            break;
          }
          if ($tokens[$j] === ';' || $tokens[$j] === '{') {
            break;
          }
        }
      }

      if ($token[0] === T_CLASS) {
        // skip ::class resolutions and anonymous classes
        $prev = self::prev_meaningful($tokens, $i);
        if (is_array($prev) && $prev[0] === T_DOUBLE_COLON) {
          continue;
        }
        for ($j = $i + 1; $j < count($tokens); $j++) {
          if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
            $classes[] = ($namespace === '' ? '' : $namespace . '\\') . $tokens[$j][1];
            break;
          }
          if (!is_array($tokens[$j]) && trim((string) $tokens[$j]) !== '') {
            break; // anonymous class or syntax we don't scan
          }
        }
      }
    }

    return $classes;
  }

  /** @param list<array{0: int, 1: string, 2: int}|string> $tokens */
  private static function prev_meaningful(array $tokens, int $i): mixed {
    for ($j = $i - 1; $j >= 0; $j--) {
      if (!is_array($tokens[$j]) || !in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
        return $tokens[$j];
      }
    }
    return null;
  }

  /**
   * @param ReflectionClass<object> $ref
   * @param class-string $trait
   */
  private static function uses_trait(ReflectionClass $ref, string $trait): bool {
    foreach (self::all_traits($ref) as $used) {
      if ($used === $trait) {
        return true;
      }
    }
    return false;
  }

  /**
   * Traits of the class, its ancestors, and traits-of-traits.
   *
   * @param ReflectionClass<object> $ref
   * @return array<int, class-string>
   */
  private static function all_traits(ReflectionClass $ref): array {
    $traits = [];
    $current = $ref;
    while ($current !== false) {
      foreach ($current->getTraitNames() as $name) {
        $traits = array_merge($traits, [$name], self::all_traits(new ReflectionClass($name)));
      }
      $current = $current->getParentClass();
    }
    return array_unique($traits);
  }
}
