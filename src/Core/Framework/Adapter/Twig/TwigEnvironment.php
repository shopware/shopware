<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig;

use Shopware\Core\Framework\Adapter\Twig\Extension\RenderCacheExtension;
use Shopware\Core\Framework\Adapter\Twig\Runtime\CachedEscaperRuntime;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Environment;
use Twig\Extension\CoreExtension;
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

    private readonly RenderCacheExtension $renderCache;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(LoaderInterface $loader, array $options = [])
    {
        // There is no Symfony configuration yet to toggle this feature
        $options['use_yield'] = true;

        parent::__construct($loader, $options);

        $this->renderCache = new RenderCacheExtension();
        $this->addExtension($this->renderCache);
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
     * @param string|TemplateWrapper $name
     * @param array<string, mixed> $context
     */
    public function render($name, array $context = []): string
    {
        return $this->renderCache->scope(fn (): string => parent::render($name, $context));
    }

    /**
     * @param string|TemplateWrapper $name
     * @param array<string, mixed> $context
     */
    public function display($name, array $context = []): void
    {
        $this->renderCache->scope(function () use ($name, $context): void {
            parent::display($name, $context);
        });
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
        $this->resetGlobals();
        $this->renderCache->reset();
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
}
