<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy;

use Shopware\Core\Framework\Adapter\Twig\TemplateFinder;
use Shopware\Core\Framework\Adapter\Twig\TemplateScopeDetector;
use Shopware\Core\Framework\App\ActiveAppsLoader;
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
     * @var array<string, int>|null
     */
    private ?array $hierarchy = null;

    /**
     * @var array<string>|null
     */
    private ?array $compileKeyScopes = null;

    private ?string $compileKey = null;

    private ?string $cacheKey = null;

    public function __construct(
        private readonly NamespaceHierarchyBuilder $namespaceHierarchyBuilder,
        private readonly TemplateScopeDetector $templateScopeDetector,
        private readonly ?ActiveAppsLoader $activeAppsLoader = null,
    ) {
    }

    /**
     * Builds the hierarchy on the first call after construction or reset().
     *
     * @return array<string, int> namespace priorities
     */
    public function get(): array
    {
        return $this->hierarchy ??= $this->namespaceHierarchyBuilder->buildHierarchy();
    }

    public function getCacheKey(): string
    {
        if ($this->cacheKey !== null) {
            return $this->cacheKey;
        }

        $hierarchy = $this->get();
        $templatePathsByAppName = $this->activeAppsLoader?->getTemplatePathsByAppName() ?? [];
        $appCacheMetadataByName = [];
        foreach ($this->activeAppsLoader?->getActiveApps() ?? [] as $app) {
            if (\array_key_exists($app['name'], $hierarchy)) {
                $appCacheMetadataByName[$app['name']] = [
                    'version' => $app['version'],
                    'templatePaths' => $templatePathsByAppName[$app['name']] ?? [],
                ];
            }
        }
        ksort($appCacheMetadataByName);

        return $this->cacheKey = Hasher::hash([$hierarchy, $appCacheMetadataByName]);
    }

    /**
     * Identifies everything that templates resolve through {@see TemplateFinder::find()} while they are compiled, such as
     * `sw_extends` and static `sw_include` targets: the hierarchy, participating app versions and active template paths,
     * and the template scopes of the current request.
     */
    public function getCompileKey(): string
    {
        $scopes = $this->templateScopeDetector->getScopes();

        // WHY: this runs on every template class lookup, so the key is only hashed again when the scopes or the hierarchy change.
        if ($this->compileKey === null || $scopes !== $this->compileKeyScopes) {
            $this->compileKeyScopes = $scopes;
            $this->compileKey = Hasher::hash([$this->getCacheKey(), $scopes]);
        }

        return $this->compileKey;
    }

    public function reset(): void
    {
        $this->hierarchy = null;
        $this->cacheKey = null;
        $this->compileKey = null;
    }
}
