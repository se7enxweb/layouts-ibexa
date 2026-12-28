<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Tests\Persistence;

use Doctrine\DBAL\Connection;
use Netgen\Layouts\Ibexa\Persistence\LayoutUsageLoader;
use Netgen\Layouts\Persistence\Storage\StorageSelector;
use Netgen\Layouts\Tests\Persistence\Exponential\TestCaseTrait;
use PHPUnit\Framework\TestCase;

use function file_get_contents;
use function json_encode;
use function preg_match_all;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * Creates the loader on top of a database with the tables of Exponential Layouts, of the platform, or of both.
 *
 * It uses the fixtures which come with the core package.
 */
abstract class LayoutUsageTestBase extends TestCase
{
    use TestCaseTrait;

    /**
     * ID of the content which the only component block of Exponential shows.
     */
    final protected const int EXPONENTIAL_CONTENT_ID = 205;

    private const string FIXTURES = __DIR__ . '/../../../vendor/se7enxweb/layouts-core/tests/_fixtures';

    protected function setUp(): void
    {
        $this->createExponentialDatabase();
        $this->dropPlatformTables();
    }

    protected function tearDown(): void
    {
        $this->dropPlatformTables();
        $this->closeExponentialDatabase();
    }

    final protected function getConnection(): Connection
    {
        return $this->databaseConnection;
    }

    final protected function createLoader(): LayoutUsageLoader
    {
        return new LayoutUsageLoader(
            $this->databaseConnection,
            new StorageSelector($this->gateway),
            $this->gateway,
            $this->createLayoutHandler(),
            $this->createBlockHandler(),
            $this->createCollectionHandler(),
        );
    }

    final protected function dropExponentialLayouts(): void
    {
        $this->databaseConnection->executeStatement('DROP TABLE explayouts_layout');
    }

    /**
     * Creates the tables of the platform without any rows.
     */
    final protected function createPlatformTables(): void
    {
        $this->executeStatements('schema', self::FIXTURES . '/schema');
    }

    /**
     * Creates the layouts of the platform from the fixtures: "My layout" uses content 42 as a component twice and
     * content 43 once, and "My other layout" uses content 42 once, and content 44 only in its draft.
     */
    final protected function createPlatformLayouts(): void
    {
        $this->createPlatformTables();
        $this->insertDatabaseFixtures(self::FIXTURES);

        $this->databaseConnection->delete('nglayouts_block_translation', ['locale' => 'hr']);

        foreach ([[31, 1, 'hero', 42], [32, 1, 'hero_small', 42], [35, 1, 'about', 43], [34, 1, 'hero', 42], [37, 0, 'hero', 44]] as [$blockId, $status, $viewType, $contentId]) {
            $key = ['id' => $blockId, 'status' => $status];
            $this->databaseConnection->update('nglayouts_block', ['definition_identifier' => 'ibexa_component_hero', 'view_type' => $viewType], $key);

            $key = ['block_id' => $blockId, 'status' => $status];
            $parameters = json_encode(['content_type_identifier' => 'hero', 'content' => $contentId], JSON_THROW_ON_ERROR);
            $this->databaseConnection->update('nglayouts_block_translation', ['parameters' => $parameters], $key);
        }

        // Collections 2 and 4 belong to "My layout", and collection 6 to "My other layout"
        foreach ([[4, 'ibexa_location', 142], [5, 'ibexa_content', 42], [10, 'ibexa_content', 43]] as [$itemId, $valueType, $value]) {
            $this->databaseConnection->update('nglayouts_collection_item', ['value_type' => $valueType, 'value' => (string) $value], ['id' => $itemId, 'status' => 1]);
        }
    }

    private function dropPlatformTables(): void
    {
        $schema = (string) file_get_contents(
            sprintf('%s/schema/schema.%s.sql', self::FIXTURES, $this->databaseServer),
        );

        preg_match_all('/^CREATE TABLE\W+(?:IF NOT EXISTS\W+)?(nglayouts_\w+)/m', $schema, $matches);

        // The tables refer to each other
        [$before, $cascade, $after] = match ($this->databaseServer) {
            'mysql' => ['SET FOREIGN_KEY_CHECKS = 0', '', 'SET FOREIGN_KEY_CHECKS = 1'],
            'sqlite' => ['PRAGMA foreign_keys = OFF', '', 'PRAGMA foreign_keys = ON'],
            default => ['SELECT 1', ' CASCADE', 'SELECT 1'],
        };

        $this->databaseConnection->executeStatement($before);
        foreach ($matches[1] as $tableName) {
            $this->databaseConnection->executeStatement('DROP TABLE IF EXISTS ' . $tableName . $cascade);
        }
        $this->databaseConnection->executeStatement($after);
    }
}
