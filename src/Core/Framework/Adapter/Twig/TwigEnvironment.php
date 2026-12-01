<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig;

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

    /**
     * @var (\Closure(): string)|null
     */
    private ?\Closure $templateClassSuffixResolver = null;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(LoaderInterface $loader, array $options = [])
    {
        // There is no Symfony configuration yet to toggle this feature
        $options['use_yield'] = true;

        parent::__construct($loader, $options);
    }

    /**
     * Appends the resolver's result to every template class name, so templates compiled for different
     * resolver results never share a PHP class within one process.
     *
     * @param \Closure(): string $resolver called on every template class lookup; must return a valid PHP class name fragment
     */
    public function setTemplateClassSuffixResolver(\Closure $resolver): void
    {
        $this->templateClassSuffixResolver = $resolver;
    }

    // WHY: the loader cache key is Twig's only public input to the class name, and createTemplate() bypasses it with an ArrayLoader,
    // so this overrides the upstream-`@internal` method; TwigEnvironmentTest::testRendersEmbeddedTemplatesWithSuffixResolver guards it.
    public function getTemplateClass(string $name, ?int $index = null): string
    {
        if ($this->templateClassSuffixResolver === null) {
            return parent::getTemplateClass($name, $index);
        }

        $class = parent::getTemplateClass($name) . '_' . ($this->templateClassSuffixResolver)();

        // SYNC-WITH: \Twig\Environment::loadTemplate() derives an embedded template's class by appending `___<index>` to the main class.
        return $index === null ? $class : $class . '___' . $index;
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
}
