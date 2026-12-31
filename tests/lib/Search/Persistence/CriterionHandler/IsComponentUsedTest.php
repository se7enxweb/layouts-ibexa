<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Tests\Search\Persistence\CriterionHandler;

use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion\ContentId;
use Ibexa\Core\Persistence\Doctrine\JoinedTablesTracker;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriteriaConverter;
use Netgen\Layouts\Ibexa\Search\Contracts\Criterion\IsComponentUsed as IsComponentUsedCriterion;
use Netgen\Layouts\Ibexa\Search\Persistence\CriterionHandler\IsComponentUsed;
use Netgen\Layouts\Ibexa\Tests\Persistence\LayoutUsageTestBase;
use PHPUnit\Framework\Attributes\CoversClass;

use function array_map;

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

        $query->where(
            new IsComponentUsed($this->getConnection(), new JoinedTablesTracker(), $this->createLoader())->handle(
                new CriteriaConverter(),
                $query,
                new IsComponentUsedCriterion($isUsed),
                [],
            ),
        );

        return array_map('intval', $this->getConnection()->fetchFirstColumn($query->getSQL(), $query->getParameters(), $query->getParameterTypes()));
    }
}
