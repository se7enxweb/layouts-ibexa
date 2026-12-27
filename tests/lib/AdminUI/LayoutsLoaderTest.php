<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Tests\AdminUI;

use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Core\Repository\Values\Content\Location;
use Netgen\Layouts\API\Service\LayoutService;
use Netgen\Layouts\API\Values\Layout\Layout;
use Netgen\Layouts\Ibexa\AdminUI\ComponentLayoutsLoader;
use Netgen\Layouts\Ibexa\AdminUI\RelatedLayoutsLoader;
use Netgen\Layouts\Ibexa\Tests\Persistence\LayoutUsageTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

use function array_map;

#[CoversClass(ComponentLayoutsLoader::class)]
#[CoversClass(RelatedLayoutsLoader::class)]
final class LayoutsLoaderTest extends LayoutUsageTestBase
{
    public function testPlatformComponentLayouts(): void
    {
        $this->createPlatformLayouts();
        $loader = new ComponentLayoutsLoader($this->createLayoutService(), $this->createLoader());

        $layoutsData = $loader->loadLayoutsData();
        self::assertSame(3, $layoutsData[42]['count']);
        self::assertSame(1, $layoutsData[43]['count']);
        self::assertArrayNotHasKey(44, $layoutsData);

        $layouts = $loader->loadComponentLayouts(new ContentInfo(['id' => 42]));
        self::assertCount(2, $layouts);

        foreach ($layouts as $uuid => $layoutData) {
            self::assertSame($uuid, $layoutData['uuid']);
            self::assertSame($uuid, ($layoutData['layout'] ?? null)?->getId()->toString());
        }

        self::assertSame([], $loader->loadComponentLayouts(new ContentInfo(['id' => 44])));
    }

    public function testExponentialComponentLayouts(): void
    {
        $loader = new ComponentLayoutsLoader($this->createLayoutService(), $this->createLoader());
        $uuid = 'bbbbbbbb-2222-5222-8000-2222222222bb';

        self::assertSame(
            [
                self::EXPONENTIAL_CONTENT_ID => [
                    'layouts' => [$uuid => ['uuid' => $uuid, 'name' => 'Landing page', 'view_types' => ['hero_style_1']]],
                    'count' => 1,
                ],
            ],
            $loader->loadLayoutsData(),
        );

        self::assertCount(1, $loader->loadComponentLayouts(new ContentInfo(['id' => self::EXPONENTIAL_CONTENT_ID])));
    }

    public function testRelatedLayouts(): void
    {
        $loader = new RelatedLayoutsLoader($this->createLayoutService(), $this->createLoader());
        $location = new Location(['id' => 162, 'contentInfo' => new ContentInfo(['id' => 1])]);

        self::assertSame(
            ['bbbbbbbb-2222-5222-8000-2222222222bb'],
            array_map(static fn (Layout $layout): string => $layout->getId()->toString(), $loader->loadRelatedLayouts($location)),
        );
    }

    public function testNoLayoutsWithoutAnyTables(): void
    {
        $this->dropExponentialLayouts();

        $loader = new RelatedLayoutsLoader($this->createLayoutService(), $this->createLoader());
        self::assertSame([], $loader->loadRelatedLayouts(new Location(['id' => 162, 'contentInfo' => new ContentInfo(['id' => 1])])));

        $loader = new ComponentLayoutsLoader($this->createLayoutService(), $this->createLoader());
        self::assertSame([], $loader->loadLayoutsData());
    }

    private function createLayoutService(): LayoutService
    {
        $layoutService = $this->createMock(LayoutService::class);
        $layoutService
            ->method('loadLayout')
            ->willReturnCallback(static fn (UuidInterface $uuid): Layout => Layout::fromArray(['id' => Uuid::fromString($uuid->toString())]));

        return $layoutService;
    }
}
