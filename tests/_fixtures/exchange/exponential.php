<?php

declare(strict_types=1);

/*
 * Runs in the directory of an Exponential installation which has Exponential Layouts, with its kernel. Reads a list of
 * operations from the standard input, [[name, arguments], ...], and prints the list of their results as JSON after the
 * word RESULT.
 *
 * Everything is written and read with the classes of the extension: https://github.com/se7enxweb/explayouts
 */

require_once 'autoload.php';

$script = eZScript::instance(
    [
        'description' => 'The Exponential side of the tests of layouts in one database',
        'use-session' => false,
        'use-modules' => true,
        'use-extensions' => true,
    ],
);
$script->startup();
$script->initialize();

$createBlocks = static function (array $blocks, expLayoutsZone $zone, int $parentId, string $placeholder) use (&$createBlocks): array {
    $ids = [];
    foreach ($blocks as $position => $values) {
        $block = expLayoutsBlock::create((int) $zone->attribute('id'), (int) $zone->attribute('layout_id'), $values['definition'], $values['name']);
        $block->setAttribute('view_type', $values['view_type']);
        $block->setAttribute('item_view_type', 'standard');
        $block->setAttribute('position', $position);
        $block->setAttribute('parent_id', $parentId);
        $block->setAttribute('placeholder', $placeholder);
        $block->store();
        $blockId = (int) $block->attribute('id');
        $ids[$values['name']] = $blockId;

        foreach ($values['parameters'] ?? [] as $name => $value) {
            expLayoutsBlockParameter::set($blockId, $name, $value);
        }

        foreach ($values['translations'] ?? [] as $language => $parameters) {
            foreach ($parameters as $name => $value) {
                expLayoutsBlockParameterTranslation::set($blockId, $name, $language, $value, \md5($values['parameters'][$name]));
            }
        }

        if (isset($values['collection'])) {
            $collection = expLayoutsCollection::create($blockId, isset($values['collection']['query']) ? 'dynamic' : 'manual');
            $collection->setAttribute('offset_value', $values['collection']['offset'] ?? 0);
            $collection->setAttribute('limit_value', $values['collection']['limit'] ?? 0);
            $collection->store();
            $collectionId = (int) $collection->attribute('id');

            foreach ($values['collection']['items'] ?? [] as $locationId) {
                expLayoutsCollectionItem::create($collectionId, $locationId, 'ez_location')->store();
            }

            if (isset($values['collection']['query'])) {
                [$type, $parameters] = $values['collection']['query'];
                expLayoutsCollectionQuery::set($collectionId, $type, \json_encode($parameters, \JSON_THROW_ON_ERROR));
            }
        }

        foreach ($values['children'] ?? [] as $childPlaceholder => $children) {
            $ids += $createBlocks($children, $zone, $blockId, $childPlaceholder);
        }
    }

    return $ids;
};

$readCollection = static function (int $blockId): ?array {
    $collection = expLayoutsCollection::fetchByBlock($blockId);
    if (!$collection instanceof expLayoutsCollection) {
        return null;
    }

    $collectionId = (int) $collection->attribute('id');
    $query = expLayoutsCollectionQuery::fetchByCollection($collectionId);

    return [
        'type' => $collection->attribute('collection_type'),
        'offset' => (int) $collection->attribute('offset_value'),
        'limit' => (int) $collection->attribute('limit_value'),
        'items' => \array_map(
            static fn (expLayoutsCollectionItem $item): int => (int) $item->attribute('value_id'),
            expLayoutsCollectionItem::fetchByCollection($collectionId),
        ),
        'query' => $query instanceof expLayoutsCollectionQuery ?
            [$query->attribute('query_type'), \json_decode($query->attribute('parameters'), true, 512, \JSON_THROW_ON_ERROR)] :
            null,
    ];
};

$readBlocks = static function (array $blocks) use (&$readBlocks, $readCollection): array {
    $result = [];
    foreach ($blocks as $block) {
        $blockId = (int) $block->attribute('id');

        $translations = [];
        foreach (expLayoutsBlockParameterTranslation::fetchByBlock($blockId) as $translation) {
            $translations[$translation->attribute('language_code')][$translation->attribute('name')] = $translation->attribute('value');
        }

        $children = [];
        foreach (expLayoutsBlock::fetchChildren($blockId, (int) $block->attribute('status')) as $child) {
            $children[$child->attribute('placeholder')][] = $child;
        }

        $result[] = [
            'id' => $blockId,
            'uuid' => $block->attribute('uuid'),
            'definition' => $block->attribute('definition_identifier'),
            'view_type' => $block->attribute('view_type'),
            'name' => $block->attribute('name'),
            'parameters' => $block->parameters(),
            'translations' => $translations,
            'collection' => $readCollection($blockId),
            'children' => \array_map($readBlocks, $children),
        ];
    }

    return $result;
};

$fetchLayout = static function (int $id): expLayoutsLayout {
    $layout = expLayoutsLayout::fetch($id);
    if (!$layout instanceof expLayoutsLayout) {
        throw new RuntimeException("Exponential finds no layout {$id}");
    }

    return $layout;
};

$operations = [
    'setup' => static function (): array {
        $installation = expLayoutsMongoInstaller::install(eZSys::rootDir() . '/extension/explayouts/sql/mongodb/schema.json');

        if (!eZContentLanguage::fetchByLocale('ger-DE') instanceof eZContentLanguage) {
            eZContentLanguage::addLanguage('ger-DE', 'German');
        }

        return [
            'installation' => $installation['error'],
            'engine' => eZDB::instance()->databaseName(),
            'main_language' => expLayoutsLayout::siteMainLanguageCode(),
        ];
    },

    'createLayout' => static function (array $values) use ($createBlocks): array {
        $layout = expLayoutsLayout::create($values['identifier'], $values['name'], 'layout_2');
        $layout->setAttribute('shared', ($values['shared'] ?? false) ? 1 : 0);
        $layout->store();
        $layoutId = (int) $layout->attribute('id');

        $blockIds = [];
        foreach (['header', 'main'] as $position => $identifier) {
            $zone = expLayoutsZone::create($layoutId, $identifier);
            $zone->setAttribute('position', $position);
            if (isset($values['links'][$identifier])) {
                [$linkedLayoutId, $linkedZone] = $values['links'][$identifier];
                $zone->setAttribute('linked_layout_id', $linkedLayoutId);
                $zone->setAttribute('linked_zone_identifier', $linkedZone);
            }
            $zone->store();
            $blockIds += $createBlocks($values['zones'][$identifier] ?? [], $zone, 0, '');
        }

        if ($values['publish'] ?? true) {
            $layout->publish();
        }

        return ['id' => $layoutId, 'blocks' => $blockIds];
    },

    // Saves the block as the form of the administration does: only the parameters which the handler of the block has
    'editBlock' => static function (int $blockId, string $viewType, array $values): array {
        $block = expLayoutsBlock::fetch($blockId);
        if (!$block instanceof expLayoutsBlock) {
            throw new RuntimeException("Exponential finds no block {$blockId}");
        }

        $definition = $block->attribute('definition_identifier');
        if (!\in_array($viewType, expLayoutsBlockHandlerFactory::getBlockInfo($definition)['view_types'], true)) {
            throw new RuntimeException("The block {$definition} has no view type {$viewType}");
        }

        $block->setAttribute('view_type', $viewType);
        $block->store();

        $names = \array_keys(expLayoutsBlockHandlerFactory::get($definition)->getParameters());
        foreach ($names as $name) {
            expLayoutsBlockParameter::set($blockId, $name, $values[$name] ?? '');
        }

        return ['parameters' => $names];
    },

    'publishLayout' => static function (int $id) use ($fetchLayout): int {
        $layout = $fetchLayout($id);
        $layout->publish();

        return (int) $layout->attribute('id');
    },

    'readLayout' => static function (int $id) use ($fetchLayout, $readBlocks): array {
        $layout = $fetchLayout($id);
        $status = (int) $layout->attribute('status');

        $zones = [];
        foreach (expLayoutsZone::fetchByLayout($id, $status) as $zone) {
            $source = expLayoutsZone::resolveSource($zone);
            $zones[$zone->attribute('identifier')] = [
                'link' => $zone->isLinked() ? [(int) $zone->attribute('linked_layout_id'), $zone->attribute('linked_zone_identifier')] : null,
                'blocks' => $readBlocks(
                    \array_filter(
                        expLayoutsBlock::fetchByZone((int) $source->attribute('id'), (int) $source->attribute('status')),
                        static fn (expLayoutsBlock $block): bool => (int) $block->attribute('parent_id') === 0,
                    ),
                ),
            ];
        }

        return [
            'identifier' => $layout->attribute('identifier'),
            'name' => $layout->attribute('name'),
            'type' => $layout->attribute('layout_type'),
            'shared' => $layout->isShared(),
            'language' => $layout->attribute('main_language_code'),
            'status' => $status,
            'versions' => \count(expLayoutsHistory::versions($layout)),
            'zones' => $zones,
        ];
    },

    'createRule' => static function (int $layoutId, array $targets, array $conditions): int {
        $rule = expLayoutsRule::create($layoutId);
        $rule->store();
        $ruleId = (int) $rule->attribute('id');

        foreach ($targets as [$type, $value]) {
            expLayoutsRuleTarget::create($ruleId, $type, $value)->store();
        }

        foreach ($conditions as [$type, $value]) {
            expLayoutsRuleCondition::create($ruleId, $type, $value)->store();
        }

        return $ruleId;
    },

    'readRule' => static function (int $id): array {
        $rule = expLayoutsRule::fetch($id);
        if (!$rule instanceof expLayoutsRule) {
            throw new RuntimeException("Exponential finds no rule {$id}");
        }

        return [
            'layout' => (int) $rule->attribute('layout_id'),
            'enabled' => (int) $rule->attribute('enabled') === 1,
            'targets' => \array_map(
                static fn (expLayoutsRuleTarget $target): array => [$target->attribute('target_type'), $target->attribute('target_value')],
                $rule->targets(),
            ),
            'conditions' => \array_map(
                static fn (expLayoutsRuleCondition $condition): array => [$condition->attribute('condition_type'), $condition->attribute('condition_value')],
                $rule->conditions(),
            ),
        ];
    },

    // The ID of the layout a page gets, 0 if it gets none
    'resolve' => static function (string $path, string $siteAccess): int {
        $layout = expLayoutsResolver::resolveForSiteAccess($path, $siteAccess);

        return $layout instanceof expLayoutsLayout ? (int) $layout->attribute('id') : 0;
    },
];

$results = [];
foreach (\json_decode((string) \stream_get_contents(\STDIN), true, 512, \JSON_THROW_ON_ERROR) as [$name, $arguments]) {
    $results[] = $operations[$name](...$arguments);
}

echo "\nRESULT" . \json_encode($results, \JSON_THROW_ON_ERROR);

$script->shutdown();
