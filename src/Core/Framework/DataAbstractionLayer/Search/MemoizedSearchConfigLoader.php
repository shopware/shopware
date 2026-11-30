<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Search;

use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Adapter\Cache\InvalidateCacheEvent;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 *
 * @phpstan-import-type SearchConfig from SearchConfigLoader
 */
#[Package('framework')]
class MemoizedSearchConfigLoader extends SearchConfigLoader implements ResetInterface
{
    /**
     * @var array<string, array<SearchConfig>>
     */
    private array $configs = [];

    public function __construct(
        private readonly SearchConfigLoader $decorated,
        private readonly CacheTagCollector $cacheTagCollector,
    ) {
    }

    public function load(Context $context): array
    {
        $this->cacheTagCollector->addTag('search-config');

        $key = implode('-', $context->getLanguageIdChain());

        return $this->configs[$key] ??= $this->decorated->load($context);
    }

    public function reset(): void
    {
        $this->configs = [];
    }

    public function invalidate(InvalidateCacheEvent $event): void
    {
        if (\in_array('search-config', $event->getKeys(), true)) {
            $this->reset();
        }
    }
}
