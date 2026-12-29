<?php

declare(strict_types=1);

namespace TangibleDDD\WordPress\Adapter;

/**
 * A wpdb query that failed through WpdbHostConnection. The code is the MySQL
 * error number when the mysqli handle was reachable (1062 for a duplicate
 * key), else 0.
 */
final class WpdbQueryFailed extends \RuntimeException {}
