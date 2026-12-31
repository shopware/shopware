<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Doctrine;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal use RetryableTransaction::atomic() and RetryableTransaction::recoverable()
 *
 * Tracks the innermost all-or-nothing transaction of a connection, which nested transactions join.
 */
#[Package('framework')]
final class AtomicScope
{
    /**
     * @var \WeakMap<Connection, self>|null
     */
    private static ?\WeakMap $innermost = null;

    private ?\Throwable $failure = null;

    /**
     * Set when the database ended the transaction, while DBAL still considers it open.
     */
    private ?\Throwable $lostBy = null;

    /**
     * @param int|null $nestingLevel null for a suspended scope, which nested transactions do not join
     */
    private function __construct(
        private readonly ?self $parent,
        private readonly ?int $nestingLevel,
    ) {
    }

    /**
     * Must be called inside the transaction or savepoint which is rolled back when this method throws.
     *
     * @template TReturn
     *
     * @param \Closure(Connection): TReturn $closure
     *
     * @return TReturn
     */
    public static function open(Connection $connection, \Closure $closure)
    {
        $scope = new self(self::$innermost[$connection] ?? null, $connection->getTransactionNestingLevel());
        $result = self::with($connection, $scope, $closure);

        $failure = $scope->failure ?? $scope->lostBy;
        if ($failure !== null) {
            // The writes of the failed part can not be undone on their own, so committing would persist half of them.
            throw DataAbstractionLayerException::atomicTransactionFailed($failure);
        }

        return $result;
    }

    /**
     * Nested transactions of the closure do not join the scope, but use savepoints again.
     *
     * @template TReturn
     *
     * @param \Closure(Connection): TReturn $closure
     *
     * @return TReturn
     */
    public static function suspend(Connection $connection, \Closure $closure)
    {
        $scope = self::$innermost[$connection] ?? null;
        if ($scope === null) {
            return $closure($connection);
        }

        return self::with($connection, new self($scope, null), $closure);
    }

    /**
     * A transaction which was opened on the connection directly is not known to the scope and is not joined.
     *
     * @throws DataAbstractionLayerException if the transaction is lost, because further writes would be committed immediately
     */
    public static function canJoin(Connection $connection): bool
    {
        $scope = self::$innermost[$connection] ?? null;
        if ($scope?->lostBy !== null) {
            throw DataAbstractionLayerException::atomicTransactionFailed($scope->lostBy);
        }

        return $scope !== null && $scope->nestingLevel === $connection->getTransactionNestingLevel();
    }

    /**
     * @template TReturn
     *
     * @param \Closure(Connection): TReturn $closure
     *
     * @return TReturn
     */
    public static function join(Connection $connection, \Closure $closure)
    {
        $scope = self::$innermost[$connection] ?? null;
        \assert($scope !== null);

        try {
            return $closure($connection);
        } catch (\Throwable $e) {
            $scope->failure ??= $e;
            self::recordLostTransaction($connection, $e);

            throw $e;
        }
    }

    /**
     * A deadlock rolls back the whole transaction, not only the innermost savepoint, so it affects all outer scopes.
     */
    public static function recordLostTransaction(Connection $connection, \Throwable $e): void
    {
        $scope = self::$innermost[$connection] ?? null;
        if ($scope === null || !RetryableExceptionDetector::isTransactionLost($e)) {
            return;
        }

        for (; $scope !== null; $scope = $scope->parent) {
            $scope->lostBy ??= $e;
        }
    }

    /**
     * @template TReturn
     *
     * @param \Closure(Connection): TReturn $closure
     *
     * @return TReturn
     */
    private static function with(Connection $connection, self $scope, \Closure $closure)
    {
        $innermost = self::$innermost ??= new \WeakMap();
        $innermost[$connection] = $scope;

        try {
            return $closure($connection);
        } catch (\Throwable $e) {
            self::recordLostTransaction($connection, $e);

            throw $e;
        } finally {
            if ($scope->parent === null) {
                unset($innermost[$connection]);
            } else {
                $innermost[$connection] = $scope->parent;
            }
        }
    }
}
