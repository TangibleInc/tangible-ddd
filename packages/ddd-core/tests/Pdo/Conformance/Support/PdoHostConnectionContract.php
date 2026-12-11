<?php

declare(strict_types=1);

namespace TangibleDDD\Core\Tests\Pdo\Conformance\Support;

use TangibleDDD\Conformance\HostConnectionContract;
use TangibleDDD\Defaults\Pdo\PdoConnection;
use TangibleDDD\Runtime\IHostConnection;

/** The IHostConnection contract on PdoConnection, in one prepare mode, on a database of its own. */
abstract class PdoHostConnectionContract extends HostConnectionContract {

  /** @var list<\PDO> */
  private static array $opened = [];

  abstract protected static function emulatePrepares(): bool;

  private static function database(): string {
    return 'ddd_w3_conf_hostconn_' . (static::emulatePrepares() ? 'emulated' : 'native');
  }

  public static function setUpBeforeClass(): void {
    parent::setUpBeforeClass();
    ConformanceDatabase::create(self::database());
  }

  public static function tearDownAfterClass(): void {
    ConformanceDatabase::drop(self::database(), array_map(
      static fn (\PDO $pdo): int => ConformanceDatabase::connectionId($pdo),
      self::$opened
    ));
    self::$opened = [];
    parent::tearDownAfterClass();
  }

  protected function connection(): IHostConnection {
    $pdo = ConformanceDatabase::connect(self::database(), static::emulatePrepares());
    self::$opened[] = $pdo;
    return new PdoConnection($pdo);
  }
}
