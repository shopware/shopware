<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Test\Cache;

use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * In-memory cache adapter for the test environment that survives kernel service resets
 * (e.g. worker-mode runtimes) and only drops entries when cleared explicitly via clear().
 *
 * Accepts the leading $namespace argument that Symfony's CachePoolPass injects for non-core adapters.
 *
 * @internal
 */
#[Package('framework')]
class ResetSafeArrayAdapter extends ArrayAdapter
{
    public function __construct(
        string $namespace = '', // @phpstan-ignore constructor.unusedParameter (Symfony CachePoolPass injects the pool namespace as arg 0 for custom adapters)
        int $defaultLifetime = 0,
        bool $storeSerialized = true,
        float $maxLifetime = 0,
        int $maxItems = 0,
        ?ClockInterface $clock = null,
    ) {
        parent::__construct($defaultLifetime, $storeSerialized, $maxLifetime, $maxItems, $clock);
    }

    public function reset(): void
    {
    }
}
