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
    private ?\DateTimeZone $configuredTimezone = null;

    /**
     * Template classes for the current reset cycle; mutable loaders require reset() after changing cache keys.
     *
     * @var array<string, array<string, string>>
     */
    private array $templateClasses = [];

    private bool $templateClassAutoReload = false;

    private string $templateClassOptions = '';

    private bool $templateClassSandboxed = false;

    private ?EscaperExtension $templateClassEscaper = null;

    private ?HierarchyAwareLoader $templateClassHierarchyLoader = null;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(LoaderInterface $loader, array $options = [])
    {
        // There is no Symfony configuration yet to toggle this feature
        $options['use_yield'] = true;

        parent::__construct($loader, $options);
        $this->templateClassAutoReload = $this->isAutoReload();
        $this->updateTemplateClassOptions();
    }

    public function getTemplateClass(string $name, ?int $index = null): string
    {
        // Keep Twig's live loader and sandbox checks where templates may change during rendering.
        if ($this->templateClassAutoReload || $this->templateClassSandboxed) {
            return parent::getTemplateClass($name, $index);
        }

        $strategy = $this->templateClassEscaper?->getDefaultStrategy($name) ?? false;
        $key = ($index ?? '') . ':' . $this->templateClassOptions
            . ':' . ($strategy === false ? '0' : '1' . $strategy);
        if ($this->templateClassHierarchyLoader !== null) {
            $key .= ':' . $this->templateClassHierarchyLoader->getCompileKey();
        }

        return $this->templateClasses[$name][$key] ??= parent::getTemplateClass($name, $index);
    }

    public function setLoader(LoaderInterface $loader): void
    {
        $this->templateClasses = [];
        parent::setLoader($loader);
        $loader = $this->getLoader();
        $this->templateClassHierarchyLoader = $loader instanceof HierarchyAwareLoader ? $loader : null;
    }

    public function addExtension(ExtensionInterface $extension): void
    {
        $this->templateClasses = [];
        parent::addExtension($extension);
        $this->updateTemplateClassExtensions();
    }

    /**
     * @param ExtensionInterface[] $extensions
     */
    public function setExtensions(array $extensions): void
    {
        $this->templateClasses = [];
        try {
            parent::setExtensions($extensions);
        } finally {
            $this->updateTemplateClassExtensions();
        }
    }

    public function enableAutoReload(): void
    {
        parent::enableAutoReload();
        $this->templateClasses = [];
        $this->templateClassAutoReload = true;
    }

    public function disableAutoReload(): void
    {
        parent::disableAutoReload();
        $this->templateClasses = [];
        $this->templateClassAutoReload = false;
    }

    public function enableDebug(): void
    {
        parent::enableDebug();
        $this->updateTemplateClassOptions();
    }

    public function disableDebug(): void
    {
        parent::disableDebug();
        $this->updateTemplateClassOptions();
    }

    public function enableStrictVariables(): void
    {
        parent::enableStrictVariables();
        $this->updateTemplateClassOptions();
    }

    public function disableStrictVariables(): void
    {
        parent::disableStrictVariables();
        $this->updateTemplateClassOptions();
    }

    public function removeCache(string $name): void
    {
        try {
            parent::removeCache($name);
        } finally {
            unset($this->templateClasses[$name]);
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
        $this->templateClasses = [];
        CachedEscaperRuntime::resetEscapeCache();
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

    private function updateTemplateClassOptions(): void
    {
        $this->templateClassOptions = (int) $this->isDebug() . (int) $this->isStrictVariables();
    }

    private function updateTemplateClassExtensions(): void
    {
        $this->templateClassSandboxed = $this->hasExtension(SandboxExtension::class);
        $this->templateClassEscaper = $this->hasExtension(EscaperExtension::class)
            ? $this->getExtension(EscaperExtension::class)
            : null;
    }
}
