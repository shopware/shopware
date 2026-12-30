<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig;

use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\Log\Package;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Environment;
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
     * @var array<string, string>
     */
    private array $fullCacheKeys = [];

    private ?string $lastCompileKey = null;

    private ?Environment $environment = null;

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
        if ($this->getEnvironment !== null) {
            $this->environment ??= ($this->getEnvironment)();
        }

        if ($this->environment !== null && $this->environment->isAutoReload()) {
            $this->reset();
            $cacheKey = $this->inner->getCacheKey($name);

            return $cacheKey . ':' . $this->currentNamespaceHierarchy->getCompileKey();
        }

        // WHY: Shopware's tags, such as `sw_extends` and static `sw_include`, resolve their targets through TemplateFinder::find()
        // at compile time, and Twig derives the PHP class of a compiled template from this key and keeps it for the whole process.
        $cacheKey = $this->cacheKeys[$name] ??= $this->inner->getCacheKey($name);
        $compileKey = $this->currentNamespaceHierarchy->getCompileKey();
        if ($compileKey !== $this->lastCompileKey) {
            $this->lastCompileKey = $compileKey;
            $this->fullCacheKeys = [];
        }

        return $this->fullCacheKeys[$name] ??= $cacheKey . ':' . $compileKey;
    }

    public function reset(): void
    {
        $this->cacheKeys = [];
        $this->fullCacheKeys = [];
        $this->lastCompileKey = null;
    }

    public function isFresh(string $name, int $time): bool
    {
        return $this->inner->isFresh($name, $time);
    }

    public function exists(string $name): bool
    {
        return $this->inner->exists($name);
    }

    /**
     * @internal
     */
    public function getInnerLoader(): LoaderInterface
    {
        return $this->inner;
    }
}
