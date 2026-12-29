<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Doctrine;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Telemetry\Metrics\MeterProvider;
use Shopware\Core\Framework\Telemetry\Metrics\Metric\ConfiguredMetric;

#[Package('framework')]
class RetryableTransaction
{
    /**
     * Executes the given closure inside a DBAL transaction. In case of a retryable database error the transaction is
     * rolled back and the closure will be retried. Because it may run multiple times the closure should not cause any
     * side effects outside its own scope.
     *
     * @template TReturn of mixed
     *
     * @param \Closure(Connection): TReturn $closure
     *
     * @return TReturn
     */
    public static function retryable(Connection $connection, \Closure $closure)
    {
        return self::retry($connection, $closure, 0, $connection->getTransactionNestingLevel(), null);
    }

    /**
     * @internal
     *
     * @template TReturn of mixed
     *
     * @param \Closure(Connection): TReturn $closure
     * @param \Closure(): bool $shouldRetry Stops retries before callbacks with side effects are replayed
     *
     * @return TReturn
     */
    public static function retryableWithPredicate(Connection $connection, \Closure $closure, \Closure $shouldRetry)
    {
        return self::retry($connection, $closure, 0, $connection->getTransactionNestingLevel(), $shouldRetry);
    }

    /**
     * Executes the given closure inside a DBAL transaction. In case of a retryable database error the transaction is
     * rolled back. There are no retries. If a missing-savepoint exception masks the retryable database error, the
     * underlying exception is re-thrown.
     *
     * @template TReturn of mixed
     *
     * @param \Closure(Connection): TReturn $closure
     *
     * @return TReturn
     */
    public static function transactional(Connection $connection, \Closure $closure)
    {
        if (AtomicScope::canJoin($connection)) {
            return AtomicScope::join($connection, $closure);
        }

        $originalNestingLevel = $connection->getTransactionNestingLevel();
        try {
            return $connection->transactional($closure);
        } catch (\Throwable $e) {
            AtomicScope::recordLostTransaction($connection, $e);

            if ($originalNestingLevel > 0) {
                // If this RetryableTransaction was executed inside another transaction, do not retry this nested
                // transaction. Remember that the whole (outermost) transaction was already rolled back by the database
                // when any retryable database exception is thrown.
                // Rethrow the exception here so only the outermost transaction is retried which in turn includes this
                // nested transaction.
                throw $e;
            }

            // after failure and rollback in transactional we need to make sure the nesting level
            // is correct (see https://github.com/doctrine/dbal/issues/6651) and transaction is rolled back
            // it's safe to assume that correct nesting level is 0, as we check for transaction nesting level
            // in condition above
            self::fixConnection($connection);

            // The transactionNestingLevel is fixed, so this won't cause follow-up issues. A missing-savepoint
            // exception can mask the database error which caused the rollback, so expose that underlying error.
            $exception = RetryableExceptionDetector::unwrap($e);

            throw $exception;
        }
    }

    /**
     * Executes the given closure as one all-or-nothing unit. Nested transactions of the closure, including those of DAL
     * writes, join it instead of creating a savepoint each. That saves two database round trips per nested transaction.
     *
     * The price: A nested write can not be undone on its own anymore. If one fails and its exception is caught, the whole
     * unit is rolled back and an exception is thrown at the end. Wrap writes which are allowed to fail in `recoverable()`.
     *
     * After a deadlock further nested transactions are refused. Statements which are executed on the connection directly
     * can not be guarded, so do not catch their deadlocks.
     *
     * There are no retries. Inside another atomic transaction it joins that one. Inside any other transaction it creates
     * a single savepoint, so a failure does not affect the outer transaction.
     *
     * @template TReturn of mixed
     *
     * @param \Closure(Connection): TReturn $closure
     *
     * @return TReturn
     */
    public static function atomic(Connection $connection, \Closure $closure)
    {
        if (AtomicScope::canJoin($connection)) {
            return AtomicScope::join($connection, $closure);
        }

        /** @var \ArrayObject<int, \Throwable> $failures */
        $failures = new \ArrayObject();
        try {
            return self::transactional($connection, static function (Connection $connection) use ($closure, $failures) {
                try {
                    return AtomicScope::open($connection, $closure);
                } catch (\Throwable $e) {
                    $failures->append($e);

                    throw $e;
                }
            });
        } catch (\Throwable $e) {
            // The rollback fails as well if the database has already ended the transaction, which would mask the cause
            throw $failures->getIterator()->current() ?? $e;
        }
    }

    /**
     * Executes the given closure so that the caller can catch its exception and continue with an outer transaction. Only
     * the writes of the closure are undone, even inside an `atomic()` transaction. There are no retries.
     *
     * Errors which made the database roll back the outer transaction, for example deadlocks, are not recoverable.
     *
     * @template TReturn of mixed
     *
     * @param \Closure(Connection): TReturn $closure
     *
     * @return TReturn
     */
    public static function recoverable(Connection $connection, \Closure $closure)
    {
        return AtomicScope::suspend(
            $connection,
            static fn (Connection $connection) => self::transactional($connection, $closure),
        );
    }

    /**
     * @template TReturn of mixed
     *
     * @param \Closure(Connection): TReturn $closure The function to execute transactionally.
     * @param (\Closure(): bool)|null $shouldRetry
     *
     * @return TReturn
     */
    private static function retry(Connection $connection, \Closure $closure, int $counter, int $transactionNestingLevel, ?\Closure $shouldRetry)
    {
        if (AtomicScope::canJoin($connection)) {
            return AtomicScope::join($connection, $closure);
        }

        ++$counter;
        try {
            return $connection->transactional($closure);
        } catch (\Throwable $e) {
            AtomicScope::recordLostTransaction($connection, $e);

            if ($transactionNestingLevel > 0) {
                // If this RetryableTransaction was executed inside another transaction, do not retry this nested
                // transaction. Remember that the whole (outermost) transaction was already rolled back by the database
                // when any retryable database exception is thrown.
                // Rethrow the exception here so only the outermost transaction is retried which in turn includes this
                // nested transaction.
                throw $e;
            }

            // after failure and rollback in transactional we need to make sure the nesting level
            // is correct (see https://github.com/doctrine/dbal/issues/6651) and transaction is rolled back
            // it's safe to assume that correct nesting level is 0, as we check for transaction nesting level
            // in condition above
            self::fixConnection($connection);

            $retryableException = RetryableExceptionDetector::detect($e);

            if ($retryableException) {
                MeterProvider::meter()?->emit(new ConfiguredMetric('database.locks.count', 1));
            }

            if ($counter > 10 || !$retryableException || ($shouldRetry !== null && !$shouldRetry())) {
                $exception = RetryableExceptionDetector::unwrap($e);

                throw $exception;
            }

            // Randomize sleep to prevent same execution delay for multiple statements
            usleep(random_int(10, 20));

            return self::retry($connection, $closure, $counter, $transactionNestingLevel, $shouldRetry);
        }
    }

    private static function fixConnection(Connection $connection): void
    {
        if ($connection->getTransactionNestingLevel() > 0) {
            $reflectionProperty = new \ReflectionProperty(Connection::class, 'transactionNestingLevel');
            $reflectionProperty->setValue($connection, 1);
            // it could happen that transaction was already rolled back in the transactional method.
            // if case reported - need to catch specific exception
            $connection->rollBack();
        }
    }
}
