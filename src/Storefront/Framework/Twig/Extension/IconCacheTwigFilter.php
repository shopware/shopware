<?php declare(strict_types=1);

namespace Shopware\Storefront\Framework\Twig\Extension;

use Shopware\Core\Framework\Log\Package;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Extension\AbstractExtension;
use Twig\Extension\CoreExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

#[Package('discovery')]
class IconCacheTwigFilter extends AbstractExtension implements ResetInterface
{
    private const MAX_SOURCE_CACHE_SIZE = 256;

    protected static bool $enabled = false;

    /**
     * @var array<string, string|null>
     */
    protected static array $iconCache = [];

    /**
     * @var array<string, string|null>
     */
    private array $sourceCache = [];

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
            new TwigFunction('sw_icon_source', $this->iconSource(...), ['needs_environment' => true, 'is_safe' => ['all']]),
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
     */
    public function iconSource(Environment $env, string $name, bool $ignoreMissing = false): string
    {
        if ($env->isAutoReload()) {
            return CoreExtension::source($env, $name, $ignoreMissing);
        }

        if (\array_key_exists($name, $this->sourceCache)) {
            $cached = $this->sourceCache[$name];
            if ($cached !== null) {
                return $cached;
            }

            if ($ignoreMissing) {
                return '';
            }

            return CoreExtension::source($env, $name, false);
        }

        try {
            $source = $env->getLoader()->getSourceContext($name)->getCode();
        } catch (LoaderError $e) {
            if (!$ignoreMissing) {
                throw $e;
            }

            if (\count($this->sourceCache) < self::MAX_SOURCE_CACHE_SIZE) {
                $this->sourceCache[$name] = null;
            }

            return '';
        }

        if (\count($this->sourceCache) < self::MAX_SOURCE_CACHE_SIZE) {
            $this->sourceCache[$name] = $source;
        }

        return $source;
    }

    public function reset(): void
    {
        $this->sourceCache = [];
        self::disable();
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
