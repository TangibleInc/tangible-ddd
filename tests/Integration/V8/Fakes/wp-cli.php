<?php

declare(strict_types=1);

/**
 * The parts of WP-CLI that DDD_Command prints through, for running a command
 * inside the integration suite. error() throws where WP-CLI would exit.
 */

namespace {
  if (!class_exists('WP_CLI')) {
    final class WP_CLI {
      /** @var list<string> */
      public static array $lines = [];

      /** @var list<array<string, mixed>> */
      public static array $rows = [];

      public static function success(string $message): void {
        self::$lines[] = "Success: $message";
      }

      public static function log(string $message): void {
        self::$lines[] = $message;
      }

      public static function warning(string $message): void {
        self::$lines[] = "Warning: $message";
      }

      public static function error(string $message): never {
        throw new \RuntimeException("Error: $message");
      }
    }
  }
}

namespace WP_CLI\Utils {
  if (!function_exists('WP_CLI\Utils\format_items')) {
    /** @param array<string, mixed> $assoc_args */
    function get_flag_value(array $assoc_args, string $flag, mixed $default = null): mixed {
      return $assoc_args[$flag] ?? $default;
    }

    /** @param list<array<string, mixed>> $items */
    function format_items(string $format, array $items, array $fields): void {
      \WP_CLI::$rows = array_map(static fn (array $row) => array_intersect_key($row, array_flip($fields)), $items);
    }
  }
}
