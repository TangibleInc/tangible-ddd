<?php

declare(strict_types=1);

namespace TangibleDDD\Infra\Persistence\Shared;

use TangibleDDD\Domain\Exceptions\InvariantException;
use TangibleDDD\Domain\ValueObjects\Behaviours\BaseBehaviourConfig;
use TangibleDDD\Domain\ValueObjects\Behaviours\BehaviourExecutionResult;
use TangibleDDD\Domain\ValueObjects\Behaviours\IPlannedSagaBehaviour;
use TangibleDDD\IncorrectUsage;

/** A workflow cursor indexes these lists. Dropping one entry redirects work. */
final class WorkflowJson {

  /** @param array<BaseBehaviourConfig> $configs */
  public static function encode_configs(array $configs): string {
    $entries = [];
    foreach( $configs as $config ) {
      $entry = $config->to_json(false);
      if( $config instanceof IPlannedSagaBehaviour ) {
        if( !is_array($entry) && !$entry instanceof \stdClass ) {
          throw new IncorrectUsage('A planned config must serialize to an object');
        }
        $entry = (array) $entry;
        $entry['saga_plan'] = $config->saga_plan()->names;
      }
      $entries[] = $entry;
    }
    return json_encode($entries, JSON_THROW_ON_ERROR);
  }

  /** @return list<BaseBehaviourConfig> */
  public static function configs(int $id, string $json): array {
    return self::read($id, 'behaviour_configs', $json, BaseBehaviourConfig::class);
  }

  /** @return list<BehaviourExecutionResult> */
  public static function results(int $id, string $json): array {
    return self::read($id, 'behaviour_results', $json, BehaviourExecutionResult::class);
  }

  /**
   * @template T of BaseBehaviourConfig|BehaviourExecutionResult
   * @param class-string<T> $class
   * @return list<T>
   */
  private static function read(int $id, string $column, string $json, string $class): array {
    $entries = json_decode($json);
    if( !is_array($entries) ) {
      throw new InvariantException("Workflow $id requires a JSON list in $column");
    }
    $values = [];
    foreach( $entries as $index => $entry ) {
      $message = "Workflow $id cannot read $column at index $index";
      if( !$entry instanceof \stdClass || !is_string($entry->type ?? null) || $entry->type === '' ) {
        throw new InvariantException($message);
      }
      try {
        // A consumer decoder may add defaults to the object it receives.
        $stored = (array) $entry;
        $value = $class::from_json($entry);
        if( $value instanceof BaseBehaviourConfig && array_key_exists('saga_plan', $stored)
          && (!$value instanceof IPlannedSagaBehaviour || $stored['saga_plan'] !== $value->saga_plan()->names) ) {
          throw new InvariantException("$message (changed Saga plan)");
        }
        $values[] = $value;
      } catch( \InvalidArgumentException|\ValueError|\TypeError $e ) {
        throw new InvariantException($message, 0, $e);
      }
    }
    return $values;
  }
}
