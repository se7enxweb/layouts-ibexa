<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Tests\Persistence\Exchange;

use Netgen\Layouts\Ibexa\Persistence\MongoDb\RowStorage;
use Netgen\Layouts\Ibexa\Tests\Persistence\MongoDb\MongoDbDatabase;
use Netgen\Layouts\Persistence\Exponential\BlockSettings;
use Netgen\Layouts\Persistence\Exponential\ChangeNotifier;
use Netgen\Layouts\Persistence\Exponential\Gateway;
use Netgen\Layouts\Persistence\Exponential\Handler\LayoutHandler;
use Netgen\Layouts\Persistence\Exponential\Handler\LayoutResolverHandler;
use Netgen\Layouts\Persistence\Exponential\IdentifierMap;
use Netgen\Layouts\Persistence\Exponential\LayoutLoader;
use Netgen\Layouts\Persistence\Exponential\LayoutTypeFilter;
use Netgen\Layouts\Persistence\Exponential\LayoutVersions;
use Netgen\Layouts\Persistence\Exponential\LayoutWriter;
use Netgen\Layouts\Persistence\Exponential\LocaleMapper;
use Netgen\Layouts\Persistence\Exponential\ParameterNormalizer;
use Netgen\Layouts\Persistence\Exponential\ReferenceResolver;
use Netgen\Layouts\Persistence\Values\Block\Block;
use Netgen\Layouts\Persistence\Values\Block\BlockCreateStruct;
use Netgen\Layouts\Persistence\Values\Block\BlockTranslationUpdateStruct;
use Netgen\Layouts\Persistence\Values\Collection\CollectionCreateStruct;
use Netgen\Layouts\Persistence\Values\Collection\Item;
use Netgen\Layouts\Persistence\Values\Collection\ItemCreateStruct;
use Netgen\Layouts\Persistence\Values\Collection\QueryCreateStruct;
use Netgen\Layouts\Persistence\Values\Layout\Layout;
use Netgen\Layouts\Persistence\Values\Layout\LayoutCreateStruct;
use Netgen\Layouts\Persistence\Values\Layout\ZoneCreateStruct;
use Netgen\Layouts\Persistence\Values\LayoutResolver\ConditionCreateStruct;
use Netgen\Layouts\Persistence\Values\LayoutResolver\Rule;
use Netgen\Layouts\Persistence\Values\LayoutResolver\RuleCreateStruct;
use Netgen\Layouts\Persistence\Values\LayoutResolver\RuleGroup;
use Netgen\Layouts\Persistence\Values\LayoutResolver\TargetCreateStruct;
use Netgen\Layouts\Persistence\Values\Status;
use Netgen\Layouts\Tests\Persistence\Exponential\TestCaseTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_diff;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function bin2hex;
use function get_debug_type;
use function getenv;
use function in_array;
use function is_string;
use function random_bytes;
use function sort;
use function sprintf;

/**
 * Exponential Layouts and Exponential Platform Layouts work with one MongoDB. Each reads what the other one writes.
 *
 * EXPONENTIAL_DIR is the directory of an installed Exponential with Exponential Layouts, and EXPONENTIAL_MONGODB_URL
 * the address of its database.
 */
#[CoversClass(RowStorage::class)]
final class ExchangeTest extends TestCase
{
    use TestCaseTrait;

    /**
     * Locations which every Exponential has: the users, and the root of the content.
     */
    private const array LOCATION_IDS = [5, 2];

    private const array QUERY_PARAMETERS = [
        'use_current_location' => false,
        'parent_location_id' => 2,
        'sort_type' => 'date_published',
        'sort_direction' => 'descending',
        'query_type' => 'list',
        'content_types' => ['ng_article'],
    ];

    private static bool $isSetUp = false;

    private MongoDbDatabase $database;

    private ExponentialLayouts $exponential;

    protected function setUp(): void
    {
        $directory = getenv('EXPONENTIAL_DIR');
        $url = getenv('EXPONENTIAL_MONGODB_URL');
        if (!is_string($directory) || $directory === '' || !is_string($url) || $url === '') {
            self::markTestSkipped('EXPONENTIAL_DIR and EXPONENTIAL_MONGODB_URL name no Exponential');
        }

        $this->exponential = new ExponentialLayouts($directory);
        if (!self::$isSetUp) {
            self::assertSame(
                ['installation' => '', 'engine' => 'mongo', 'main_language' => 'eng-GB'],
                $this->exponential->runForArray('setup'),
            );
            self::$isSetUp = true;
        }

        $this->database = MongoDbDatabase::connect($url);
        $this->startPlatform();
    }

    public function testPlatformReadsTheLayoutOfExponential(): void
    {
        $created = $this->exponential->runForArray('createLayout', $this->describeLayout('Made in Exponential'));

        $layout = $this->createLayoutHandler()->loadLayout($created['id'], Status::Published);
        self::assertSame('Made in Exponential', $layout->name);
        self::assertSame('layout_2', $layout->type);
        self::assertSame('en_GB', $layout->mainLocale);
        self::assertContains('de_DE', $layout->availableLocales);
        self::assertFalse($layout->isShared);
        self::assertSame(['header', 'main'], array_keys($this->createLayoutHandler()->loadLayoutZones($layout)));

        $title = $this->loadBlock($created['blocks']['Title'], Status::Published);
        self::assertSame(['title', 'section_centered'], [$title->definitionIdentifier, $title->viewType]);
        self::assertSame('Größe & "quotes"', $title->parameters['en_GB']['title']);
        self::assertSame('h2', $title->parameters['en_GB']['tag']);
        self::assertSame('Deutscher Titel', $title->parameters['de_DE']['title']);

        $container = $this->loadBlock($created['blocks']['Columns'], Status::Published);
        self::assertSame(['In a column'], $this->getBlockNames($this->createBlockHandler()->loadChildBlocks($container, 'left')));
        self::assertSame([], $this->createBlockHandler()->loadChildBlocks($container, 'right'));

        $collectionHandler = $this->createCollectionHandler();
        $picked = $collectionHandler->loadCollections($this->loadBlock($created['blocks']['Picked'], Status::Published))['default'];
        self::assertSame(self::LOCATION_IDS, array_map(static fn (Item $item): int => (int) $item->value, array_values($collectionHandler->loadCollectionItems($picked))));

        $found = $collectionHandler->loadCollections($this->loadBlock($created['blocks']['Found'], Status::Published))['default'];
        self::assertSame([1, 5], [$found->offset, $found->limit]);
        $query = $collectionHandler->loadCollectionQuery($found);
        self::assertSame('ibexa_content_search', $query->type);
        self::assertSame(self::QUERY_PARAMETERS, array_intersect_key($query->parameters['en_GB'], self::QUERY_PARAMETERS));
    }

    public function testExponentialReadsTheLayoutOfThePlatform(): void
    {
        $draft = $this->createPlatformLayout('Made on the Platform');
        $this->publish($draft);

        $layout = $this->exponential->runForArray('readLayout', $draft->id);
        self::assertSame(
            ['Made on the Platform', 'layout_2', false, 'eng-GB', 2],
            [$layout['name'], $layout['type'], $layout['shared'], $layout['language'], $layout['status']],
        );
        self::assertSame(['header', 'main'], array_keys($layout['zones']));

        [$title, $columns, $picked, $found] = $layout['zones']['main']['blocks'];
        self::assertSame(['title', 'section_centered', 'Title'], [$title['definition'], $title['view_type'], $title['name']]);
        self::assertSame('Größe & "quotes"', $title['parameters']['title']);
        self::assertSame('h2', $title['parameters']['tag']);
        self::assertSame(['ger-DE' => ['title' => 'Deutscher Titel']], $title['translations']);

        self::assertSame('two_columns', $columns['definition']);
        self::assertSame(['left'], array_keys($columns['children']));
        self::assertSame('In a column', $columns['children']['left'][0]['name']);

        self::assertSame(self::LOCATION_IDS, $picked['collection']['items']);
        self::assertNull($picked['collection']['query']);

        self::assertSame(['dynamic', 1, 5], [$found['collection']['type'], $found['collection']['offset'], $found['collection']['limit']]);
        [$queryType, $queryParameters] = $found['collection']['query'];
        self::assertSame('exponential_content_search', $queryType);
        self::assertSame(2, (int) $queryParameters['parent_location_id']);
        self::assertSame('date_published', $queryParameters['sort_type']);
    }

    public function testZonesOfSharedLayouts(): void
    {
        $shared = $this->exponential->runForArray('createLayout', ['shared' => true, 'zones' => ['main' => [$this->describeTitle('Shared')]]] + $this->describeLayout('Shared by Exponential'));
        $sharedLayout = $this->createLayoutHandler()->loadLayout($shared['id'], Status::Published);
        self::assertTrue($sharedLayout->isShared);

        // The Platform links to the zone of Exponential
        $draft = $this->createLayout('Linked on the Platform', false, $sharedLayout);
        $this->publish($draft);
        $layout = $this->exponential->runForArray('readLayout', $draft->id);
        self::assertSame([$shared['id'], 'main'], $layout['zones']['header']['link']);
        self::assertSame(['Shared'], array_map(static fn (array $block): string => $block['name'], $layout['zones']['header']['blocks']));

        // And the other way round
        $platformShared = $this->createLayout('Shared by the Platform', true);
        $this->createTitle($platformShared, 'Shared');
        $this->publish($platformShared);
        $linked = $this->exponential->runForArray(
            'createLayout',
            ['links' => ['header' => [$platformShared->id, 'main']], 'zones' => []] + $this->describeLayout('Linked in Exponential'),
        );
        $this->startPlatform();
        $zone = $this->createLayoutHandler()->loadZone($linked['id'], Status::Published, 'header');
        self::assertSame($platformShared->uuid, $zone->linkedLayoutUuid);
        self::assertSame('main', $zone->linkedZoneIdentifier);
    }

    /**
     * Exponential gives the layout which it publishes the ID of the draft, the Platform keeps the ID.
     */
    public function testEachPublishesTheLayoutOfTheOther(): void
    {
        $description = ['zones' => ['main' => [$this->describeTitle('First')]]] + $this->describeLayout('Published in turn');
        $created = $this->exponential->runForArray('createLayout', $description);
        $path = 'exchange/' . bin2hex(random_bytes(6));
        $ruleId = $this->exponential->runForId('createRule', $created['id'], [['path', $path]], []);

        $this->startPlatform();
        $published = $this->createLayoutHandler()->loadLayout($created['id'], Status::Published);
        $draft = $this->createLayoutHandler()->createLayoutStatus($published, Status::Draft);
        $block = $this->findBlock($draft, 'First');
        $this->createBlockHandler()->updateBlockTranslation($block, 'en_GB', BlockTranslationUpdateStruct::fromArray(['parameters' => ['title' => 'Second']]));
        $this->publish($draft);

        $layout = $this->exponential->runForArray('readLayout', $created['id']);
        self::assertSame(2, $layout['status']);
        self::assertSame(1, $layout['versions']);
        self::assertSame('Second', $layout['zones']['main']['blocks'][0]['parameters']['title']);
        self::assertSame($block->uuid, $layout['zones']['main']['blocks'][0]['uuid']);

        // Its draft in Exponential has the same identifier
        $again = $this->exponential->runForArray(
            'createLayout',
            ['zones' => ['main' => [$this->describeTitle('Third')]]] + $description,
        );
        self::assertGreaterThan($created['id'], $again['id']);

        $this->startPlatform();
        $layout = $this->createLayoutHandler()->loadLayout($published->uuid, Status::Published);
        self::assertSame($again['id'], $layout->id);
        self::assertSame('Third', $this->findBlock($layout, 'Third')->parameters['en_GB']['title']);
        self::assertSame($published->uuid, $this->createLayoutResolverHandler()->loadRule($ruleId, Status::Published)->layoutUuid);
        self::assertFalse($this->createLayoutHandler()->layoutExists($created['id'], Status::Draft));
        self::assertSame(2, $this->exponential->runForArray('readLayout', $again['id'])['versions']);
        self::assertSame($again['id'], $this->exponential->runForId('resolve', $path, 'site'));
    }

    /**
     * The form of Exponential knows only the content of a component. The type of the content, which the Platform keeps
     * in a hidden parameter, has to stay when Exponential saves the block.
     */
    public function testEachEditsTheComponentOfTheOther(): void
    {
        $draft = $this->createLayout('Component edited in turn', false);
        $block = $this->createBlock($draft, 'ibexa_component_hero', 'hero_style_2', 'Hero', ['content' => 1, 'content_type_identifier' => 'ng_component_hero']);

        $edited = $this->exponential->runForArray('editBlock', $block->id, 'hero_style_3', ['content' => '4']);
        self::assertSame(['parameters' => ['content']], $edited);
        self::assertSame($draft->id, $this->exponential->runForId('publishLayout', $draft->id));

        $this->startPlatform();
        $published = $this->createLayoutHandler()->loadLayout($draft->id, Status::Published);
        $block = $this->findBlock($published, 'Hero');
        self::assertSame(['ibexa_component_hero', 'hero_style_3'], [$block->definitionIdentifier, $block->viewType]);
        self::assertSame(4, $block->parameters['en_GB']['content']);
        self::assertSame('ng_component_hero', $block->parameters['en_GB']['content_type_identifier']);

        $draft = $this->createLayoutHandler()->createLayoutStatus($published, Status::Draft);
        $this->createBlockHandler()->updateBlockTranslation(
            $this->findBlock($draft, 'Hero'),
            'en_GB',
            BlockTranslationUpdateStruct::fromArray(['parameters' => ['content' => 1, 'content_type_identifier' => 'ng_component_hero']]),
        );
        $this->publish($draft);

        $hero = $this->exponential->runForArray('readLayout', $published->id)['zones']['main']['blocks'][0];
        self::assertSame(['exp_component_hero', 'hero_style_3'], [$hero['definition'], $hero['view_type']]);
        self::assertSame('1', (string) $hero['parameters']['content']);
        self::assertSame('ng_component_hero', $hero['parameters']['content_type_identifier']);
    }

    /**
     * Exponential stores and compares a path without the slash at its beginning, and the Platform has it with the slash.
     */
    public function testMappings(): void
    {
        $created = $this->exponential->runForArray('createLayout', ['zones' => []] + $this->describeLayout('Mapped'));
        $path = 'exchange/' . bin2hex(random_bytes(6));

        $ruleId = $this->exponential->runForId('createRule', $created['id'], [['path', $path]], [['siteaccess', '["site","other"]']]);
        $this->startPlatform();
        $handler = $this->createLayoutResolverHandler();
        $rule = $handler->loadRule($ruleId, Status::Published);
        self::assertTrue($rule->isEnabled);
        self::assertSame($this->createLayoutHandler()->loadLayout($created['id'], Status::Published)->uuid, $rule->layoutUuid);
        self::assertSame(['ibexa_semantic_path_info', '/' . $path], [$handler->loadRuleTargets($rule)[0]->type, $handler->loadRuleTargets($rule)[0]->value]);
        self::assertSame(['ibexa_site_access', ['site', 'other']], [$handler->loadRuleConditions($rule)[0]->type, $handler->loadRuleConditions($rule)[0]->value]);

        $rootGroup = $handler->loadRuleGroup(RuleGroup::ROOT_UUID, Status::Published);
        $matched = $handler->matchRules($rootGroup, 'ibexa_semantic_path_info', '/' . $path);
        self::assertSame([$ruleId], array_values(array_map(static fn (Rule $matchedRule): int => $matchedRule->id, $matched)));

        $path = 'exchange/' . bin2hex(random_bytes(6));
        $draft = $handler->createRule(
            RuleCreateStruct::fromArray(['uuid' => null, 'layoutId' => $rule->layoutUuid, 'priority' => $rule->priority + 1, 'isEnabled' => true, 'description' => '', 'status' => Status::Draft]),
            $rootGroup,
        );
        $handler->addTarget($draft, TargetCreateStruct::fromArray(['type' => 'ibexa_semantic_path_info', 'value' => '/' . $path]));
        $handler->addRuleCondition($draft, ConditionCreateStruct::fromArray(['type' => 'ibexa_site_access', 'value' => ['site']]));

        self::assertInstanceOf(LayoutResolverHandler::class, $handler);
        $publishedRule = $handler->publishRule($handler->loadRule($draft->id, Status::Draft));
        self::assertGreaterThan($ruleId, $publishedRule->id);
        self::assertSame(
            ['layout' => $created['id'], 'enabled' => true, 'targets' => [['path', $path]], 'conditions' => [['siteaccess', '["site"]']]],
            $this->exponential->runForArray('readRule', $publishedRule->id),
        );
        self::assertSame($created['id'], $this->exponential->runForId('resolve', $path, 'site'));

        // Another siteaccess gets what a page without a mapping gets, which is the default layout of Exponential
        $default = $this->exponential->runForId('resolve', 'exchange/' . bin2hex(random_bytes(6)), 'other');
        self::assertNotSame($created['id'], $default);
        self::assertSame($default, $this->exponential->runForId('resolve', $path, 'other'));
    }

    /**
     * Both take the IDs from the same counters.
     */
    public function testIdsOneAfterTheOther(): void
    {
        $ids = [];
        for ($i = 0; $i < 2; ++$i) {
            $ids[] = $this->exponential->runForArray('createLayout', ['publish' => false, 'zones' => []] + $this->describeLayout('Counted'))['id'];
            $this->startPlatform();
            $ids[] = $this->createLayout('Counted', false)->id;
        }

        $sorted = $ids;
        sort($sorted);
        self::assertSame($sorted, $ids);
        self::assertSame($ids, array_values(array_unique($ids)));
    }

    /**
     * MongoDB does not find 5 where "5" is stored: both have to write each field with the same type. A field without a
     * value is the same as one which is missing.
     */
    public function testBothWriteTheSameTypes(): void
    {
        $created = $this->exponential->runForArray('createLayout', $this->describeLayout('Types'));
        $this->startPlatform();
        $draft = $this->createPlatformLayout('Types');
        $this->publish($draft);

        $exponentialTypes = $this->getTypes($created['id']);
        $platformTypes = $this->getTypes($draft->id);
        self::assertSame(array_keys($exponentialTypes), array_keys($platformTypes));

        $differences = [];
        foreach ($exponentialTypes as $collection => $fields) {
            self::assertNotEmpty($fields, $collection);
            foreach ($fields as $field => $types) {
                $otherTypes = $platformTypes[$collection][$field] ?? [];
                if ($types !== [] && $otherTypes !== [] && $types !== $otherTypes) {
                    $differences[$collection . '.' . $field] = [$types, $otherTypes];
                }
            }
        }

        self::assertSame([], $differences);
    }

    /**
     * Starts the Platform again, so nothing which it keeps in memory hides what is in the database.
     */
    private function startPlatform(): void
    {
        $this->rowStorage = $this->database->rowStorage;
        $this->gateway = new Gateway($this->rowStorage, new LayoutTypeFilter(['admin_', 'mail_']));
        $this->definitions = $this->createDefinitions();
        $this->identifierMap = new IdentifierMap($this->definitions);
        $this->localeMapper = new LocaleMapper($this->gateway, 'en');
        $this->layoutLoader = new LayoutLoader($this->gateway, $this->identifierMap, $this->localeMapper);
        $this->referenceResolver = new ReferenceResolver($this->gateway, [], [], 0);
        $this->parameterNormalizer = new ParameterNormalizer($this->referenceResolver);
        $this->changeNotifier = new ChangeNotifier($this->rowStorage, $this->gateway);
        $this->layoutVersions = new LayoutVersions($this->rowStorage, $this->gateway);
        $this->layoutWriter = new LayoutWriter($this->rowStorage, $this->gateway, $this->changeNotifier, $this->layoutVersions);
        $this->blockSettings = new BlockSettings($this->gateway);
    }

    /**
     * What Exponential is told to create.
     *
     * @return array<string, mixed>
     */
    private function describeLayout(string $name): array
    {
        return [
            'identifier' => bin2hex(random_bytes(16)),
            'name' => $name,
            'zones' => [
                'main' => [
                    ['translations' => ['ger-DE' => ['title' => 'Deutscher Titel']]] + $this->describeTitle('Title', 'Größe & "quotes"'),
                    ['definition' => 'two_columns', 'view_type' => 'two_columns_50_50', 'name' => 'Columns', 'children' => ['left' => [$this->describeTitle('In a column')]]],
                    ['definition' => 'list', 'view_type' => 'list', 'name' => 'Picked', 'parameters' => ['number_of_columns' => '2'], 'collection' => ['items' => self::LOCATION_IDS]],
                    [
                        'definition' => 'list',
                        'view_type' => 'list',
                        'name' => 'Found',
                        'parameters' => ['number_of_columns' => '1'],
                        'collection' => ['offset' => 1, 'limit' => 5, 'query' => ['exponential_content_search', self::QUERY_PARAMETERS]],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function describeTitle(string $name, ?string $title = null): array
    {
        return ['definition' => 'title', 'view_type' => 'section_centered', 'name' => $name, 'parameters' => ['title' => $title ?? $name, 'tag' => 'h2']];
    }

    /**
     * Creates on the Platform what describeLayout() describes for Exponential, as a draft.
     */
    private function createPlatformLayout(string $name): Layout
    {
        $layout = $this->createLayout($name, false);

        $title = $this->createTitle($layout, 'Title', 'Größe & "quotes"');
        $blockHandler = $this->createBlockHandler();
        $title = $blockHandler->createBlockTranslation($title, 'de_DE', 'en_GB');
        $blockHandler->updateBlockTranslation($title, 'de_DE', BlockTranslationUpdateStruct::fromArray(['parameters' => ['title' => 'Deutscher Titel']]));

        $columns = $this->createBlock($layout, 'two_columns', 'two_columns_50_50', 'Columns', []);
        $this->createTitle($layout, 'In a column', null, $columns, 'left');

        $listParameters = ['paged_collections:enabled' => false, 'paged_collections:type' => 'pager', 'paged_collections:max_pages' => null];
        $collectionHandler = $this->createCollectionHandler();

        $picked = $this->createBlock($layout, 'list', 'list', 'Picked', ['number_of_columns' => 2] + $listParameters);
        $collection = $collectionHandler->createCollection($this->getCollectionStruct(0, null), $picked, 'default');
        foreach (self::LOCATION_IDS as $position => $locationId) {
            $collectionHandler->addItem(
                $collection,
                ItemCreateStruct::fromArray(['position' => $position, 'value' => $locationId, 'valueType' => 'ibexa_location', 'viewType' => null, 'config' => []]),
            );
        }

        $found = $this->createBlock($layout, 'list', 'list', 'Found', ['number_of_columns' => 1] + $listParameters);
        $collection = $collectionHandler->createCollection($this->getCollectionStruct(1, 5), $found, 'default');
        $collectionHandler->createQuery($collection, QueryCreateStruct::fromArray(['type' => 'ibexa_content_search', 'parameters' => self::QUERY_PARAMETERS]));

        return $layout;
    }

    private function createLayout(string $name, bool $isShared, ?Layout $linkedLayout = null): Layout
    {
        $layoutHandler = $this->createLayoutHandler();
        $layout = $layoutHandler->createLayout(
            LayoutCreateStruct::fromArray(
                ['uuid' => null, 'type' => 'layout_2', 'name' => $name, 'description' => '', 'status' => Status::Draft, 'isShared' => $isShared, 'mainLocale' => 'en_GB'],
            ),
        );

        $linkedZone = $linkedLayout !== null ? $layoutHandler->loadZone($linkedLayout->id, Status::Published, 'main') : null;
        $layoutHandler->createZone($layout, ZoneCreateStruct::fromArray(['identifier' => 'header', 'linkedZone' => $linkedZone]));
        $layoutHandler->createZone($layout, ZoneCreateStruct::fromArray(['identifier' => 'main', 'linkedZone' => null]));

        return $layoutHandler->loadLayout($layout->id, Status::Draft);
    }

    private function createTitle(Layout $layout, string $name, ?string $title = null, ?Block $container = null, string $placeholder = 'root'): Block
    {
        return $this->createBlock(
            $layout,
            'title',
            'section_centered',
            $name,
            ['title' => $title ?? $name, 'tag' => 'h2', 'use_link' => false, 'link' => null, 'css_class' => null, 'set_container' => false],
            $container,
            $placeholder,
        );
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function createBlock(Layout $layout, string $definition, string $viewType, string $name, array $parameters, ?Block $container = null, string $placeholder = 'root'): Block
    {
        $container ??= $this->loadBlock($this->createLayoutHandler()->loadZone($layout->id, Status::Draft, 'main')->rootBlockId, Status::Draft);

        return $this->createBlockHandler()->createBlock(
            BlockCreateStruct::fromArray(
                [
                    'status' => Status::Draft,
                    'position' => null,
                    'definitionIdentifier' => $definition,
                    'viewType' => $viewType,
                    'itemViewType' => 'standard',
                    'name' => $name,
                    'isAlwaysAvailable' => true,
                    'isTranslatable' => $definition !== 'two_columns',
                    'parameters' => $parameters,
                    'config' => [],
                ],
            ),
            $layout,
            $container,
            $placeholder,
        );
    }

    private function getCollectionStruct(int $offset, ?int $limit): CollectionCreateStruct
    {
        return CollectionCreateStruct::fromArray(
            ['status' => Status::Draft, 'offset' => $offset, 'limit' => $limit, 'isAlwaysAvailable' => true, 'isTranslatable' => true, 'mainLocale' => 'en_GB'],
        );
    }

    private function publish(Layout $draft): void
    {
        $layoutHandler = $this->createLayoutHandler();
        self::assertInstanceOf(LayoutHandler::class, $layoutHandler);
        $layoutHandler->publishLayout($layoutHandler->loadLayout($draft->id, Status::Draft));
        self::assertFalse($this->database->connection->isTransactionActive());
    }

    private function loadBlock(int $blockId, Status $status): Block
    {
        return $this->createBlockHandler()->loadBlock($blockId, $status);
    }

    private function findBlock(Layout $layout, string $name): Block
    {
        foreach ($this->createBlockHandler()->loadLayoutBlocks($layout) as $block) {
            if ($block->name === $name) {
                return $block;
            }
        }

        self::fail(sprintf('The layout has no block "%s"', $name));
    }

    /**
     * @param \Netgen\Layouts\Persistence\Values\Block\Block[] $blocks
     *
     * @return string[]
     */
    private function getBlockNames(array $blocks): array
    {
        return array_values(array_map(static fn (Block $block): string => $block->name, $blocks));
    }

    /**
     * Returns the types of the values of each field in the documents of the layout, by collection.
     *
     * @return array<string, array<string, string[]>>
     */
    private function getTypes(int $layoutId): array
    {
        $connection = $this->database->connection;
        $documents = [
            'explayouts_layout' => $connection->find('explayouts_layout', ['id' => $layoutId]),
            'explayouts_zone' => $connection->find('explayouts_zone', ['layout_id' => $layoutId]),
            'explayouts_block' => $connection->find('explayouts_block', ['layout_id' => $layoutId]),
        ];

        $blockIds = ['$in' => $this->getIds($documents['explayouts_block'])];
        foreach (['explayouts_block_parameter', 'explayouts_block_parameter_translation', 'explayouts_collection'] as $collection) {
            $documents[$collection] = $connection->find($collection, ['block_id' => $blockIds]);
        }

        $collectionIds = ['$in' => $this->getIds($documents['explayouts_collection'])];
        foreach (['explayouts_collection_item', 'explayouts_collection_query'] as $collection) {
            $documents[$collection] = $connection->find($collection, ['collection_id' => $collectionIds]);
        }

        $types = [];
        foreach ($documents as $collection => $rows) {
            $types[$collection] = [];
            foreach ($rows as $row) {
                foreach (array_diff(array_keys($row), ['_id']) as $field) {
                    $types[$collection][$field] ??= [];
                    $type = get_debug_type($row[$field]);
                    if ($type !== 'null' && !in_array($type, $types[$collection][$field], true)) {
                        $types[$collection][$field][] = $type;
                        sort($types[$collection][$field]);
                    }
                }
            }
        }

        return $types;
    }

    /**
     * @param array<int, array<string, mixed>> $documents
     *
     * @return int[]
     */
    private function getIds(array $documents): array
    {
        return array_values(array_map(static fn (array $document): int => (int) $document['id'], $documents));
    }
}
