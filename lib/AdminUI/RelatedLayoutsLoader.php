<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\AdminUI;

use Ibexa\Contracts\Core\Repository\Values\Content\Location;
use Netgen\Layouts\API\Service\LayoutService;
use Netgen\Layouts\API\Values\Layout\Layout;
use Netgen\Layouts\Ibexa\Persistence\LayoutUsageLoader;
use Symfony\Component\Uid\Uuid;

use function array_map;

final class RelatedLayoutsLoader
{
    public function __construct(
        private LayoutService $layoutService,
        private LayoutUsageLoader $layoutUsageLoader,
    ) {}

    /**
     * Returns all layouts related to provided location and its content, sorted by name.
     *
     * Related layout is a layout where the location or its content are referenced by
     * a manual item in one of the block collections.
     *
     * @return \Netgen\Layouts\API\Values\Layout\Layout[]
     */
    public function loadRelatedLayouts(Location $location): array
    {
        return array_map(
            fn (string $layoutUuid): Layout => $this->layoutService->loadLayout(Uuid::fromString($layoutUuid)),
            $this->layoutUsageLoader->loadRelatedLayoutUuids($location->id, $location->contentInfo->id),
        );
    }
}
