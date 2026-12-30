<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Tests\Persistence\MongoDb;

use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion\ContentId;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Context;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Target;
use Netgen\Layouts\Ibexa\Persistence\MongoDb\IsComponentUsedHandler;
use Netgen\Layouts\Ibexa\Search\Contracts\Criterion\IsComponentUsed;
use Netgen\Layouts\Ibexa\Tests\Persistence\LayoutUsageTestBase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(IsComponentUsedHandler::class)]
final class IsComponentUsedHandlerTest extends LayoutUsageTestBase
{
    private Context $context;

    protected function setUp(): void
    {
        if (!MongoDbDatabase::isConfigured()) {
            self::markTestSkipped('The environment variable MONGODB_URL names no server');
        }

        parent::setUp();

        $this->context = new Context(MongoDbDatabase::open()->storage, Target::content(), []);
    }

    protected function tearDown(): void
    {
        if (MongoDbDatabase::isConfigured()) {
            parent::tearDown();
        }
    }

    public function testGetCondition(): void
    {
        $handler = new IsComponentUsedHandler($this->createLoader());

        self::assertNull($handler->getCondition(new ContentId(42), $this->context));

        self::assertSame(
            ['id' => ['ids' => [self::EXPONENTIAL_CONTENT_ID]]],
            $handler->getCondition(new IsComponentUsed(), $this->context)?->getContent(),
        );

        self::assertSame(
            ['id' => ['notIn' => [self::EXPONENTIAL_CONTENT_ID]]],
            $handler->getCondition(new IsComponentUsed(false), $this->context)?->getContent(),
        );
    }
}
