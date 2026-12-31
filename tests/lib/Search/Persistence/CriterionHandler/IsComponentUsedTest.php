<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Tests\Search\Persistence\CriterionHandler;

use Doctrine\DBAL\Query\QueryBuilder;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion\ContentId;
use Ibexa\Core\Persistence\Doctrine\JoinedTablesTracker;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriteriaConverter;
use Netgen\Layouts\Ibexa\Search\Contracts\Criterion\IsComponentUsed as IsComponentUsedCriterion;
use Netgen\Layouts\Ibexa\Search\Persistence\CriterionHandler\IsComponentUsed;
use Netgen\Layouts\Ibexa\Tests\Persistence\LayoutUsageTestBase;
use Netgen\Layouts\Persistence\Doctrine\Schema\LayoutsTables;
use PHPUnit\Framework\Attributes\CoversClass;

use function array_key_first;
use function array_map;
use function count;
use function explode;
use function implode;
use function preg_match_all;
use function range;
use function sprintf;

#[CoversClass(IsComponentUsed::class)]
final class IsComponentUsedTest extends LayoutUsageTestBase
{
    public function testAccept(): void
    {
        $handler = new IsComponentUsed($this->getConnection(), new JoinedTablesTracker(), $this->createLoader());

        self::assertTrue($handler->accept(new IsComponentUsedCriterion()));
        self::assertFalse($handler->accept(new ContentId(42)));
    }

    public function testPlatformLayouts(): void
    {
        $this->createPlatformLayouts();

        self::assertSame([42, 43], $this->findContent(true));
        self::assertSame([44, self::EXPONENTIAL_CONTENT_ID], $this->findContent(false));
    }

    /**
     * Oracle allows 1000 values in a list.
     */
    public function testMoreComponentsThanOneListTakes(): void
    {
        $this->createPlatformLayouts();
        $this->copyComponentBlock(range(1001, 2100));
        $this->copyComponentBlock([44]);

        self::assertSame([42, 43, 44], $this->findContent(true));
        self::assertSame([self::EXPONENTIAL_CONTENT_ID], $this->findContent(false));

        foreach ([true, false] as $isUsed) {
            preg_match_all('/\([\d, ]+\)/', $this->getCondition($this->getConnection()->createQueryBuilder(), $isUsed), $lists);

            foreach ($lists[0] as $list) {
                self::assertLessThanOrEqual(1000, count(explode(',', $list)));
            }
        }
    }

    public function testExponentialLayouts(): void
    {
        self::assertSame([self::EXPONENTIAL_CONTENT_ID], $this->findContent(true));
        self::assertSame([42, 43, 44], $this->findContent(false));
    }

    public function testWithoutAnyTables(): void
    {
        $this->dropExponentialLayouts();

        self::assertSame([], $this->findContent(true));
        self::assertSame([42, 43, 44, self::EXPONENTIAL_CONTENT_ID], $this->findContent(false));
    }

    /**
     * @return int[]
     */
    private function findContent(bool $isUsed): array
    {
        $this->getConnection()->executeStatement('DELETE FROM ezcontentobject WHERE id <> ' . self::EXPONENTIAL_CONTENT_ID);
        foreach ([42, 43, 44] as $contentId) {
            $this->getConnection()->insert('ezcontentobject', ['id' => $contentId, 'remote_id' => 'content-' . $contentId]);
        }

        $query = $this->getConnection()->createQueryBuilder();
        $query->select('c.id')->from('ezcontentobject', 'c')->orderBy('c.id', 'ASC');

        $query->where($this->getCondition($query, $isUsed));

        return array_map('intval', $this->getConnection()->fetchFirstColumn($query->getSQL(), $query->getParameters(), $query->getParameterTypes()));
    }

    private function getCondition(QueryBuilder $query, bool $isUsed): string
    {
        return new IsComponentUsed($this->getConnection(), new JoinedTablesTracker(), $this->createLoader())->handle(
            new CriteriaConverter(),
            $query,
            new IsComponentUsedCriterion($isUsed),
            [],
        );
    }

    /**
     * Adds a published component block for each content, as a copy of block 31.
     *
     * @param int[] $contentIds
     */
    private function copyComponentBlock(array $contentIds): void
    {
        $connection = $this->getConnection();
        $connection->beginTransaction();

        foreach ($contentIds as $contentId) {
            $blockId = 10000 + $contentId;
            $values = [
                'nglayouts_block' => ['id' => $blockId, 'uuid' => sprintf("'00000000-0000-4000-8000-%012d'", $contentId)],
                'nglayouts_block_translation' => ['block_id' => $blockId, 'parameters' => sprintf("'{\"content\": %d}'", $contentId)],
            ];

            foreach ($values as $tableName => $newValues) {
                $columns = LayoutsTables::getColumnNames($tableName);
                $connection->executeStatement(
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

        $connection->commit();
    }
}
