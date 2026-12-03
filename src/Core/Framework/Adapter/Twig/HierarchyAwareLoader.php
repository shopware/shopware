<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig;

use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\Log\Package;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * Makes the cache key of every template depend on the namespace hierarchy and template scopes of the current reset cycle.
 * Templates created with Environment::createTemplate() bypass the loader and keep one compiled class per process.
 *
 * @internal
 */
#[Package('framework')]
class HierarchyAwareLoader implements LoaderInterface
{
    public function __construct(
        private readonly LoaderInterface $inner,
        private readonly CurrentNamespaceHierarchy $currentNamespaceHierarchy,
    ) {
    }

    public function getSourceContext(string $name): Source
    {
        return $this->inner->getSourceContext($name);
    }

    public function getCacheKey(string $name): string
    {
        $cacheKey = $this->inner->getCacheKey($name);

        // WHY: Shopware's tags, such as `sw_extends` and static `sw_include`, resolve their targets through TemplateFinder::find()
        // at compile time, and Twig derives the PHP class of a compiled template from this key and keeps it for the whole process.
        return $cacheKey . ':' . $this->getCompileKey();
    }

    public function getCompileKey(): string
    {
        return $this->currentNamespaceHierarchy->getCompileKey();
    }

    public function isFresh(string $name, int $time): bool
    {
        return $this->inner->isFresh($name, $time);
    }

    public function exists(string $name): bool
    {
        return $this->inner->exists($name);
    }

    public function getInnerLoader(): LoaderInterface
    {
        return $this->inner;
    }
}
