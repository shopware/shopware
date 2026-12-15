<?php declare(strict_types=1);

namespace Shopware\Storefront\Framework\Twig\Extension;

use Shopware\Core\Framework\Adapter\Twig\TwigContextHelper;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Storefront\Framework\StorefrontFrameworkException;
use Shopware\Storefront\Framework\Twig\TemplateConfigAccessor;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

#[Package('discovery')]
class ConfigExtension extends AbstractExtension
{
    /**
     * @internal
     */
    public function __construct(private readonly TemplateConfigAccessor $config)
    {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('theme_config', $this->theme(...), ['needs_context' => true]),
            new TwigFunction('theme_scripts', $this->scripts(...), ['needs_context' => true]),
            new TwigFunction('import_map', $this->importMap(...), ['needs_context' => true]),
            new TwigFunction('theme_css_vars', $this->themeCssVars(...), ['needs_context' => true]),
        ];
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed. Use the Twig config() function in templates or SystemConfigService in PHP code instead.
     *
     * @param array<string, mixed> $context
     *
     * @return string|bool|array<mixed>|float|int|null
     */
    public function config(array $context, string $key)
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0', 'SystemConfigService')
        );

        return Feature::silent(
            'v6.8.0.0',
            fn (): mixed => $this->config->config($key, $this->getSalesChannelId($context))
        );
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return string|bool|array<string, mixed>|float|int|null
     */
    public function theme(array $context, string $key)
    {
        return $this->config->theme($key, $this->getContext($context), $this->getThemeId($context));
    }

    /**
     * Returns all scripts, except components.
     *
     * @return array<int, string> $items
     */
    public function scripts(): array
    {
        return $this->config->scripts();
    }

    /**
     * Returns the theme import map.
     *
     * @return array<string, mixed>
     */
    public function importMap(): array
    {
        return $this->config->importMap();
    }

    /**
     * Returns all theme config fields that have `"scss": true` (the default) as a
     * key/value map so templates can render CSS custom properties with escaping.
     *
     * @param array<string, mixed> $context
     *
     * @return array<string, string|int>
     */
    public function themeCssVars(array $context): array
    {
        return $this->config->themeCssVars($this->getContext($context), $this->getThemeId($context));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function getThemeId(array $context): ?string
    {
        $themeId = $context['themeId'] ?? null;

        return \is_string($themeId) ? $themeId : null;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function getSalesChannelId(array $context): ?string
    {
        $salesChannelContext = TwigContextHelper::getSalesChannelContext($context);
        if ($salesChannelContext instanceof SalesChannelContext) {
            return $salesChannelContext->getSalesChannelId();
        }

        $salesChannel = $context['salesChannel'] ?? null;
        if ($salesChannel instanceof SalesChannelEntity) {
            return $salesChannel->getId();
        }

        return null;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function getContext(array $context): SalesChannelContext
    {
        $salesChannelContext = TwigContextHelper::getSalesChannelContext($context);
        if (!$salesChannelContext instanceof SalesChannelContext) {
            throw StorefrontFrameworkException::salesChannelContextObjectNotFound();
        }

        return $salesChannelContext;
    }
}
