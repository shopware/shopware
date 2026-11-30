<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Search;

use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * @final
 *
 * @deprecated tag:v6.8.0 - Use the SearchConfigLoader service, which memoizes configuration without a persistent cache.
 *
 * @phpstan-import-type SearchConfig from SearchConfigLoader
 */
// @phpstan-ignore shopware.deprecatedServiceFeatureTag (Symfony transfers the inactiveFeature tag to the outer memoizing decorator.)
#[Package('framework')]
class CachedSearchConfigLoader extends SearchConfigLoader
{
    final public const CACHE_KEY = 'search-config';

    /**
     * @internal
     */
    public function __construct(
        private readonly SearchConfigLoader $decorated,
        private readonly CacheInterface $cache,
        private readonly CacheTagCollector $cacheTagCollector,
        private readonly bool $usePersistentCache = true,
    ) {
        if ($this->usePersistentCache) {
            Feature::triggerDeprecationOrThrow(
                'v6.8.0.0',
                Feature::deprecatedClassMessage(self::class, 'v6.8.0.0', SearchConfigLoader::class)
            );
        }
    }

    /**
     * @return array<SearchConfig>
     */
    public function load(Context $context): array
    {
        if ($this->usePersistentCache) {
            Feature::triggerDeprecationOrThrow(
                'v6.8.0.0',
                Feature::deprecatedClassMessage(self::class, 'v6.8.0.0', SearchConfigLoader::class)
            );
        }

        $this->cacheTagCollector->addTag(self::CACHE_KEY);

        // Keep existing service decorators in the chain until the 6.8 removal.
        if (!$this->usePersistentCache) {
            return $this->decorated->load($context);
        }

        $key = self::CACHE_KEY . '-' . implode('-', $context->getLanguageIdChain());

        return $this->cache->get($key, function (ItemInterface $item) use ($context): array {
            $item->tag(self::CACHE_KEY);

            return $this->decorated->load($context);
        });
    }
}
