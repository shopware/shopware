<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig;

use Shopware\Core\Framework\Adapter\Twig\Runtime\CachedEscaperRuntime;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Environment;
use Twig\Extension\CoreExtension;
use Twig\Extension\EscaperExtension;
use Twig\Extension\ExtensionInterface;
use Twig\Extension\SandboxExtension;
use Twig\Loader\LoaderInterface;
use Twig\Node\Node;
use Twig\Runtime\EscaperRuntime;
use Twig\TemplateWrapper;

/**
 * @internal
 */
#[Package('framework')]
class TwigEnvironment extends Environment implements ResetInterface
{
    private const MAX_TEMPLATE_CLASS_CACHE = 1000;
    private const MAX_CACHED_LOADER_KEY_LENGTH = 256;

    private ?\DateTimeZone $configuredTimezone = null;

    /**
     * @var array<string, array<string, string>>
     */
    private array $templateClassCache = [];

    /**
     * @var array<string, string>
     */
    private array $unEscapedTemplateClassCache = [];

    private int $templateClassCacheCount = 0;

    /**
     * @var array<string, true>
     */
    private array $hotCachedTemplates = [];

    private bool $extensionsInspected = false;

    private ?EscaperExtension $escaperExtension = null;

    private bool $hasSandboxExtension = false;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(LoaderInterface $loader, array $options = [])
    {
        // There is no Symfony configuration yet to toggle this feature
        $options['use_yield'] = true;

        parent::__construct($loader, $options);
    }

    public function getTemplateClass(string $name, ?int $index = null): string
    {
        if (!$this->extensionsInspected) {
            $this->inspectExtensions();
        }

        if ($this->hasSandboxExtension || isset($this->hotCachedTemplates[$name])) {
            return parent::getTemplateClass($name, $index);
        }

        $loaderKey = $this->getLoader()->getCacheKey($name);
        if (\strlen($loaderKey) > self::MAX_CACHED_LOADER_KEY_LENGTH) {
            return parent::getTemplateClass($name, $index);
        }

        if ($this->escaperExtension === null) {
            $cls = $this->unEscapedTemplateClassCache[$loaderKey] ?? null;
            if ($cls === null) {
                $cls = $this->storeTemplateClass($name, $loaderKey, false);
            }

            return $index === null ? $cls : $cls . '___' . $index;
        }

        $strategy = $this->escaperExtension->getDefaultStrategy($name);
        if (\is_string($strategy)) {
            $cls = $this->templateClassCache[$strategy][$loaderKey] ?? null;
            if ($cls === null) {
                $cls = $this->storeTemplateClass($name, $loaderKey, $strategy);
            }

            return $index === null ? $cls : $cls . '___' . $index;
        }

        if ($strategy === false) {
            $cls = $this->unEscapedTemplateClassCache[$loaderKey] ?? null;
            if ($cls === null) {
                $cls = $this->storeTemplateClass($name, $loaderKey, false);
            }

            return $index === null ? $cls : $cls . '___' . $index;
        }

        return parent::getTemplateClass($name, $index);
    }

    public function enableDebug(): void
    {
        parent::enableDebug();
        $this->clearTemplateClassCache();
    }

    public function disableDebug(): void
    {
        parent::disableDebug();
        $this->clearTemplateClassCache();
    }

    public function enableStrictVariables(): void
    {
        parent::enableStrictVariables();
        $this->clearTemplateClassCache();
    }

    public function disableStrictVariables(): void
    {
        parent::disableStrictVariables();
        $this->clearTemplateClassCache();
    }

    public function addExtension(ExtensionInterface $extension): void
    {
        parent::addExtension($extension);
        $this->extensionsInspected = false;
        $this->clearTemplateClassCache();
    }

    /**
     * @param ExtensionInterface[] $extensions
     */
    public function setExtensions(array $extensions): void
    {
        parent::setExtensions($extensions);
        $this->extensionsInspected = false;
        $this->clearTemplateClassCache();
    }

    public function removeCache(string $name): void
    {
        try {
            parent::removeCache($name);
        } finally {
            $this->hotCachedTemplates[$name] = true;
            $this->clearTemplateClassCache();
        }
    }

    /**
     * Overrides Twig {@see CoreExtension} with SW custom wrapper {@see SwTwigFunction}.
     * Overrides Twig {@see EscaperRuntime} with SW custom wrapper {@see CachedEscaperRuntime}.
     *
     * Twig compiles the escape call in two shapes: up to 3.29 it fetches the runtime on every call,
     * since 3.30 it fetches it once per template into the `$escaper` property. Both are rewritten,
     * so the escape cache stays in place whichever Twig version is installed.
     */
    public function compile(Node $node): string
    {
        $source = parent::compile($node);

        return strtr($source, [
            'CoreExtension::getAttribute(' => '\Shopware\Core\Framework\Adapter\Twig\SwTwigFunction::getAttribute(',
            '$this->env->getRuntime(\'Twig\\Runtime\\EscaperRuntime\')->escape(' => '\Shopware\Core\Framework\Adapter\Twig\Runtime\CachedEscaperRuntime::escape($this->env->getRuntime(\'Twig\\Runtime\\EscaperRuntime\'), ',
            '$this->escaper->escape(' => '\Shopware\Core\Framework\Adapter\Twig\Runtime\CachedEscaperRuntime::escape($this->escaper, ',
        ]);
    }

    /**
     * Resets per-request state between requests.
     *
     * This is essential for long runner environments (RoadRunner, FrankenPHP, Swoole)
     * where the same PHP process handles multiple requests. Without reset,
     * the escape filter cache in CachedEscaperRuntime would grow unbounded,
     * causing memory leaks, and the globals Twig resolves once per environment
     * (e.g. the request-dependent Storefront globals) would be served to every later request.
     */
    public function reset(): void
    {
        CachedEscaperRuntime::resetEscapeCache();
        $this->clearTemplateClassCache();
        $this->resetGlobals();
    }

    /**
     * Overrides the runtime timezone, keeping the originally configured one as fallback for renderWithTimezoneOverride().
     */
    public function overrideTimezone(\DateTimeZone|string $timezone): void
    {
        if (!$this->hasExtension(CoreExtension::class)) {
            return;
        }

        $coreExtension = $this->getExtension(CoreExtension::class);
        $this->configuredTimezone ??= $coreExtension->getTimezone();
        $coreExtension->setTimezone($timezone);
    }

    /**
     * Renders a template within a temporary Twig timezone override.
     *
     * @param array<string, mixed> $context
     */
    public function renderWithTimezoneOverride(string|TemplateWrapper $name, array $context = [], \DateTimeZone|string|null $timezone = null): string
    {
        if ($timezone === '') {
            $timezone = null;
        }

        if ($timezone === null && Feature::isActive('v6.8.0.0')) {
            $timezone = $this->configuredTimezone;
        }

        if ($timezone === null || !$this->hasExtension(CoreExtension::class)) {
            return $this->render($name, $context);
        }

        $coreExtension = $this->getExtension(CoreExtension::class);
        $previous = $coreExtension->getTimezone();
        $coreExtension->setTimezone($timezone);

        try {
            return $this->render($name, $context);
        } finally {
            $coreExtension->setTimezone($previous);
        }
    }

    private function inspectExtensions(): void
    {
        $this->escaperExtension = $this->hasExtension(EscaperExtension::class)
            ? $this->getExtension(EscaperExtension::class)
            : null;
        $this->hasSandboxExtension = $this->hasExtension(SandboxExtension::class);
        $this->extensionsInspected = true;
    }

    private function storeTemplateClass(string $name, string $loaderKey, string|false $strategy): string
    {
        $cls = parent::getTemplateClass($name);
        if ($this->templateClassCacheCount >= self::MAX_TEMPLATE_CLASS_CACHE) {
            $this->clearTemplateClassCache();
        }

        if ($strategy === false) {
            $this->unEscapedTemplateClassCache[$loaderKey] = $cls;
        } else {
            $this->templateClassCache[$strategy][$loaderKey] = $cls;
        }
        ++$this->templateClassCacheCount;

        return $cls;
    }

    private function clearTemplateClassCache(): void
    {
        $this->templateClassCache = [];
        $this->unEscapedTemplateClassCache = [];
        $this->templateClassCacheCount = 0;
    }
}
