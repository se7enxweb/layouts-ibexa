<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Persistence\MongoDb;

use Ibexa\DoctrineSchema\MongoDb\Connection;
use Netgen\Layouts\Persistence\TransactionHandlerInterface;

/**
 * @internal
 */
final class TransactionHandler implements TransactionHandlerInterface
{
    public function __construct(
        private Connection $connection,
    ) {}

    public function beginTransaction(): void
    {
        $this->connection->beginTransaction();
    }

    public function commitTransaction(): void
    {
        $this->connection->commit();
    }

    public function rollbackTransaction(): void
    {
        $this->connection->rollBack();
    }
}
