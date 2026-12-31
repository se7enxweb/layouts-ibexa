<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use JsonException;
use Netgen\Layouts\Persistence\Exponential\Gateway;
use Netgen\Layouts\Persistence\Handler\BlockHandlerInterface;
use Netgen\Layouts\Persistence\Handler\CollectionHandlerInterface;
use Netgen\Layouts\Persistence\Handler\LayoutHandlerInterface;
use Netgen\Layouts\Persistence\Storage\StorageSelector;
use Netgen\Layouts\Persistence\Values\Status;

use function array_column;
use function in_array;
use function json_decode;
use function str_starts_with;

use const JSON_THROW_ON_ERROR;

/**
 * Finds the published layouts which use the content, in the tables selected with the "netgen_layouts.storage" option.
 *
 * Nothing is found if none of the tables hold a layout, or if there are no tables at all.
 *
 * @internal
 */
final class LayoutUsageLoader
{
    private const string COMPONENT_PREFIX = 'ibexa_component_';

    public function __construct(
        private Connection $databaseConnection,
        private StorageSelector $storageSelector,
        private Gateway $exponentialGateway,
        private LayoutHandlerInterface $layoutHandler,
        private BlockHandlerInterface $blockHandler,
        private CollectionHandlerInterface $collectionHandler,
    ) {}

    /**
     * Returns if the layouts are in the tables of the platform.
     */
    public function hasPlatformLayouts(): bool
    {
        return !$this->storageSelector->useExponential() && $this->exponentialGateway->hasPlatformLayouts();
    }

    /**
     * Returns the data of all component blocks which have the content selected.
     *
     * @return array<int, array{content_id: int, view_type: string, layout_uuid: string, layout_name: string}>
     */
    public function loadComponentBlocks(): array
    {
        if ($this->storageSelector->useExponential()) {
            return $this->loadExponentialComponentBlocks();
        }

        return $this->exponentialGateway->hasPlatformLayouts() ? $this->loadPlatformComponentBlocks() : [];
    }

    /**
     * Returns the UUIDs of all layouts in which the location or its content are a manual item of a block,
     * sorted by the name of the layout.
     *
     * @return string[]
     */
    public function loadRelatedLayoutUuids(int $locationId, int $contentId): array
    {
        if ($this->storageSelector->useExponential()) {
            return $this->loadExponentialRelatedLayoutUuids($locationId, $contentId);
        }

        return $this->exponentialGateway->hasPlatformLayouts() ?
            $this->loadPlatformRelatedLayoutUuids($locationId, $contentId) :
            [];
    }

    /**
     * @return array<int, array{content_id: int, view_type: string, layout_uuid: string, layout_name: string}>
     */
    private function loadExponentialComponentBlocks(): array
    {
        $componentBlocks = [];

        foreach ($this->layoutHandler->loadAllLayouts() as $layout) {
            foreach ($this->blockHandler->loadLayoutBlocks($layout) as $block) {
                $contentId = (int) ($block->parameters[$block->mainLocale]['content'] ?? 0);

                if ($contentId > 0 && str_starts_with($block->definitionIdentifier, self::COMPONENT_PREFIX)) {
                    $componentBlocks[] = [
                        'content_id' => $contentId,
                        'view_type' => $block->viewType,
                        'layout_uuid' => $layout->uuid,
                        'layout_name' => $layout->name,
                    ];
                }
            }
        }

        return $componentBlocks;
    }

    /**
     * @return array<int, array{content_id: int, view_type: string, layout_uuid: string, layout_name: string}>
     */
    private function loadPlatformComponentBlocks(): array
    {
        $query = $this->databaseConnection->createQueryBuilder();
        $query->select('b.view_type, bt.parameters, l.uuid as layout_uuid, l.name as layout_name')
            ->from('nglayouts_block', 'b')
            ->innerJoin(
                'b',
                'nglayouts_block_translation',
                'bt',
                (string) $query->expr()->and(
                    $query->expr()->eq('b.id', 'bt.block_id'),
                    $query->expr()->eq('b.status', 'bt.status'),
                ),
            )
            ->innerJoin(
                'b',
                'nglayouts_layout',
                'l',
                (string) $query->expr()->and(
                    $query->expr()->eq('b.layout_id', 'l.id'),
                    $query->expr()->eq('b.status', 'l.status'),
                ),
            )
            ->where(
                $query->expr()->and(
                    $query->expr()->eq('b.status', ':status'),
                    $query->expr()->like('b.definition_identifier', ':definition_identifier'),
                ),
            )
            ->setParameter('status', Status::Published->value, Types::INTEGER)
            ->setParameter('definition_identifier', self::COMPONENT_PREFIX . '%', Types::STRING);

        $componentBlocks = [];

        foreach ($query->fetchAllAssociative() as $dataRow) {
            try {
                $decodedParameters = json_decode($dataRow['parameters'], true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }

            $componentBlocks[] = [
                'content_id' => (int) ($decodedParameters['content'] ?? 0),
                'view_type' => $dataRow['view_type'],
                'layout_uuid' => $dataRow['layout_uuid'],
                'layout_name' => $dataRow['layout_name'],
            ];
        }

        return $componentBlocks;
    }

    /**
     * @return string[]
     */
    private function loadExponentialRelatedLayoutUuids(int $locationId, int $contentId): array
    {
        $values = ['ibexa_location' => $locationId, 'ibexa_content' => $contentId];
        $layoutUuids = [];

        // The layouts are already sorted by name
        foreach ($this->layoutHandler->loadAllLayouts() as $layout) {
            foreach ($this->blockHandler->loadLayoutBlocks($layout) as $block) {
                foreach ($this->collectionHandler->loadCollections($block) as $collection) {
                    foreach ($this->collectionHandler->loadCollectionItems($collection) as $item) {
                        if (
                            isset($values[$item->valueType])
                            && (int) $item->value === $values[$item->valueType]
                            && !in_array($layout->uuid, $layoutUuids, true)
                        ) {
                            $layoutUuids[] = $layout->uuid;
                        }
                    }
                }
            }
        }

        return $layoutUuids;
    }

    /**
     * @return string[]
     */
    private function loadPlatformRelatedLayoutUuids(int $locationId, int $contentId): array
    {
        $query = $this->databaseConnection->createQueryBuilder();

        $query->select('DISTINCT l.uuid, l.name')
            ->from('nglayouts_collection_item', 'ci')
            ->innerJoin(
                'ci',
                'nglayouts_block_collection',
                'bc',
                (string) $query->expr()->and(
                    $query->expr()->eq('bc.collection_id', 'ci.collection_id'),
                    $query->expr()->eq('bc.collection_status', 'ci.status'),
                ),
            )
            ->innerJoin(
                'bc',
                'nglayouts_block',
                'b',
                (string) $query->expr()->and(
                    $query->expr()->eq('b.id', 'bc.block_id'),
                    $query->expr()->eq('b.status', 'bc.block_status'),
                ),
            )
            ->innerJoin(
                'b',
                'nglayouts_layout',
                'l',
                (string) $query->expr()->and(
                    $query->expr()->eq('l.id', 'b.layout_id'),
                    $query->expr()->eq('l.status', 'b.status'),
                ),
            )
            ->where(
                $query->expr()->and(
                    $query->expr()->or(
                        $query->expr()->and(
                            $query->expr()->eq('ci.value_type', ':content_value_type'),
                            $query->expr()->eq('ci.value', ':content_id'),
                        ),
                        $query->expr()->and(
                            $query->expr()->eq('ci.value_type', ':location_value_type'),
                            $query->expr()->eq('ci.value', ':location_id'),
                        ),
                    ),
                    $query->expr()->eq('ci.status', ':status'),
                ),
            )
            ->orderBy('l.name', 'ASC')
            ->setParameter('status', Status::Published->value, Types::INTEGER)
            ->setParameter('content_value_type', 'ibexa_content', Types::STRING)
            ->setParameter('location_value_type', 'ibexa_location', Types::STRING)
            // The column has texts: SQL Server and Oracle would turn each of them into a number
            ->setParameter('content_id', $contentId, Types::STRING)
            ->setParameter('location_id', $locationId, Types::STRING);

        return array_column($query->fetchAllAssociative(), 'uuid');
    }
}
