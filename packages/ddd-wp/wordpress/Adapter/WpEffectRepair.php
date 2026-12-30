<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Adapter;

use TangibleDDD\IncorrectUsage;
use TangibleDDD\Infra\IDDDConfig;

/**
 * The `invalidate` repair of the operator view's effect layer
 * (`wp ddd ops --invalidate=<key>`). It holds the effect's lock, so it cannot
 * take the stored result from under a worker that is recording it.
 */
final class WpEffectRepair {

  public function __construct(private readonly IDDDConfig $config) {}

  /** @return bool false when there is no stored result for the key */
  public function invalidate(string $key, string $reason): bool {
    if (!WpSchema::is_v14($this->config)) {
      throw new IncorrectUsage("Consumer '{$this->config->prefix()}' has no effect journal (schema v14 not installed).");
    }
    $journal = new WpdbEffectJournal($this->config);
    return (new WpEffectLock($this->config))->hold($key, static function () use ($journal, $key, $reason): bool {
      if ($journal->find_entry($key) === null) {
        return false;
      }
      $journal->invalidate($key, $reason);
      return true;
    });
  }
}
