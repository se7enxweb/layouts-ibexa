<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Search\Persistence\CriterionHandler;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\Expression\CompositeExpression;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion as IbexaCriterion;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriteriaConverter;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler;
use Netgen\Layouts\API\Values\Value;
use Netgen\Layouts\Ibexa\Persistence\LayoutUsageLoader;
use Netgen\Layouts\Ibexa\Search\Contracts\Criterion;

use function array_column;
use function array_map;
use function array_unique;
use function array_values;

class IsComponentUsed extends CriterionHandler
{
    public function __construct(
        Connection $connection,
        private LayoutUsageLoader $layoutUsageLoader,
    ) {
        parent::__construct($connection);
    }

    public function accept(IbexaCriterion $criterion): bool
    {
        return $criterion instanceof Criterion\IsComponentUsed;
    }

    public function handle(
        CriteriaConverter $converter,
        QueryBuilder $queryBuilder,
        IbexaCriterion $criterion,
        array $languageSettings,
    ): CompositeExpression|string {
        $isUsed = (bool) ($criterion->value[0] ?? true);

        // The functions used to read the parameters in the query exist only in MySQL and MariaDB
        if ($this->connection->getDatabasePlatform()->getName() !== 'mysql' || !$this->layoutUsageLoader->hasPlatformLayouts()) {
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
                $subSelect->expr()->and(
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
            ->setParameter('nglayouts_status', Value::STATUS_PUBLISHED, Types::INTEGER)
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

        if ($contentIds === []) {
            return $isUsed ? '1 = 0' : '1 = 1';
        }

        return $isUsed ?
            $queryBuilder->expr()->in('c.id', array_map('strval', $contentIds)) :
            $queryBuilder->expr()->notIn('c.id', array_map('strval', $contentIds));
    }
}
