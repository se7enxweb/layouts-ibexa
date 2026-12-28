<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Tests\Persistence;

use Netgen\Layouts\Ibexa\Persistence\LayoutUsageLoader;
use PHPUnit\Framework\Attributes\CoversClass;

use function array_map;
use function sort;

#[CoversClass(LayoutUsageLoader::class)]
final class LayoutUsageLoaderTest extends LayoutUsageTestBase
{
    public function testExponentialComponentBlocks(): void
    {
        self::assertSame([['Landing page', 'hero_style_1', self::EXPONENTIAL_CONTENT_ID]], $this->loadComponentBlocks());
        self::assertFalse($this->createLoader()->hasPlatformLayouts());
    }

    public function testExponentialIsUsedWithEmptyPlatformTables(): void
    {
        $this->createPlatformTables();

        self::assertCount(1, $this->loadComponentBlocks());
        self::assertFalse($this->createLoader()->hasPlatformLayouts());
    }

    public function testPlatformComponentBlocks(): void
    {
        $this->createPlatformLayouts();

        self::assertSame(
            [
                ['My layout', 'about', 43],
                ['My layout', 'hero', 42],
                ['My layout', 'hero_small', 42],
                ['My other layout', 'hero', 42],
            ],
            $this->loadComponentBlocks(),
        );

        self::assertTrue($this->createLoader()->hasPlatformLayouts());
    }

    public function testNothingIsFoundWithoutAnyTables(): void
    {
        $this->dropExponentialLayouts();

        self::assertSame([], $this->createLoader()->loadComponentBlocks());
        self::assertSame([], $this->createLoader()->loadRelatedLayoutUuids(162, 43));
        self::assertFalse($this->createLoader()->hasPlatformLayouts());
    }

    public function testExponentialRelatedLayouts(): void
    {
        $uuid = 'bbbbbbbb-2222-5222-8000-2222222222bb';

        self::assertSame([$uuid], $this->createLoader()->loadRelatedLayoutUuids(161, 0));
        self::assertSame([$uuid], $this->createLoader()->loadRelatedLayoutUuids(162, 0));
        self::assertSame([], $this->createLoader()->loadRelatedLayoutUuids(0, 161));
        self::assertSame([], $this->createLoader()->loadRelatedLayoutUuids(12345, 12345));
    }

    public function testPlatformRelatedLayouts(): void
    {
        $this->createPlatformLayouts();
        $uuid = '81168ed3-86f9-55ea-b153-101f96f2c136';

        self::assertSame([$uuid], $this->createLoader()->loadRelatedLayoutUuids(142, 1));
        self::assertSame([$uuid], $this->createLoader()->loadRelatedLayoutUuids(142, 42));
        self::assertSame([$uuid], $this->createLoader()->loadRelatedLayoutUuids(1, 43));
        self::assertSame([], $this->createLoader()->loadRelatedLayoutUuids(42, 142));
    }

    /**
     * @return array<int, array{string, string, int}>
     */
    private function loadComponentBlocks(): array
    {
        $componentBlocks = array_map(
            static fn (array $block): array => [$block['layout_name'], $block['view_type'], $block['content_id']],
            $this->createLoader()->loadComponentBlocks(),
        );

        sort($componentBlocks);

        return $componentBlocks;
    }
}
