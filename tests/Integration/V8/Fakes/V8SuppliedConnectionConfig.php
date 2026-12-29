<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Integration\V8\Fakes;

use TangibleDDD\Infra\IDDDConfig;
use TangibleDDD\Infra\IProvidesHostConnection;
use TangibleDDD\Runtime\IHostConnection;

/** The `ddd8it` consumer's names, with the connection it supplies for its outbox. */
final class V8SuppliedConnectionConfig implements IDDDConfig, IProvidesHostConnection {

  public function __construct(private readonly IDDDConfig $names, private readonly IHostConnection $connection) {}

  public function host_connection(): IHostConnection {
    return $this->connection;
  }

  public function prefix(): string {
    return $this->names->prefix();
  }

  public function table(string $name): string {
    return $this->names->table($name);
  }

  public function hook(string $name): string {
    return $this->names->hook($name);
  }

  public function as_group(string $name): string {
    return $this->names->as_group($name);
  }

  public function option(string $name): string {
    return $this->names->option($name);
  }

  public function domain_action(string $event_name): string {
    return $this->names->domain_action($event_name);
  }

  public function integration_action(string $event_name): string {
    return $this->names->integration_action($event_name);
  }

  public function version(): string {
    return $this->names->version();
  }
}
