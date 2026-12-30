<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig;

use Shopware\Core\Framework\Bundle;
use Shopware\Core\Framework\Deprecation\BCChange\BecomesInternal;
use Shopware\Core\Framework\Log\Package;
use Symfony\Bundle\TwigBundle\TemplateIterator as TwigBundleIterator;
use Symfony\Component\Finder\Finder;

#[Package('framework')]
#[BecomesInternal(version: 'v6.8.0')]
class TemplateIterator implements TemplatePathIteratorInterface
{
    /**
     * @var list<string>|null
     */
    private ?array $templates = null;

    /**
     * @internal
     *
     * @param array<string, class-string> $kernelBundles
     * @param array<string, array{path?: string}> $kernelBundlesMetadata
     * @param array<string, string|null> $twigPaths
     * @param list<string> $namePatterns
     */
    public function __construct(
        private readonly ?TwigBundleIterator $templateIterator,
        private readonly array $kernelBundles,
        private readonly array $kernelBundlesMetadata,
        private readonly array $twigPaths = [],
        private readonly ?string $defaultPath = null,
        private readonly array $namePatterns = [],
    ) {
    }

    public function getIterator(): \Traversable
    {
        $search = [];
        $replace = [];

        foreach ($this->kernelBundles as $bundleName => $bundle) {
            $parents = class_parents($bundle);
            if (!isset($parents[Bundle::class])) {
                continue;
            }

            $search[] = \sprintf('@%s/', $bundleName);
            $replace[] = '';
        }

        $templates = $this->templateIterator ?? $this->collectTemplates();

        foreach ($templates as $template) {
            yield str_replace($search, $replace, $template);
        }
    }

    /**
     * Symfony's TemplateIterator exposes only full iteration and ignores dot paths through Finder's
     * default behavior. This mirrors Symfony's bundle template lookup for callers that need a
     * filtered sub tree, with an explicit opt-in for dot paths such as ".well-known".
     *
     * @return iterable<string>
     */
    public function getTemplatePathsForSubPath(string $subPath, bool $includeDotFiles = false): iterable
    {
        $subPath = trim($subPath, '/');
        if ($subPath === '') {
            return;
        }

        foreach ($this->kernelBundles as $bundleName => $bundleClass) {
            if (!isset(class_parents($bundleClass)[Bundle::class])) {
                continue;
            }

            $bundleMetadata = $this->kernelBundlesMetadata[$bundleName] ?? null;
            $bundlePath = $bundleMetadata['path'] ?? null;
            if (!\is_string($bundlePath)) {
                continue;
            }

            $templateDirectory = \is_dir($bundlePath . '/Resources/views') ? $bundlePath . '/Resources/views' : $bundlePath . '/templates';
            $directory = $templateDirectory . '/' . $subPath;
            if (!\is_dir($directory)) {
                continue;
            }

            $finder = new Finder();
            $finder
                ->files()
                ->followLinks()
                ->in($directory)
                ->exclude('node_modules')
                ->name('*.twig')
                ->ignoreDotFiles(!$includeDotFiles)
                ->ignoreUnreadableDirs();

            foreach ($finder as $file) {
                yield $subPath . '/' . str_replace('\\', '/', $file->getRelativePathname());
            }
        }
    }

    /**
     * Mirrors Symfony's TemplateIterator while excluding `node_modules` directories (such as
     * Storefront's `Resources/views/components/node_modules` symlink) and scanning each bundle's
     * view directory once instead of twice.
     *
     * @return list<string>
     */
    private function collectTemplates(): array
    {
        if ($this->templates !== null) {
            return $this->templates;
        }

        $directoryCache = [];
        $templates = $this->defaultPath !== null
            ? [$this->findTemplatesInDirectory($this->defaultPath, null, ['bundles'], $directoryCache)]
            : [];

        foreach ($this->kernelBundlesMetadata as $bundleName => $bundleMetadata) {
            $bundlePath = $bundleMetadata['path'] ?? null;
            if (!\is_string($bundlePath)) {
                continue;
            }

            $name = str_ends_with($bundleName, 'Bundle') ? substr($bundleName, 0, -6) : $bundleName;
            $bundleTemplatesDir = \is_dir($bundlePath . '/Resources/views')
                ? $bundlePath . '/Resources/views'
                : $bundlePath . '/templates';

            $templates[] = $this->findTemplatesInDirectory($bundleTemplatesDir, $name, [], $directoryCache);
            if ($this->defaultPath !== null) {
                $templates[] = $this->findTemplatesInDirectory($this->defaultPath . '/bundles/' . $bundleName, $name, [], $directoryCache);
            }

            $templates[] = $this->findTemplatesInDirectory($bundleTemplatesDir, '!' . $name, [], $directoryCache);
        }

        foreach ($this->twigPaths as $dir => $namespace) {
            $templates[] = $this->findTemplatesInDirectory($dir, $namespace, [], $directoryCache);
        }

        return $this->templates = array_values(array_unique(array_merge([], ...$templates)));
    }

    /**
     * @param list<string> $excludeDirs
     * @param array<string, list<string>> $directoryCache
     *
     * @return list<string>
     */
    private function findTemplatesInDirectory(string $dir, ?string $namespace, array $excludeDirs, array &$directoryCache): array
    {
        if (!\is_dir($dir)) {
            return [];
        }

        $cacheKey = (\realpath($dir) ?: $dir) . "\0" . implode("\0", $excludeDirs);
        if (!isset($directoryCache[$cacheKey])) {
            $relativePaths = [];
            $finder = Finder::create()
                ->files()
                ->followLinks()
                ->in($dir)
                ->exclude(array_merge(['node_modules'], $excludeDirs))
                ->name($this->namePatterns)
                ->sortByName();

            foreach ($finder as $file) {
                $relativePaths[] = str_replace('\\', '/', $file->getRelativePathname());
            }

            $directoryCache[$cacheKey] = $relativePaths;
        }

        if ($namespace === null) {
            return $directoryCache[$cacheKey];
        }

        $prefix = '@' . $namespace . '/';
        $templates = [];
        foreach ($directoryCache[$cacheKey] as $relativePath) {
            $templates[] = $prefix . $relativePath;
        }

        return $templates;
    }
}
