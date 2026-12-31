<?php declare(strict_types=1);

namespace Shopware\Core\System\NumberRange\ValueGenerator\Pattern\IncrementStorage;

use Shopware\Core\Framework\Adapter\Cache\RedisConnectionFactory;
use Shopware\Core\Framework\Adapter\Lock\LockManager;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Deprecation\BCChange\BecomesInternal;
use Shopware\Core\Framework\Deprecation\BCChange\ParameterTypeNarrowing;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\System\NumberRange\NumberRangeCollection;
use Symfony\Component\Lock\LockFactory;

/**
 * @phpstan-import-type RedisTypeHint from RedisConnectionFactory
 */
#[Package('framework')]
class IncrementRedisStorage extends AbstractIncrementStorage
{
    private readonly LockManager $lockManager;

    /**
     * @param RedisTypeHint $redis
     * @param EntityRepository<NumberRangeCollection> $numberRangeRepository
     */
    #[BecomesInternal(version: 'v6.8.0', description: 'The constructor of this DI service may change without notice.')]
    #[ParameterTypeNarrowing(
        version: 'v6.8.0',
        parameterName: 'lockFactory',
        newType: LockManager::class,
        description: 'Pass the LockManager service instead of the LockFactory.'
    )]
    public function __construct(
        /**
         * @phpstan-ignore shopware.propertyNativeType (Cannot type natively, as Symfony might change the implementation in the future)
         */
        private $redis,
        LockFactory|LockManager $lockFactory,
        private readonly EntityRepository $numberRangeRepository
    ) {
        if ($lockFactory instanceof LockFactory) {
            Feature::triggerDeprecationOrThrow(
                'v6.8.0.0',
                'Constructing IncrementRedisStorage with a LockFactory is deprecated, pass the LockManager service instead.'
            );

            $lockFactory = new LockManager($lockFactory);
        }

        $this->lockManager = $lockFactory;
    }

    /**
     * {@inheritDoc}
     * This implementation focuses on getting the next increment value in a fast, non-blocking, atomic way
     * However some tradeoffs have to be made in the case that
     * the start value of the pattern is changed and simultaneous requests to reserve the next increment are made
     * this implementation is ensured to not block requests and will not produce the value twice, but at the tradeoff
     * that the continuity of the number ranges is not guaranteed in those edge cases
     */
    public function reserve(array $config): int
    {
        $key = $this->getKey($config['id']);
        $increment = $this->redis->incr($key);
        \assert(\is_int($increment));
        $start = $config['start'] ?? 1;

        // in the normal flow where the increment value is greater or equals the configured start value
        // we can use the stored increment value as is, thus we are atomic and don't need locking in the normal case
        if ($increment >= $start) {
            return $increment;
        }

        // if the configured start value is greater than the current increment
        // we need a lock so that the value be only set once to the start value
        return $this->lockManager->runIfFree(
            'number-range-' . $config['id'],
            function () use ($key, $start, $increment): int {
                // to set the current increment to the new configured start we use incrementBy, rather than simply setting the new start value
                // to prevent issues where maybe the increment value is already increment to higher value by competing requests
                $newIncr = $this->redis->incrBy($key, $start - $increment); // // @phpstan-ignore-line - because multiple redis implementations phpstan doesn't like this
                \assert(\is_int($newIncr));

                return $newIncr;
            },
            static fn (): int => $increment,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function preview(array $config): int
    {
        $lastNumber = $this->redis->get($this->getKey($config['id']));
        $start = $config['start'] ?? 1;

        if (!$lastNumber || (int) $lastNumber < $start) {
            return $start;
        }

        return (int) $lastNumber + 1;
    }

    /**
     * {@inheritDoc}
     * We fetch all number range ids from the database and try to get the value stored for them in redis.
     * We don't use the `KEYS` command in redis to find all stored keys, because that would search the whole keyspace which can be huge
     */
    public function list(): array
    {
        $numberRangeIds = $this->getNumberRangeIds();
        $states = [];

        foreach ($numberRangeIds as $id) {
            $state = $this->redis->get($this->getKey($id));

            if (!$state) {
                continue;
            }

            $states[$id] = (int) $state;
        }

        return $states;
    }

    /**
     * {@inheritDoc}
     */
    public function set(string $configurationId, int $value): void
    {
        $this->redis->set($this->getKey($configurationId), $value);
    }

    public function increaseToAtLeast(string $configurationId, int $value): void
    {
        $key = $this->getKey($configurationId);
        $this->lockManager->waitAndRun(
            'number-range-' . $configurationId,
            function () use ($key, $value): void {
                $currentValue = $this->redis->get($key);
                $currentValue = $currentValue === false || $currentValue === null ? 0 : (int) $currentValue;

                $increment = $value - $currentValue;
                if ($increment <= 0) {
                    return;
                }

                $this->redis->incrBy($key, $increment); // @phpstan-ignore-line - because multiple redis implementations phpStan doesn't like this
            },
        );
    }

    public function getDecorated(): AbstractIncrementStorage
    {
        throw new DecorationPatternException(self::class);
    }

    private function getKey(string $id): string
    {
        return 'number_range:' . $id;
    }

    /**
     * @return list<string>
     */
    private function getNumberRangeIds(): array
    {
        return $this->numberRangeRepository->searchIds(new Criteria(), Context::createDefaultContext())->getIds();
    }
}
