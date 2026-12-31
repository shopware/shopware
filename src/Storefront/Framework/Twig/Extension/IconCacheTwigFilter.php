<?php declare(strict_types=1);

namespace Shopware\Storefront\Framework\Twig\Extension;

use Shopware\Core\Framework\Log\Package;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

#[Package('discovery')]
class IconCacheTwigFilter extends AbstractExtension
{
    protected static bool $enabled = false;

    /**
     * @var array<string, string|null>
     */
    protected static array $iconCache = [];

    /**
     * @return list<TwigFilter>
     */
    public function getFilters(): array
    {
        return [
            new TwigFilter('sw_icon_cache', $this->iconCache(...)),
        ];
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('sw_icon_cache_enable', $this->enable(...)),
            new TwigFunction('sw_icon_cache_disable', $this->disable(...)),
        ];
    }

    public function iconCache(?string $icon): ?string
    {
        if (!self::$enabled || $icon === null || $icon === '') {
            return $icon;
        }

        preg_match('#id="(.*?)"#', $icon, $iconId);
        if (\count($iconId) === 2 && $iconId[1] !== '') {
            if (isset(self::$iconCache[$iconId[1]])) {
                return self::$iconCache[$iconId[1]];
            }
            self::$iconCache[$iconId[1]] = preg_replace('#<defs>.*</defs>#', '', $icon, 1);
        }

        return $icon;
    }

    /**
     * @internal
     *
     * @return array{id: string, stripped: string}|null
     */
    public static function extractCacheEntry(string $icon): ?array
    {
        if ($icon === '') {
            return null;
        }

        preg_match('#id="(.*?)"#', $icon, $iconId);
        if (\count($iconId) !== 2 || $iconId[1] === '') {
            return null;
        }

        return [
            'id' => $iconId[1],
            'stripped' => preg_replace('#<defs>.*</defs>#', '', $icon, 1) ?? $icon,
        ];
    }

    /**
     * @internal
     */
    public static function resolveIcon(string $icon, string $iconId, string $strippedIcon): string
    {
        if (!self::$enabled) {
            return $icon;
        }

        if (isset(self::$iconCache[$iconId])) {
            return self::$iconCache[$iconId];
        }

        self::$iconCache[$iconId] = $strippedIcon;

        return $icon;
    }

    public static function flush(): void
    {
        self::$iconCache = [];
    }

    public static function enable(): void
    {
        self::$enabled = true;
        self::flush();
    }

    public static function disable(): void
    {
        self::$enabled = false;
        self::flush();
    }
}
