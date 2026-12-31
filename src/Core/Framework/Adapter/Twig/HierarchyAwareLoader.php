<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig;

use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\Log\Package;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Environment;
use Twig\Loader\ChainLoader;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * Makes the cache key of every template depend on the namespace hierarchy and template scopes of the current reset cycle.
 * Templates created with Environment::createTemplate() bypass the loader and keep one compiled class per process.
 *
 * @final
 */
#[Package('framework')]
class HierarchyAwareLoader implements LoaderInterface, ResetInterface
{
    /**
     * TODO: Reassess this cache once https://github.com/twigphp/Twig/pull/5027 lands in supported Twig versions,
     * including reset and auto-reload behavior.
     *
     * @var array<string, string>
     */
    private array $cacheKeys = [];

    /**
     * @var array<string, bool>
     */
    private array $existsByName = [];

    /**
     * @internal
     *
     * @param (\Closure(): Environment)|null $getEnvironment
     */
    public function __construct(
        private readonly LoaderInterface $inner,
        private readonly CurrentNamespaceHierarchy $currentNamespaceHierarchy,
        // The environment needs this loader during construction; injecting it directly would create a circular reference.
        private readonly ?\Closure $getEnvironment = null,
    ) {
    }

    public function getSourceContext(string $name): Source
    {
        return $this->inner->getSourceContext($name);
    }

    public function getCacheKey(string $name): string
    {
        if ($this->isAutoReload()) {
            $this->reset();
            $cacheKey = $this->inner->getCacheKey($name);
        } else {
            $cacheKey = $this->cacheKeys[$name] ??= $this->inner->getCacheKey($name);
        }

        // WHY: Shopware's tags, such as `sw_extends` and static `sw_include`, resolve their targets through TemplateFinder::find()
        // at compile time, and Twig derives the PHP class of a compiled template from this key and keeps it for the whole process.
        return $cacheKey . ':' . $this->currentNamespaceHierarchy->getCompileKey();
    }

    public function reset(): void
    {
        $this->cacheKeys = [];
        $this->existsByName = [];
    }

    public function isFresh(string $name, int $time): bool
    {
        return $this->inner->isFresh($name, $time);
    }

    public function exists(string $name): bool
    {
        if (!$this->inner instanceof ChainLoader) {
            return $this->inner->exists($name);
        }

        if ($this->isAutoReload()) {
            $this->reset();

            return $this->existsInChainedLoaders($this->inner, $name);
        }

        return $this->existsByName[$name] ??= $this->existsInChainedLoaders($this->inner, $name);
    }

    /**
     * @internal
     */
    public function getInnerLoader(): LoaderInterface
    {
        return $this->inner;
    }

    private function isAutoReload(): bool
    {
        return $this->getEnvironment !== null && ($this->getEnvironment)()->isAutoReload();
    }

    private function existsInChainedLoaders(ChainLoader $chainLoader, string $name): bool
    {
        // WHY: ChainLoader::exists() keeps every answer for its lifetime, which spans requests in a long-running process, so
        // TemplateFinder::find() would still resolve to app templates removed after the first lookup and miss those added after it.
        foreach ($chainLoader->getLoaders() as $loader) {
            if ($loader->exists($name)) {
                return true;
            }
        }

        return false;
    }
}
