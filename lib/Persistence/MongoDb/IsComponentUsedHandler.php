<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Persistence\MongoDb;

use Ibexa\Contracts\Core\Repository\Values\Content\Query\CriterionInterface;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Condition;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Context;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriterionHandler;
use Netgen\Layouts\Ibexa\Persistence\LayoutUsageLoader;
use Netgen\Layouts\Ibexa\Search\Contracts\Criterion\IsComponentUsed;

use function array_column;
use function array_unique;
use function array_values;

/**
 * Finds the components which are used in a published layout, or those which are not.
 *
 * @internal
 */
final class IsComponentUsedHandler implements CriterionHandler
{
    public function __construct(
        private LayoutUsageLoader $layoutUsageLoader,
    ) {}

    public function getCondition(CriterionInterface $criterion, Context $context): ?Condition
    {
        if (!$criterion instanceof IsComponentUsed) {
            return null;
        }

        $contentIds = array_values(array_unique(array_column($this->layoutUsageLoader->loadComponentBlocks(), 'content_id')));

        return (bool) ($criterion->value[0] ?? true) ?
            Condition::contentIn($contentIds) :
            new Condition(['id' => ['notIn' => $contentIds]]);
    }
}
