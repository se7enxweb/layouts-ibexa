<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Tests\Persistence\MongoDb;

use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionConflictException;
use InvalidArgumentException;
use Netgen\Layouts\Ibexa\Persistence\MongoDb\Collections;
use Netgen\Layouts\Ibexa\Persistence\MongoDb\RowStorage;
use Netgen\Layouts\Ibexa\Persistence\MongoDb\TransactionHandler;
use Netgen\Layouts\Persistence\Exponential\Gateway;
use Netgen\Layouts\Persistence\Exponential\LayoutTypeFilter;
use Netgen\Layouts\Persistence\Storage\StorageSelector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_column;
use function array_keys;
use function count;
use function str_starts_with;

/**
 * What only MongoDB has. The answers are compared with those of SQL by ComparingRowStorage.
 */
#[CoversClass(Collections::class)]
#[CoversClass(RowStorage::class)]
#[CoversClass(TransactionHandler::class)]
final class RowStorageTest extends TestCase
{
    private MongoDbDatabase $database;

    protected function setUp(): void
    {
        if (!MongoDbDatabase::isConfigured()) {
            self::markTestSkipped('The environment variable MONGODB_URL names no server');
        }

        $this->database = MongoDbDatabase::open();
        foreach (array_keys(new Collections()->getCollections()) as $collection) {
            $this->database->connection->delete($collection, []);
        }
    }

    protected function tearDown(): void
    {
        while (isset($this->database) && $this->database->connection->isTransactionActive()) {
            $this->database->connection->rollBack();
        }
    }

    public function testLayoutsAreAlwaysThoseOfExponential(): void
    {
        $gateway = new Gateway($this->database->rowStorage, new LayoutTypeFilter([]));

        self::assertFalse($gateway->hasPlatformLayouts());
        self::assertTrue(new StorageSelector($gateway)->useExponential());
    }

    public function testMissingFieldsHaveTheirDefaults(): void
    {
        $this->database->connection->insert('explayouts_zone', ['id' => 1, 'layout_id' => 5]);

        $row = $this->database->rowStorage->find('explayouts_zone', ['status' => 1, 'linked_layout_id' => null])[0];

        self::assertSame('', $row['identifier']);
        self::assertSame(1, $row['status']);
        self::assertNull($row['linked_layout_id']);

        self::assertSame([['status' => 1]], $this->database->rowStorage->findDistinct('explayouts_zone', 'status'));
        self::assertSame(
            [['status' => 1, 'linked_layout_id' => null]],
            $this->database->rowStorage->find('explayouts_zone', [], [], null, ['status', 'linked_layout_id']),
        );
    }

    /**
     * The column is NOT NULL in SQL, so no row is without a value, also if the document does not have the field.
     */
    public function testNullMatchesNothingWhereItIsNotAllowed(): void
    {
        $documents = [['id' => 1, 'layout_id' => 5], ['id' => 2, 'layout_id' => 6, 'status' => 2]];
        $this->database->connection->insertMany('explayouts_zone', $documents);

        foreach ([['status' => null], ['status' => null, 'layout_id' => 5], ['layout_id' => 5, 'status' => null]] as $conditions) {
            self::assertSame([], $this->database->rowStorage->find('explayouts_zone', $conditions));
            self::assertSame([], $this->database->rowStorage->find('explayouts_zone', $conditions, ['id' => 'ASC'], 1, ['id']));
            self::assertSame(0, $this->database->rowStorage->findHighest('explayouts_zone', 'id', $conditions));

            $this->database->rowStorage->update('explayouts_zone', $conditions, ['position' => 9]);
            $this->database->rowStorage->delete('explayouts_zone', $conditions);
            $this->database->rowStorage->transactional(
                function () use ($conditions): void {
                    $this->database->rowStorage->lock('explayouts_zone', $conditions, 'position');
                    $this->database->rowStorage->update('explayouts_zone', $conditions, ['position' => 9]);
                    $this->database->rowStorage->delete('explayouts_zone', $conditions);
                },
            );
        }

        self::assertSame($documents, $this->database->connection->find('explayouts_zone', [], ['sort' => ['id' => 1]]));
    }

    public function testMoreBlocksThanInOneQuery(): void
    {
        $blocks = [];
        for ($id = 1; $id <= 10001; ++$id) {
            $blocks[] = ['id' => $id, 'layout_id' => $id === 10001 ? 8 : 7];
        }

        $this->database->connection->insertMany('explayouts_block', $blocks);
        $this->database->connection->insertMany(
            'explayouts_block_parameter_translation',
            [
                ['id' => 1, 'block_id' => 1, 'name' => 'title', 'language_code' => 'nor-NO'],
                ['id' => 2, 'block_id' => 2, 'name' => 'title', 'language_code' => 'nor-NO'],
                ['id' => 3, 'block_id' => 10001, 'name' => 'title', 'language_code' => 'eng-GB'],
            ],
        );

        self::assertSame(
            [['layout_id' => 8, 'language_code' => 'eng-GB'], ['layout_id' => 7, 'language_code' => 'nor-NO']],
            $this->database->rowStorage->findBlockLanguages([7, 8]),
        );
    }

    public function testFieldsOfNewerVersionsAreKept(): void
    {
        $this->database->connection->insert('explayouts_zone', ['id' => 1, 'layout_id' => 5, 'color' => 'blue']);

        $row = $this->database->rowStorage->find('explayouts_zone', ['id' => 1])[0];
        self::assertSame('blue', $row['color']);

        unset($row['id']);
        $id = $this->database->rowStorage->insert('explayouts_zone', ['layout_id' => 6] + $row);
        $this->database->rowStorage->update('explayouts_zone', ['id' => $id], ['position' => 3]);

        $copy = $this->database->rowStorage->find('explayouts_zone', ['id' => $id])[0];
        self::assertGreaterThan(1, $id);
        self::assertSame([6, 3, 'blue'], [$copy['layout_id'], $copy['position'], $copy['color']]);
    }

    public function testValuesHaveTheTypeOfTheirField(): void
    {
        $id = $this->database->rowStorage->insert('explayouts_rule', ['layout_id' => '7', 'priority' => '3']);

        self::assertCount(1, $this->database->connection->find('explayouts_rule', ['layout_id' => 7, 'priority' => 3]));
        self::assertCount(1, $this->database->rowStorage->find('explayouts_rule', ['id' => (string) $id]));
    }

    public function testIdIsNotGivenByTheCaller(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The rows of "explayouts_rule" get their ID here.');

        $this->database->rowStorage->insert('explayouts_rule', ['id' => 5]);
    }

    public function testTableWithoutId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The rows of "ezsite_data" have no ID.');

        $this->database->rowStorage->insert('ezsite_data', ['name' => 'name', 'value' => 'value']);
    }

    public function testLockLeavesTheDocumentAsItIs(): void
    {
        $this->database->connection->insert('explayouts_rule', ['id' => 1, 'layout_id' => 5]);

        // Nothing to hold back without a transaction
        $this->database->rowStorage->lock('explayouts_rule', ['id' => 1], 'priority');

        $this->database->rowStorage->transactional(
            function (): void {
                $this->database->rowStorage->lock('explayouts_rule', ['id' => 1], 'priority');
            },
        );

        self::assertSame([['id' => 1, 'layout_id' => 5]], $this->database->connection->find('explayouts_rule'));
    }

    public function testLockHoldsBackOthers(): void
    {
        $this->database->connection->insert('ezpending_actions', ['id' => 1, 'action' => 'a', 'param' => '1']);
        $other = MongoDbDatabase::open('another-program');

        $this->database->connection->beginTransaction();
        $this->database->rowStorage->lock('ezpending_actions', ['id' => 1], 'action');

        $other->connection->beginTransaction();

        try {
            // It has written something, so it cannot wait
            $other->rowStorage->insertWithoutId('explayouts_rule', ['layout_id' => 9]);
            $other->rowStorage->lock('ezpending_actions', ['id' => 1], 'action');
            self::fail('Both have the lock');
        } catch (TransactionConflictException) {
            // The other one loses everything it did
        } finally {
            $other->connection->rollBack();
        }

        $this->database->connection->commit();

        self::assertSame([], $this->database->rowStorage->find('explayouts_rule'));
    }

    public function testTransactionHandler(): void
    {
        $handler = new TransactionHandler($this->database->connection);

        $handler->beginTransaction();
        $this->database->rowStorage->insert('explayouts_rule', ['layout_id' => 1]);
        $handler->rollbackTransaction();
        self::assertSame([], $this->database->rowStorage->find('explayouts_rule'));

        $handler->beginTransaction();
        $this->database->rowStorage->transactional(
            function (): void {
                $this->database->rowStorage->insert('explayouts_rule', ['layout_id' => 2]);
            },
        );
        self::assertTrue($this->database->rowStorage->isTransactionActive());
        $handler->commitTransaction();

        self::assertSame([2], array_column($this->database->rowStorage->find('explayouts_rule'), 'layout_id'));
    }

    public function testNothingIsStoredAfterAnException(): void
    {
        try {
            $this->database->rowStorage->transactional(
                function (): void {
                    $this->database->rowStorage->insert('explayouts_rule', ['layout_id' => 1]);

                    throw new RuntimeException('Refused');
                },
            );
            self::fail('The exception was lost');
        } catch (RuntimeException $e) {
            self::assertSame('Refused', $e->getMessage());
        }

        self::assertFalse($this->database->rowStorage->isTransactionActive());
        self::assertSame([], $this->database->rowStorage->find('explayouts_rule'));
    }

    public function testCollectionsHaveTheirIndexes(): void
    {
        foreach (new Collections()->getCollections() as $name => $collection) {
            self::assertTrue(str_starts_with($name, 'explayouts_') || $name === 'ezpending_actions');

            foreach ($collection['indexes'] as [$fields]) {
                foreach ($fields as $field) {
                    self::assertArrayHasKey($field, $collection['fields'], $name);
                }
            }

            self::assertCount(1 + count($collection['indexes']), $this->database->connection->listIndexes($name), $name);
        }
    }
}
