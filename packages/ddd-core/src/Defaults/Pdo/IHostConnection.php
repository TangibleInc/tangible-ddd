<?php

declare(strict_types=1);

namespace TangibleDDD\Defaults\Pdo;

/**
 * The host connection as the PDO defaults name it. Every method and every
 * rule is TangibleDDD\Runtime\IHostConnection's; this name stays because the
 * PDO adapters and hosts built on 0.9.1 to 0.9.3 type against it.
 *
 * A connection that only implements the Runtime port works with the
 * WordPress outbox but not with the Defaults\Pdo stores, which still accept
 * this narrower name.
 */
interface IHostConnection extends \TangibleDDD\Runtime\IHostConnection {}
