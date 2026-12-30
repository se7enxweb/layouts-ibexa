<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Tests\Persistence\MongoDb;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Netgen\Layouts\Persistence\Exponential\RowStorageInterface;
use Netgen\Layouts\Persistence\Exponential\SqlRowStorage;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;
use Throwable;

use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function get_debug_type;
use function in_array;
use function is_array;
use function is_string;
use function json_encode;
use function ksort;
use function max;
use function sort;
use function sprintf;
use function str_starts_with;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;

/**
 * Does everything in the SQLite database of the test and in MongoDB, and fails if an answer or a stored row differs.
 *
 * The tests of the core package run with it, see the environment variable EXPONENTIAL_ROW_STORAGE there. They change
 * the SQL database themselves too. Then MongoDB gets all of its rows again before the next operation.
 *
 * The tables which only the platform has are never asked for in MongoDB, so there is nothing to compare.
 */
final class ComparingRowStorage implements RowStorageInterface
{
    /**
     * Operations which were compared, so a run without any is noticed.
     */
    public static int $comparisons = 0;

    /**
     * The first difference. The code which is tested can catch an exception, so it is thrown again later.
     */
    private static ?AssertionFailedError $difference = null;

    private SqlRowStorage $sql;

    private MongoDbDatabase $mongoDb;

    private int $knownChanges = -1;

    public function __construct(
        private Connection $connection,
    ) {
        $this->sql = new SqlRowStorage($connection);
        $this->mongoDb = MongoDbDatabase::open();
        $this->endTransaction();
    }

    public function canHavePlatformTables(): bool
    {
        // The tests have such tables in the SQL database
        return $this->sql->canHavePlatformTables();
    }

    public function find(string $table, array $conditions = [], array $order = [], ?int $limit = null, array $columns = []): array
    {
        if ($this->isPlatformTable($table)) {
            return $this->sql->find($table, $conditions, $order, $limit, $columns);
        }

        $sqlRows = [];
        $this->compare(
            sprintf('find in %s %s', $table, json_encode([$conditions, $order, $limit, $columns], JSON_THROW_ON_ERROR)),
            // SQL takes an underscore in a prefix for any character, and the callers look at the values again. So more
            // rows of SQL are no difference, but the caller gets them.
            function () use (&$sqlRows, $table, $conditions, $order, $limit, $columns): array {
                $sqlRows = $this->sql->find($table, $conditions, $order, $limit, $columns);

                return $this->filterPrefix($sqlRows, $conditions);
            },
            fn (): array => $this->mongoDb->rowStorage->find($table, $conditions, $order, $limit, $columns),
            count($order) > 0,
        );

        return $sqlRows;
    }

    public function findDistinct(string $table, string $column): array
    {
        return $this->compare(
            sprintf('distinct %s.%s', $table, $column),
            fn (): array => $this->sql->findDistinct($table, $column),
            fn (): array => $this->mongoDb->rowStorage->findDistinct($table, $column),
        );
    }

    public function findHighest(string $table, string $column, array $conditions): int
    {
        $row = $this->compare(
            sprintf('highest %s.%s', $table, $column),
            fn (): array => [['highest' => $this->sql->findHighest($table, $column, $conditions)]],
            fn (): array => [['highest' => $this->mongoDb->rowStorage->findHighest($table, $column, $conditions)]],
        )[0];

        return (int) $row['highest'];
    }

    public function findBlockLanguages(array $layoutIds): array
    {
        $rows = $this->compare(
            'languages of blocks',
            fn (): array => $this->sql->findBlockLanguages($layoutIds),
            fn (): array => $this->mongoDb->rowStorage->findBlockLanguages($layoutIds),
        );

        $languages = array_map(static fn (array $row): string => (string) $row['language_code'], $this->mongoDb->rowStorage->findBlockLanguages($layoutIds));
        $sortedLanguages = $languages;
        sort($sortedLanguages);
        Assert::assertSame($sortedLanguages, $languages);

        return $rows;
    }

    public function findEnabledRulesWithTargets(array $targetTypes): array
    {
        return $this->compare(
            'enabled rules with targets',
            fn (): array => $this->sql->findEnabledRulesWithTargets($targetTypes),
            fn (): array => $this->mongoDb->rowStorage->findEnabledRulesWithTargets($targetTypes),
            true,
        );
    }

    public function readIfTableExists(Closure $read): ?array
    {
        return $this->sql->readIfTableExists($read);
    }

    public function insert(string $table, array $row): int
    {
        $this->synchronize();

        $id = $this->sql->insert($table, $row);
        $this->setId($table, $this->mongoDb->rowStorage->insert($table, $row), $id);
        $this->compareRows('insert', $table);

        return $id;
    }

    public function insertWithoutId(string $table, array $row): void
    {
        if ($this->isPlatformTable($table)) {
            $this->sql->insertWithoutId($table, $row);

            return;
        }

        $this->synchronize();

        $this->sql->insertWithoutId($table, $row);
        $this->mongoDb->rowStorage->insertWithoutId($table, $row);

        if ($this->mongoDb->definitions->getCounterField($table) !== null) {
            // Both have the new row last, with the highest ID
            $this->setId(
                $table,
                $this->mongoDb->rowStorage->findHighest($table, 'id', []),
                $this->sql->findHighest($table, 'id', []),
            );
        }

        $this->compareRows('insert', $table);
    }

    public function update(string $table, array $conditions, array $values): void
    {
        $this->write(
            'update',
            $table,
            fn () => $this->sql->update($table, $conditions, $values),
            fn () => $this->mongoDb->rowStorage->update($table, $conditions, $values),
        );
    }

    public function delete(string $table, array $conditions): void
    {
        $this->write(
            'delete',
            $table,
            fn () => $this->sql->delete($table, $conditions),
            fn () => $this->mongoDb->rowStorage->delete($table, $conditions),
        );
    }

    public function lock(string $table, array $conditions, string $column): void
    {
        $this->write(
            'lock',
            $table,
            fn () => $this->sql->lock($table, $conditions, $column),
            fn () => $this->mongoDb->rowStorage->lock($table, $conditions, $column),
        );
    }

    public function isTransactionActive(): bool
    {
        return $this->sql->isTransactionActive();
    }

    public function transactional(Closure $changes): void
    {
        $this->synchronize();

        $this->sql->transactional(fn () => $this->mongoDb->rowStorage->transactional($changes));

        $this->throwDifference();
    }

    /**
     * @param \Closure(): array<int, array<string, mixed>> $sql
     * @param \Closure(): array<int, array<string, mixed>> $mongoDb
     *
     * @return array<int, array<string, mixed>>
     */
    private function compare(string $operation, Closure $sql, Closure $mongoDb, bool $isOrdered = false): array
    {
        $this->synchronize();

        try {
            $rows = $sql();
        } catch (TableNotFoundException $e) {
            // Every collection exists for MongoDB
            throw $e;
        } catch (Throwable $t) {
            $this->assertRefused($operation, $t, $mongoDb);

            throw $t;
        }

        $this->assertSameRows($operation, $rows, $mongoDb(), $isOrdered);

        return $rows;
    }

    private function write(string $operation, string $table, Closure $sql, Closure $mongoDb): void
    {
        if ($this->isPlatformTable($table)) {
            $sql();

            return;
        }

        $this->synchronize();

        try {
            $sql();
        } catch (TableNotFoundException $e) {
            // Every collection exists for MongoDB
            throw $e;
        } catch (Throwable $t) {
            $this->assertRefused($operation, $t, $mongoDb);

            throw $t;
        }

        $mongoDb();
        $this->compareRows($operation, $table);
    }

    private function isPlatformTable(string $table): bool
    {
        return str_starts_with($table, 'ibexa_');
    }

    private function compareRows(string $operation, string $table): void
    {
        $this->knownChanges = $this->countChanges();

        $this->assertSameRows(
            sprintf('rows after %s in %s', $operation, $table),
            $this->connection->fetchAllAssociative('SELECT * FROM ' . $table),
            $this->mongoDb->connection->find($table),
            false,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $sqlRows
     * @param array<int, array<string, mixed>> $mongoDbRows
     */
    private function assertSameRows(string $operation, array $sqlRows, array $mongoDbRows, bool $isOrdered): void
    {
        ++self::$comparisons;

        // The tables of the tests can have fewer columns, as those of an older version of Exponential Layouts
        $columns = $sqlRows[0] ?? [];
        $mongoDbRows = array_map(static fn (array $row): array => count($columns) > 0 ? array_intersect_key($row, $columns) : $row, $mongoDbRows);

        try {
            Assert::assertSame($this->normalize($sqlRows, $isOrdered), $this->normalize($mongoDbRows, $isOrdered), 'SQL and MongoDB differ: ' . $operation);
        } catch (AssertionFailedError $e) {
            self::$difference ??= $e;

            throw $e;
        }
    }

    private function assertRefused(string $operation, Throwable $t, Closure $mongoDb): void
    {
        try {
            $mongoDb();
        } catch (Throwable $mongoDbError) {
            if ($t instanceof DBALException || $mongoDbError instanceof $t) {
                return;
            }

            Assert::fail(sprintf('SQL refuses "%s" with %s, MongoDB with %s', $operation, get_debug_type($t), get_debug_type($mongoDbError)));
        }

        Assert::fail(sprintf('SQL refuses "%s" with %s, MongoDB does not', $operation, get_debug_type($t)));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return string[]
     */
    private function normalize(array $rows, bool $isOrdered): array
    {
        $lines = array_map(
            static function (array $row): string {
                ksort($row);

                return json_encode(
                    array_map(static fn (mixed $value): ?string => $value !== null ? (string) $value : null, $row),
                    JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT,
                );
            },
            $rows,
        );

        if (!$isOrdered) {
            sort($lines);
        }

        return $lines;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed> $conditions
     *
     * @return array<int, array<string, mixed>>
     */
    private function filterPrefix(array $rows, array $conditions): array
    {
        foreach ($conditions as $column => $condition) {
            $prefix = is_array($condition) ? $condition['prefix'] ?? null : null;
            if (is_string($prefix)) {
                $rows = array_filter($rows, static fn (array $row): bool => str_starts_with((string) $row[$column], $prefix));
            }
        }

        return array_values($rows);
    }

    /**
     * SQLite uses the ID of a deleted row again, and MongoDB never does. The next operations need the same ID.
     */
    private function setId(string $table, int $mongoDbId, int $sqlId): void
    {
        if ($mongoDbId !== $sqlId) {
            $this->mongoDb->connection->update($table, ['id' => $mongoDbId], ['$set' => ['id' => $sqlId]]);
        }

        $this->mongoDb->idGenerator->notice($table, 'id', $sqlId);
    }

    /**
     * Brings MongoDB to the state of the SQL database, if the test changed that one itself.
     */
    private function synchronize(): void
    {
        $this->throwDifference();

        if ($this->connection->isTransactionActive() !== $this->mongoDb->connection->isTransactionActive()) {
            $this->endTransaction();
            $this->knownChanges = -1;

            if ($this->connection->isTransactionActive()) {
                $this->mongoDb->connection->beginTransaction();
            }
        }

        $changes = $this->countChanges();
        if ($changes === $this->knownChanges) {
            return;
        }

        $tables = $this->connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'table'");
        foreach ($this->mongoDb->definitions->getNames() as $collection) {
            if (!str_starts_with($collection, 'explayouts_') && !in_array($collection, $tables, true)) {
                continue;
            }

            $this->mongoDb->connection->delete($collection, []);
            if (!in_array($collection, $tables, true)) {
                continue;
            }

            $defaults = $this->mongoDb->definitions->getDefaults($collection);
            $rows = $this->connection->fetchAllAssociative('SELECT * FROM ' . $collection);
            Assert::assertSame([], array_keys(array_diff_key($rows[0] ?? [], $defaults)), sprintf('Columns of %s are not declared', $collection));

            $this->mongoDb->connection->insertMany(
                $collection,
                array_map(fn (array $row): array => $this->mongoDb->storage->toDocument($collection, $row) + $defaults, $rows),
            );

            if ($this->mongoDb->definitions->getCounterField($collection) === 'id') {
                $this->mongoDb->idGenerator->notice($collection, 'id', max([0, ...array_map(static fn (array $row): int => (int) $row['id'], $rows)]));
            }
        }

        $this->knownChanges = $changes;
    }

    private function countChanges(): int
    {
        return (int) $this->connection->fetchOne('SELECT total_changes()');
    }

    private function endTransaction(): void
    {
        while ($this->mongoDb->connection->isTransactionActive()) {
            $this->mongoDb->connection->rollBack();
        }
    }

    private function throwDifference(): void
    {
        if (self::$difference !== null) {
            $difference = self::$difference;
            self::$difference = null;

            throw $difference;
        }
    }
}
