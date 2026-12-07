<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableWriteTransaction;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Every write of an existing layout's `layout` column through {@see LayoutRevisionService} runs under this one
 * lock, so a publish and a mutation of the same layout serialize instead of overwriting each other. The creating
 * row of `LayoutRevisionService::write()` takes no row lock, because no row exists yet.
 * The lock is taken before anything else is read: under REPEATABLE READ the transaction's snapshot starts at its
 * first plain read, which then already sees the write of the transaction this one waited for. That holds only when
 * `run()` opens the outermost transaction: nested in one that has already read, the lock still serializes writers,
 * but the plain reads see the outer snapshot. No caller may therefore call it inside a transaction of its own.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\LayoutRowLockTest
 */
#[Package('framework')]
readonly class LayoutRowLock
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * A deadlock between two layouts, which the lock does not serialize, retries the whole operation until a nested
     * DAL write starts its success callbacks. A listener on that write's pre-write events therefore runs once per
     * attempt, and a success callback at most once, possibly for a write a later deadlock rolls back.
     *
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T
     */
    public function run(string $layoutId, \Closure $operation): mixed
    {
        return RetryableWriteTransaction::retryable($this->connection, function () use ($layoutId, $operation): mixed {
            $locked = $this->connection->fetchOne(
                <<<'SQL'
                    SELECT 1 FROM `content_layout` WHERE `id` = :id FOR UPDATE
                    SQL,
                ['id' => Uuid::fromHexToBytes($layoutId)],
            );

            if ($locked === false) {
                throw ContentSystemException::contentLayoutNotFound($layoutId);
            }

            return $operation();
        });
    }

    /**
     * Locks every existing layout of `$layoutIds` in one statement, in primary key order, before `$operation` reads
     * anything. An id no layout has yet is handed to `$operation` as missing rather than rejected, so it can create it.
     *
     * @template T
     *
     * @param list<string> $layoutIds
     * @param \Closure(array<string, true>): T $operation receives the locked ids
     *
     * @return T
     */
    public function runAll(array $layoutIds, \Closure $operation): mixed
    {
        return RetryableWriteTransaction::retryable($this->connection, function () use ($layoutIds, $operation): mixed {
            $locked = $this->connection->fetchFirstColumn(
                <<<'SQL'
                    SELECT LOWER(HEX(`id`)) FROM `content_layout` WHERE `id` IN (:ids) ORDER BY `id` FOR UPDATE
                    SQL,
                ['ids' => Uuid::fromHexToBytesList($layoutIds)],
                ['ids' => ArrayParameterType::BINARY],
            );

            return $operation(array_fill_keys(array_map('strval', $locked), true));
        });
    }
}
