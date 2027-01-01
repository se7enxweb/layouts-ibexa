<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Tests\Persistence;

use Ibexa\Core\Persistence\Doctrine\JoinedTablesTracker;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriteriaConverter;
use Netgen\Layouts\Ibexa\Persistence\LayoutUsageLoader;
use Netgen\Layouts\Ibexa\Search\Contracts\Criterion\IsComponentUsed as IsComponentUsedCriterion;
use Netgen\Layouts\Ibexa\Search\Persistence\CriterionHandler\IsComponentUsed;
use Netgen\Layouts\Persistence\Exponential\Gateway;
use Netgen\Layouts\Persistence\Exponential\LayoutTypeFilter;
use Netgen\Layouts\Persistence\Exponential\SqlRowStorage;
use Netgen\Layouts\Persistence\Handler\BlockHandlerInterface;
use Netgen\Layouts\Persistence\Handler\CollectionHandlerInterface;
use Netgen\Layouts\Persistence\Handler\LayoutHandlerInterface;
use Netgen\Layouts\Persistence\Storage\StorageSelector;
use Netgen\Layouts\Tests\Persistence\Doctrine\DatabaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_key_first;
use function array_keys;
use function array_map;
use function count;
use function explode;
use function implode;
use function intval;
use function preg_match_all;
use function range;
use function sort;
use function sprintf;
use function strval;

/**
 * The searches in the tables of the platform alone, on every database.
 */
#[CoversClass(LayoutUsageLoader::class)]
#[CoversClass(IsComponentUsed::class)]
final class PlatformLayoutsTest extends TestCase
{
    use DatabaseTrait;

    private const string LAYOUT_UUID = '81168ed3-86f9-55ea-b153-101f96f2c136';

    protected function setUp(): void
    {
        $this->createDatabase();

        // The contents have the IDs of blocks, because the search reads the table of the blocks here
        $this->databaseConnection->delete('nglayouts_block_translation', ['locale' => 'hr']);
        foreach ([31 => 31, 35 => 35] as $blockId => $contentId) {
            $this->databaseConnection->update('nglayouts_block', ['definition_identifier' => 'ibexa_component_hero'], ['id' => $blockId, 'status' => 1]);
            $this->databaseConnection->update(
                'nglayouts_block_translation',
                ['parameters' => sprintf('{"content": %d}', $contentId)],
                ['block_id' => $blockId, 'status' => 1],
            );
        }

        // One of the values is no number
        foreach ([[4, 'ibexa_location', '142'], [5, 'ibexa_content', '42'], [10, 'other', 'my-value']] as [$itemId, $valueType, $value]) {
            $this->databaseConnection->update('nglayouts_collection_item', ['value_type' => $valueType, 'value' => $value], ['id' => $itemId, 'status' => 1]);
        }
    }

    protected function tearDown(): void
    {
        $this->closeDatabase();
    }

    public function testComponentBlocks(): void
    {
        $contentIds = array_column($this->createLoader()->loadComponentBlocks(), 'content_id');
        sort($contentIds);

        self::assertSame([31, 35], $contentIds);
    }

    public function testRelatedLayouts(): void
    {
        self::assertSame([self::LAYOUT_UUID], $this->createLoader()->loadRelatedLayoutUuids(142, 1));
        self::assertSame([self::LAYOUT_UUID], $this->createLoader()->loadRelatedLayoutUuids(1, 42));
        self::assertSame([], $this->createLoader()->loadRelatedLayoutUuids(42, 142));
    }

    public function testFindContent(): void
    {
        $this->assertComponents([31, 35]);
    }

    /**
     * Oracle allows 1000 values in a list.
     */
    public function testFindContentWithMoreComponentsThanOneListTakes(): void
    {
        $this->copyComponentBlock([...range(1001, 2100), 32]);

        $this->assertComponents([31, 32, 35]);
    }

    protected function provideFixturesPath(): string
    {
        return __DIR__ . '/../../../vendor/se7enxweb/layouts-core/tests/_fixtures';
    }

    private function createLoader(): LayoutUsageLoader
    {
        $gateway = new Gateway(new SqlRowStorage($this->databaseConnection), new LayoutTypeFilter([]));

        return new LayoutUsageLoader(
            $this->databaseConnection,
            new StorageSelector($gateway, StorageSelector::STORAGE_PLATFORM),
            $gateway,
            self::createStub(LayoutHandlerInterface::class),
            self::createStub(BlockHandlerInterface::class),
            self::createStub(CollectionHandlerInterface::class),
        );
    }

    /**
     * @param int[] $expectedIds
     */
    private function assertComponents(array $expectedIds): void
    {
        $usedIds = $this->findContent(true);
        $unusedIds = $this->findContent(false);

        self::assertSame($expectedIds, $usedIds);

        $allIds = [...$usedIds, ...$unusedIds];
        sort($allIds);
        self::assertSame(
            array_map(intval(...), $this->databaseConnection->fetchFirstColumn('SELECT id FROM nglayouts_block WHERE status = 1 ORDER BY id')),
            $allIds,
        );
    }

    /**
     * @return int[]
     */
    private function findContent(bool $isUsed): array
    {
        $query = $this->databaseConnection->createQueryBuilder();
        $condition = new IsComponentUsed($this->databaseConnection, new JoinedTablesTracker(), $this->createLoader())->handle(
            new CriteriaConverter(),
            $query,
            new IsComponentUsedCriterion($isUsed),
            [],
        );

        preg_match_all('/\([\d, ]+\)/', $condition, $lists);
        foreach ($lists[0] as $list) {
            self::assertLessThanOrEqual(1000, count(explode(',', $list)));
        }

        $query->select('c.id')->from('nglayouts_block', 'c')->where('c.status = 1')->andWhere($condition)->orderBy('c.id', 'ASC');

        return array_map(intval(...), $query->fetchFirstColumn());
    }

    /**
     * Adds a published component block for each content, as a copy of block 31.
     *
     * @param int[] $contentIds
     */
    private function copyComponentBlock(array $contentIds): void
    {
        $columnNames = [];
        foreach (['nglayouts_block', 'nglayouts_block_translation'] as $tableName) {
            $columnNames[$tableName] = array_map(strval(...), array_keys((array) $this->databaseConnection->fetchAssociative('SELECT * FROM ' . $tableName)));
        }

        $this->databaseConnection->beginTransaction();

        foreach ($contentIds as $contentId) {
            $blockId = 10000 + $contentId;
            $values = [
                'nglayouts_block' => ['id' => $blockId, 'uuid' => sprintf("'00000000-0000-4000-8000-%012d'", $contentId)],
                'nglayouts_block_translation' => ['block_id' => $blockId, 'parameters' => sprintf("'{\"content\": %d}'", $contentId)],
            ];

            foreach ($values as $tableName => $newValues) {
                $columns = $columnNames[$tableName];
                $this->databaseConnection->executeStatement(
                    sprintf(
                        'INSERT INTO %1$s (%2$s) SELECT %3$s FROM %1$s WHERE %4$s = 31 AND status = 1',
                        $tableName,
                        implode(', ', $columns),
                        implode(', ', array_map(static fn (string $column): string => (string) ($newValues[$column] ?? $column), $columns)),
                        array_key_first($newValues),
                    ),
                );
            }
        }

        $this->databaseConnection->commit();
    }
}
