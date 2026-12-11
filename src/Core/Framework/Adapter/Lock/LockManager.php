<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Lock;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

/**
 * Provides the common lock workflows of the platform on top of Symfony's lock component.
 *
 * This is a facade over symfony/lock, not an abstraction of it: the returned locks are Symfony's
 * LockInterface, and failures of the lock store surface as Symfony's lock exceptions.
 *
 * Pick the method by two questions:
 *
 * 1. Does the protected work start and end in the same call?
 *    Yes: runIfFree() and waitAndRun() own the lock and always release it, also when the callback throws.
 *    No:  acquireIfFree() and waitAndAcquire() hand the lock to the caller, who must release it.
 * 2. Should the call wait for a lock that is currently held elsewhere?
 *    No:  runIfFree() and acquireIfFree(). A held lock is part of the normal control flow:
 *         acquireIfFree() returns null, runIfFree() runs the fallback. Neither throws for a held lock.
 *    Yes: waitAndRun() and waitAndAcquire(). They block until the lock is free, so a held lock never surfaces.
 *
 * Whether a wait* call blocks natively or polls depends on the configured store: stores implementing
 * BlockingStoreInterface block, all others (Redis, database, ...) poll until the lock is free or the
 * holder's TTL expires. There is no wait timeout.
 *
 * @experimental stableVersion:v6.8.0
 *
 * @final
 */
#[Package('framework')]
class LockManager
{
    /**
     * Mirrors the default of Symfony's LockFactory, pinned here so the helper's behavior is explicit.
     */
    public const DEFAULT_TTL = 300.0;

    /**
     * @internal
     */
    public function __construct(private readonly LockFactory $lockFactory)
    {
    }

    /**
     * Runs the callback while holding the lock and always releases it afterwards.
     *
     * When the lock is held elsewhere, the fallback runs instead. The fallback decides what a held
     * lock means for the caller: return a default value, or throw a domain exception.
     *
     * @template T
     *
     * @param \Closure(): T $callback
     * @param \Closure(): T $onLocked
     *
     * @throws LockException when the lock store fails, the lock expired before use, or the release fails
     *
     * @return T
     */
    public function runIfFree(
        string $key,
        \Closure $callback,
        \Closure $onLocked,
        float $ttl = self::DEFAULT_TTL,
    ): mixed {
        $lock = $this->acquireIfFree($key, $ttl);

        if ($lock === null) {
            return $onLocked();
        }

        return $this->runAndRelease($lock, $callback);
    }

    /**
     * Waits until the lock is free, runs the callback while holding it and always releases it afterwards.
     *
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @throws LockException when the lock store fails, the lock expired before use, or the release fails
     *
     * @return T
     */
    public function waitAndRun(string $key, \Closure $callback, float $ttl = self::DEFAULT_TTL): mixed
    {
        return $this->runAndRelease($this->waitAndAcquire($key, $ttl), $callback);
    }

    /**
     * Acquires the lock without waiting and hands it to the caller, who must release it.
     *
     * @throws LockException when the lock store fails or the lock expired before use
     *
     * @return LockInterface|null null when the lock is held elsewhere
     */
    public function acquireIfFree(string $key, float $ttl = self::DEFAULT_TTL): ?LockInterface
    {
        $lock = $this->lockFactory->createLock($key, $ttl);

        return $lock->acquire() ? $lock : null;
    }

    /**
     * Waits until the lock is free, acquires it and hands it to the caller, who must release it.
     *
     * @throws LockException when the lock store fails or the lock expired before use
     */
    public function waitAndAcquire(string $key, float $ttl = self::DEFAULT_TTL): LockInterface
    {
        $lock = $this->lockFactory->createLock($key, $ttl);
        $lock->acquire(true);

        return $lock;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @return T
     */
    private function runAndRelease(LockInterface $lock, \Closure $callback): mixed
    {
        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }
}
