<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Tests\Persistence\MongoDb;

use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use Ibexa\DoctrineSchema\MongoDb\SchemaInstaller;
use Netgen\Layouts\Ibexa\Persistence\MongoDb\Collections;
use Netgen\Layouts\Ibexa\Persistence\MongoDb\RowStorage;
use RuntimeException;

use function count;
use function getenv;
use function implode;
use function is_string;
use function str_contains;

/**
 * The database in the environment variable MONGODB_URL, a replica set. Everything in it is deleted.
 */
final class MongoDbDatabase
{
    private static bool $isInstalled = false;

    private function __construct(
        public readonly Connection $connection,
        public readonly CollectionDefinitions $definitions,
        public readonly IdGenerator $idGenerator,
        public readonly RowStorage $rowStorage,
        public readonly Storage $storage,
    ) {}

    public static function isConfigured(): bool
    {
        return self::getUrl() !== null;
    }

    /**
     * @param string $program Programs with different names have connections of their own
     */
    public static function open(string $program = 'tests'): self
    {
        $url = self::getUrl() ?? throw new RuntimeException('The environment variable MONGODB_URL names no server');
        $database = self::connect($url . (str_contains($url, '?') ? '&' : '?') . 'appName=' . $program);

        if (!self::$isInstalled) {
            $database->connection->runOutsideTransaction(['dropDatabase' => 1]);

            $messages = new SchemaInstaller($database->connection, $database->definitions)->install();
            if (count($messages) > 0) {
                throw new RuntimeException(implode("\n", $messages));
            }

            self::$isInstalled = true;
        }

        return $database;
    }

    /**
     * Changes nothing in the database.
     */
    public static function connect(string $url): self
    {
        $connection = new Connection(ConnectionSettings::fromUrl($url));
        $definitions = new CollectionDefinitions(new Collections()->getCollections());
        $idGenerator = new IdGenerator($connection, 1);
        $storage = new Storage($connection, $definitions, $idGenerator, new ExponentialNames());

        return new self($connection, $definitions, $idGenerator, new RowStorage($storage, $definitions), $storage);
    }

    private static function getUrl(): ?string
    {
        $url = getenv('MONGODB_URL');

        return is_string($url) && $url !== '' ? $url : null;
    }
}
