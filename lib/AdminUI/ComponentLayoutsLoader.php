<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\AdminUI;

use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Netgen\Layouts\API\Service\LayoutService;
use Netgen\Layouts\Ibexa\Persistence\LayoutUsageLoader;
use Symfony\Component\Uid\Uuid;

use function array_column;
use function array_key_exists;
use function array_merge;
use function count;

final class ComponentLayoutsLoader
{
    public function __construct(
        private LayoutService $layoutService,
        private LayoutUsageLoader $layoutUsageLoader,
    ) {}

    /**
     * Returns all layouts in which the provided content is used as a component, sorted by name.
     *
     * @return array<string, array{
     *     layout?: \Netgen\Layouts\API\Values\Layout\Layout,
     *     uuid: string,
     *     name: string,
     *     view_types: string[]
     * }>
     */
    public function loadComponentLayouts(ContentInfo $contentInfo): array
    {
        $layoutsData = $this->loadLayoutsData();

        if (!array_key_exists($contentInfo->id, $layoutsData)) {
            return [];
        }

        $componentData = $layoutsData[$contentInfo->id];

        foreach ($componentData['layouts'] as $uuid => $layoutData) {
            $componentData['layouts'][$uuid]['layout'] = $this->layoutService->loadLayout(Uuid::fromString($uuid));
        }

        return $componentData['layouts'];
    }

    /**
     * @return array<int, array{
     *     layouts: array<string, array{
     *         uuid: string,
     *         name: string,
     *         view_types: string[]
     *     }>,
     *     count: int
     * }>
     */
    public function loadLayoutsData(): array
    {
        $layoutsData = [];

        foreach ($this->layoutUsageLoader->loadComponentBlocks() as $componentBlock) {
            $contentId = $componentBlock['content_id'];
            $layoutUuid = $componentBlock['layout_uuid'];

            $layoutsData[$contentId]['layouts'][$layoutUuid] ??= [
                'uuid' => $layoutUuid,
                'name' => $componentBlock['layout_name'],
                'view_types' => [],
            ];

            $layoutsData[$contentId]['layouts'][$layoutUuid]['view_types'][] = $componentBlock['view_type'];
        }

        foreach ($layoutsData as $componentId => $componentData) {
            $layoutsData[$componentId]['count'] = count(array_merge(...array_column($componentData['layouts'], 'view_types')));
        }

        return $layoutsData;
    }
}
