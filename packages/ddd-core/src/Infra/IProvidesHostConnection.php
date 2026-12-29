<?php

namespace TangibleDDD\Infra;

use TangibleDDD\Runtime\IHostConnection;

/**
 * An optional capability of a consumer's config: the database connection the
 * consumer's own repositories write through.
 *
 * On WordPress the framework's outbox (OutboxRepository and WpdbOutboxStore)
 * writes through this connection instead of WordPress' own one, so a
 * consumer whose repositories use another connection (Doctrine over its own
 * PDO, for instance) gets its integration events committed and rolled back
 * with the command's transaction. A config that does not implement this
 * interface keeps WordPress' connection.
 *
 * The connection must reach WordPress' database: table names keep
 * the WordPress table prefix.
 *
 * Configs are usually built outside any container, at plugin bootstrap, so
 * host_connection() must be cheap and must not connect: return an adapter
 * that resolves the real connection when it is first used.
 */
interface IProvidesHostConnection {

  public function host_connection(): IHostConnection;
}
