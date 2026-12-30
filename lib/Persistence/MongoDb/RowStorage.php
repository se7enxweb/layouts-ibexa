<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Persistence\MongoDb;

use Closure;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use InvalidArgumentException;
use Netgen\Layouts\Persistence\Exponential\RowStorageInterface;
use Throwable;

use function array_chunk;
use function array_column;
use function array_diff_key;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function ksort;
use function sprintf;

use const SORT_STRING;

/**
 * Rows of the tables of Exponential Layouts in the collections which have the same names in MongoDB.
 *
 * A row has every column that Collections or the content kernel declares, with its default if the document does not have
 * the field. Fields which are not declared, of a newer version of Exponential Layouts for example, are part of the row
 * too, so they are not lost when a layout is copied.
 *
 * A collection which does not exist is an empty one for MongoDB. So every table counts as existing.
 *
 * @internal
 */
final class RowStorage implements RowStorageInterface
{
    private const array OPERATORS = ['in', 'lt', 'prefix'];

    /**
     * IDs in one query. MongoDB refuses a query of more than 16 MB, which is about a million IDs.
     */
    private const int MAX_IDS = 10000;

    /**
     * Is only in a document between two writes of the same transaction, so nobody else ever sees it.
     */
    private const string LOCK_FIELD = 'platform_lock';

    public function __construct(
        private Storage $storage,
        private CollectionDefinitions $definitions,
    ) {}

    /**
     * The layouts of the platform have no collections. All layouts are those of Exponential Layouts.
     */
    public function canHavePlatformTables(): bool
    {
        return false;
    }

    public function find(string $table, array $conditions = [], array $order = [], ?int $limit = null, array $columns = []): array
    {
        $sort = array_map(static fn (string $direction): int => $direction === 'DESC' ? -1 : 1, $order);

        if (count($columns) > 0) {
            return $this->storage->findColumns($table, $columns, $this->getFilter($table, $conditions), $sort, $limit ?? 0);
        }

        $options = [];
        if (count($sort) > 0) {
            $options['sort'] = $sort;
        }

        if ($limit !== null) {
            $options['limit'] = $limit;
        }

        return array_map(
            fn (array $document): array => $this->definitions->toRow($table, $document) + $document,
            $this->storage->getConnection()->find($table, $this->getQuery($table, $conditions), $options),
        );
    }

    public function findDistinct(string $table, string $column): array
    {
        $value = ['$ifNull' => ['$' . $column, $this->definitions->getDefaults($table)[$column]]];

        return array_map(
            fn (array $group): array => [$column => $this->definitions->toStored($table, $column, $group['_id'])],
            $this->storage->getConnection()->aggregate($table, [['$group' => ['_id' => $value]], ['$sort' => ['_id' => 1]]]),
        );
    }

    public function findHighest(string $table, string $column, array $conditions): int
    {
        return (int) ($this->find($table, $conditions, [$column => 'DESC'], 1, [$column])[0][$column] ?? 0);
    }

    public function findBlockLanguages(array $layoutIds): array
    {
        return $this->storage->readAtOnce(
            function () use ($layoutIds): array {
                $languages = [];

                foreach (array_chunk($layoutIds, self::MAX_IDS) as $someLayoutIds) {
                    $blocks = $this->find('explayouts_block', ['layout_id' => ['in' => $someLayoutIds]], [], null, ['id', 'layout_id']);
                    $layoutsByBlock = array_column($blocks, 'layout_id', 'id');

                    foreach (array_chunk(array_keys($layoutsByBlock), self::MAX_IDS) as $blockIds) {
                        $translations = $this->find(
                            'explayouts_block_parameter_translation',
                            ['block_id' => ['in' => $blockIds]],
                            [],
                            null,
                            ['block_id', 'language_code'],
                        );

                        foreach ($translations as $translation) {
                            $language = ['layout_id' => $layoutsByBlock[$translation['block_id']], 'language_code' => $translation['language_code']];
                            $languages[$language['language_code'] . ' ' . $language['layout_id']] = $language;
                        }
                    }
                }

                ksort($languages, SORT_STRING);

                return array_values($languages);
            },
        );
    }

    public function findEnabledRulesWithTargets(array $targetTypes): array
    {
        return $this->storage->readAtOnce(
            function () use ($targetTypes): array {
                $rules = $this->find('explayouts_rule', ['enabled' => 1], ['priority' => 'DESC', 'id' => 'DESC']);

                $targetsByRule = [];
                foreach (array_chunk(array_column($rules, 'id'), self::MAX_IDS) as $ruleIds) {
                    $targets = $this->find(
                        'explayouts_rule_target',
                        ['rule_id' => ['in' => $ruleIds], 'target_type' => ['in' => array_values($targetTypes)]],
                        ['id' => 'ASC'],
                    );

                    foreach ($targets as $target) {
                        $targetsByRule[$target['rule_id']][] = ['target_type' => $target['target_type'], 'target_value' => $target['target_value']];
                    }
                }

                $rows = [];
                foreach ($rules as $rule) {
                    foreach ($targetsByRule[$rule['id']] ?? [] as $target) {
                        $rows[] = $target + $rule;
                    }
                }

                return $rows;
            },
        );
    }

    public function readIfTableExists(Closure $read): array
    {
        return $read();
    }

    public function insert(string $table, array $row): int
    {
        if ($this->definitions->getCounterField($table) === null) {
            throw new InvalidArgumentException(sprintf('The rows of "%s" have no ID.', $table));
        }

        return (int) $this->insertRow($table, $row);
    }

    public function insertWithoutId(string $table, array $row): void
    {
        $this->insertRow($table, $row);
    }

    public function update(string $table, array $conditions, array $values): void
    {
        $this->storage->getConnection()->update($table, $this->getQuery($table, $conditions), ['$set' => $this->toDocument($table, $values)]);
    }

    public function delete(string $table, array $conditions): void
    {
        if (count($conditions) === 0) {
            throw new InvalidArgumentException(sprintf('Refused to delete every row of "%s".', $table));
        }

        $this->storage->getConnection()->delete($table, $this->getQuery($table, $conditions));
    }

    /**
     * MongoDB has no UPDATE which only locks: a document which stays the same is not written. So a field is added and
     * removed again.
     *
     * Another transaction which has the rows is waited for as long as this one has not written anything. Afterwards, the
     * conflict is an exception, and nothing of this transaction is stored.
     */
    public function lock(string $table, array $conditions, string $column): void
    {
        if (!$this->isTransactionActive()) {
            return;
        }

        $connection = $this->storage->getConnection();
        $query = $this->getQuery($table, $conditions);

        $connection->updateWhenFree($table, $query, ['$set' => [self::LOCK_FIELD => 1]]);
        $connection->update($table, $query, ['$unset' => [self::LOCK_FIELD => '']]);
    }

    public function isTransactionActive(): bool
    {
        return $this->storage->getConnection()->isTransactionActive();
    }

    public function transactional(Closure $changes): void
    {
        if ($this->isTransactionActive()) {
            $changes();

            return;
        }

        $connection = $this->storage->getConnection();
        $connection->beginTransaction();

        try {
            $changes();
            $connection->commit();
        } catch (Throwable $t) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $t;
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insertRow(string $table, array $row): ?int
    {
        $counter = $this->definitions->getCounterField($table);
        if ($counter !== null) {
            if (isset($row[$counter])) {
                throw new InvalidArgumentException(sprintf('The rows of "%s" get their ID here.', $table));
            }

            $row[$counter] = $this->storage->getNextId($table);
        }

        $this->storage->getConnection()->insert($table, $this->toDocument($table, $row) + $this->definitions->getDefaults($table));

        return $counter !== null ? $row[$counter] : null;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toDocument(string $table, array $row): array
    {
        $fields = $this->definitions->getDefaults($table);

        return $this->storage->toDocument($table, array_intersect_key($row, $fields)) + array_diff_key($row, $fields);
    }

    /**
     * @param array<string, mixed> $conditions
     *
     * @return array<string, mixed>
     */
    private function getQuery(string $table, array $conditions): array
    {
        return $this->storage->getQuery($table, $this->getFilter($table, $conditions));
    }

    /**
     * The conditions mean the same in a filter of the content kernel, with null for documents without the field too.
     *
     * @param array<string, mixed> $conditions
     *
     * @return array<string, mixed>
     */
    private function getFilter(string $table, array $conditions): array
    {
        foreach ($conditions as $column => $condition) {
            if ($condition === null && !$this->definitions->allowsNull($table, $column)) {
                // A document without the field has the default, so no row is without a value. The storage of the content
                // kernel makes a condition of this which nothing meets, as MongoDB refuses an empty list.
                return ['or' => []];
            }

            foreach (is_array($condition) ? array_keys($condition) : [] as $operator) {
                if (!in_array($operator, self::OPERATORS, true)) {
                    throw new InvalidArgumentException(sprintf('The operator "%s" is not known.', $operator));
                }
            }
        }

        return $conditions;
    }
}
