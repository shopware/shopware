<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy;

use Shopware\Core\Framework\Adapter\Twig\TemplateFinder;
use Shopware\Core\Framework\Adapter\Twig\TemplateScopeDetector;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Holds the template namespace hierarchy built for the current reset cycle, so template resolution and the cache keys
 * of compiled templates use the same build. It is reset together with {@see TemplateFinder}: TemplateFinder::reset()
 * resets this service, and `kernel.reset` resets both between requests.
 *
 * @internal
 */
#[Package('framework')]
class CurrentNamespaceHierarchy implements ResetInterface
{
    /**
     * @var array<string, int|string>|null
     */
    private ?array $hierarchy = null;

    /**
     * @var array<string>|null
     */
    private ?array $compileKeyScopes = null;

    private ?string $compileKey = null;

    public function __construct(
        private readonly NamespaceHierarchyBuilder $namespaceHierarchyBuilder,
        private readonly TemplateScopeDetector $templateScopeDetector,
    ) {
    }

    /**
     * Builds the hierarchy on the first call after construction or reset().
     *
     * @return array<string, int|string> namespace priorities, or app versions for app namespaces
     */
    public function get(): array
    {
        return $this->hierarchy ??= $this->namespaceHierarchyBuilder->buildHierarchy();
    }

    /**
     * Identifies everything that templates resolve through {@see TemplateFinder::find()} while they are compiled, such as
     * `sw_extends` and static `sw_include` targets: the full hierarchy, including app versions, and the template scopes of
     * the current request.
     */
    public function getCompileKey(): string
    {
        $scopes = $this->templateScopeDetector->getScopes();

        // WHY: this runs on every template class lookup, so the key is only hashed again when the scopes or the hierarchy change.
        if ($this->compileKey === null || $scopes !== $this->compileKeyScopes) {
            $this->compileKeyScopes = $scopes;
            $this->compileKey = Hasher::hash([$this->get(), $scopes]);
        }

        return $this->compileKey;
    }

    public function reset(): void
    {
        $this->hierarchy = null;
        $this->compileKey = null;
    }
}
