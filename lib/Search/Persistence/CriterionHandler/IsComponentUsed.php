<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Search\Persistence\CriterionHandler;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\CriterionInterface;
use Ibexa\Core\Persistence\Doctrine\JoinedTablesTracker;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriteriaConverter;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler;
use Netgen\Layouts\Ibexa\Persistence\LayoutUsageLoader;
use Netgen\Layouts\Ibexa\Search\Contracts\Criterion;
use Netgen\Layouts\Persistence\Values\Status;

use function array_chunk;
use function array_column;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function strval;

final class IsComponentUsed extends CriterionHandler
{
    /**
     * Oracle allows 1000 values in a list.
     */
    private const int MAX_LIST_LENGTH = 1000;

    public function __construct(
        Connection $connection,
        JoinedTablesTracker $joinedTablesTracker,
        private LayoutUsageLoader $layoutUsageLoader,
    ) {
        parent::__construct($connection, $joinedTablesTracker);
    }

    public function accept(CriterionInterface $criterion): bool
    {
        return $criterion instanceof Criterion\IsComponentUsed;
    }

    /**
     * @param mixed[] $languageSettings
     */
    public function handle(
        CriteriaConverter $converter,
        QueryBuilder $queryBuilder,
        CriterionInterface $criterion,
        array $languageSettings,
    ): string {
        /** @var \Netgen\Layouts\Ibexa\Search\Contracts\Criterion\IsComponentUsed $criterion */
        $isUsed = (bool) ($criterion->value[0] ?? true);

        // The functions used to read the parameters in the query exist only in MySQL and MariaDB
        if (!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform || !$this->layoutUsageLoader->hasPlatformLayouts()) {
            return $this->matchContentIds($queryBuilder, $isUsed);
        }

        $subSelect = $this->connection->createQueryBuilder();
        $subSelect
            ->select('DISTINCT JSON_UNQUOTE(JSON_EXTRACT(parameters, "$.content"))')
            ->from('nglayouts_block', 'b')
            ->innerJoin(
                'b',
                'nglayouts_block_translation',
                'bt',
                (string) $subSelect->expr()->and(
                    $subSelect->expr()->eq('b.id', 'bt.block_id'),
                    $subSelect->expr()->eq('b.status', 'bt.status'),
                ),
            )
            ->where(
                $subSelect->expr()->and(
                    $subSelect->expr()->eq('b.status', ':nglayouts_status'),
                    $subSelect->expr()->like('b.definition_identifier', ':nglayouts_definition_identifier'),
                    $subSelect->expr()->isNotNull('JSON_EXTRACT(parameters, "$.content")'),
                ),
            );

        $queryBuilder
            ->setParameter('nglayouts_status', Status::Published->value, Types::INTEGER)
            ->setParameter('nglayouts_definition_identifier', 'ibexa_component_%', Types::STRING);

        if ($isUsed) {
            return $queryBuilder->expr()->in(
                'c.id',
                $subSelect->getSQL(),
            );
        }

        return $queryBuilder->expr()->notIn(
            'c.id',
            $subSelect->getSQL(),
        );
    }

    /**
     * Matches the components found by reading all component blocks.
     */
    private function matchContentIds(QueryBuilder $queryBuilder, bool $isUsed): string
    {
        $contentIds = array_values(array_unique(array_column($this->layoutUsageLoader->loadComponentBlocks(), 'content_id')));

        if (count($contentIds) === 0) {
            return $isUsed ? '1 = 0' : '1 = 1';
        }

        $expressions = array_map(
            static fn (array $ids): string => $isUsed ?
                $queryBuilder->expr()->in('c.id', array_map(strval(...), $ids)) :
                $queryBuilder->expr()->notIn('c.id', array_map(strval(...), $ids)),
            array_chunk($contentIds, self::MAX_LIST_LENGTH),
        );

        return (string) ($isUsed ?
            $queryBuilder->expr()->or(...$expressions) :
            $queryBuilder->expr()->and(...$expressions));
    }
}
