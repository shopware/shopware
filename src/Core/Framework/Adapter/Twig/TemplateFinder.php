<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig;

use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Cache\FilesystemCache;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Loader\LoaderInterface;

#[Package('framework')]
class TemplateFinder implements TemplateFinderInterface, ResetInterface
{
    /**
     * @var list<string>|null
     */
    private ?array $namespaceHierarchy = null;

    /**
     * Per-request cache of resolved template names. `find()` is invoked at runtime for every
     * `sw_include`/`sw_icon`/`sw_thumbnails` execution, so the same arguments are resolved thousands
     * of times per page. The result is deterministic within a request (stable hierarchy, immutable
     * filesystem), so it is memoized and cleared on reset().
     *
     * @var array<string, string>
     */
    private array $resultCache = [];

    /**
     * @internal
     */
    public function __construct(
        private readonly Environment $twig,
        private readonly LoaderInterface $loader,
        private readonly string $cacheDir,
        private readonly CurrentNamespaceHierarchy $currentNamespaceHierarchy,
        private readonly TemplateScopeDetector $templateScopeDetector,
    ) {
    }

    public function getTemplateName(string $template): string
    {
        // remove static template inheritance prefix
        if (mb_strpos($template, '@') !== 0) {
            return $template;
        }

        $template = explode('/', $template);
        array_shift($template);
        $template = implode('/', $template);

        return $template;
    }

    /**
     * {@inheritdoc}
     */
    public function find(string $template, $ignoreMissing = false, ?string $source = null): string
    {
        // Key on every input that influences the result. $ignoreMissing uses the same strict
        // `=== true` semantics as the resolution logic below. A thrown LoaderError is not cached.
        $cacheKey = $template . "\0" . ($source ?? '') . "\0" . ($ignoreMissing === true ? '1' : '0');

        return $this->resultCache[$cacheKey] ??= $this->resolve($template, $ignoreMissing === true, $source);
    }

    public function reset(): void
    {
        $this->namespaceHierarchy = null;
        $this->resultCache = [];
        // WHY: document and sales channel file rendering reset the finder after switching the theme within a request,
        // where `kernel.reset` does not run.
        $this->currentNamespaceHierarchy->reset();
    }

    private function resolve(string $template, bool $ignoreMissing, ?string $source): string
    {
        $templatePath = $this->getTemplateName($template);
        $sourcePath = $source ? $this->getTemplateName($source) : null;
        $sourceBundleName = $source ? $this->getSourceBundleName($source) : null;
        $originalTemplate = $source ? null : $template;

        $queue = $this->getNamespaceHierarchy();
        $modifiedQueue = $queue;

        // If we are trying to load the same file as the template, we do are not allowed to search the hierarchy
        // up to the source file as that has already been searched and that would lead to an endless template inheritance.

        if ($sourceBundleName !== null && $sourcePath !== null && $this->isSameTemplate($sourceBundleName, $sourcePath, $templatePath)) {
            $index = \array_search($sourceBundleName, $modifiedQueue, true);

            if (\is_int($index)) {
                $modifiedQueue = \array_merge(\array_slice($modifiedQueue, $index + 1), \array_slice($queue, 0, $index));
            }
        }

        // iterate over all bundles but exclude the originally requested bundle
        // example: if @Storefront/storefront/index.html.twig is requested, all bundles except Storefront will be checked first
        foreach ($modifiedQueue as $prefix) {
            $name = '@' . $prefix . '/' . $templatePath;

            // original template is loaded last
            if ($name === $originalTemplate) {
                continue;
            }

            if (!$this->loader->exists($name)) {
                continue;
            }

            return $name;
        }

        // Throw a useful error when the template cannot be found
        if ($originalTemplate === null) {
            if ($ignoreMissing === true) {
                return $templatePath;
            }

            throw new LoaderError(\sprintf('Unable to load template "%s". (Looked into: %s)', $templatePath, implode(', ', array_values($modifiedQueue))));
        }

        // if no other bundle extends the requested template, load the original template
        if ($this->loader->exists($originalTemplate)) {
            return $originalTemplate;
        }

        if ($ignoreMissing === true) {
            return $templatePath;
        }

        throw new LoaderError(\sprintf('Unable to load template "%s". (Looked into: %s)', $templatePath, implode(', ', array_values($modifiedQueue))));
    }

    /**
     * WHY: a case-insensitive file system (macOS, Windows) loads `agents.md.twig` and `AGENTS.md.twig` as the same file,
     * so extending the other spelling of the own file would resolve to itself. On a case-sensitive file system both
     * spellings can be two files, and then the other spelling is a template of its own, like on trunk.
     */
    private function isSameTemplate(string $bundleName, string $sourcePath, string $templatePath): bool
    {
        if ($sourcePath === $templatePath) {
            return true;
        }

        if (mb_strtolower($sourcePath) !== mb_strtolower($templatePath)) {
            return false;
        }

        $source = '@' . $bundleName . '/' . $sourcePath;
        $template = '@' . $bundleName . '/' . $templatePath;

        if (!$this->loader->exists($source) || !$this->loader->exists($template)) {
            return false;
        }

        $sourceFile = $this->loader->getSourceContext($source)->getPath();
        $templateFile = $this->loader->getSourceContext($template)->getPath();

        // Only two files on disk can prove two templates. A template without a file, like a generated alias, counts as the own one.
        if ($sourceFile === '' || $templateFile === '' || $sourceFile === $templateFile) {
            return true;
        }

        $sourceStat = stat($sourceFile);
        $templateStat = stat($templateFile);

        if ($sourceStat === false || $templateStat === false) {
            return true;
        }

        return $sourceStat['dev'] === $templateStat['dev'] && $sourceStat['ino'] === $templateStat['ino'];
    }

    private function getSourceBundleName(string $source): ?string
    {
        if (mb_strpos($source, '@') !== 0) {
            return null;
        }

        $source = explode('/', $source);
        $source = array_shift($source);
        $source = $source ? ltrim($source, '@') : null;

        return $source ?: null;
    }

    /**
     * Gets the final namespace hierarchy for template resolution
     *
     * Transforms priority-based ordering to a list of namespace names.
     * Priority values are discarded after serving their sorting purpose.
     *
     * @return list<string> Ordered namespace names (last element = highest priority)
     */
    private function getNamespaceHierarchy(): array
    {
        if ($this->namespaceHierarchy !== null) {
            return $this->namespaceHierarchy;
        }

        // Hierarchy of the current reset cycle, an app namespace maps to its version:
        // ['Storefront' => -2, 'MyApp' => '1.0.0', 'MyTheme' => 1]
        $namespaceHierarchy = $this->currentNamespaceHierarchy->get();

        // Different hierarchies get different cache directories
        $this->defineCache($namespaceHierarchy);

        // Final step: Extract keys only, discarding the values
        // Transforms: ['Storefront' => -2, 'PayPal' => 0] → ['Storefront', 'PayPal']
        return $this->namespaceHierarchy = array_keys($namespaceHierarchy);
    }

    /**
     * @param array<string, int|string> $queue
     */
    private function defineCache(array $queue): void
    {
        if ($this->twig->getCache(false) instanceof FilesystemCache) {
            $configHash = Hasher::hash($queue);

            $fileSystemCache = new ConfigurableFilesystemCache($this->cacheDir);
            $fileSystemCache->setConfigHash($configHash);
            $fileSystemCache->setTemplateScopes($this->templateScopeDetector->getScopes());
            // Set individual twig cache for different configurations
            $this->twig->setCache($fileSystemCache);
        }
    }
}
