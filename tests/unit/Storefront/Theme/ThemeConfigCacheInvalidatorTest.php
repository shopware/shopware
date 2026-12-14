<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Theme;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\Adapter\Translation\Translator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Storefront\Framework\Routing\CachedDomainLoader;
use Shopware\Storefront\Theme\Event\ThemeAssignedEvent;
use Shopware\Storefront\Theme\Event\ThemeConfigChangedEvent;
use Shopware\Storefront\Theme\ThemeConfigCacheInvalidator;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ThemeConfigCacheInvalidator::class)]
class ThemeConfigCacheInvalidatorTest extends TestCase
{
    private ThemeConfigCacheInvalidator $themeConfigCacheInvalidator;

    private CacheInvalidator&MockObject $cacheInvalidator;

    protected function setUp(): void
    {
        $this->cacheInvalidator = $this->createMock(CacheInvalidator::class);
        $this->themeConfigCacheInvalidator = new ThemeConfigCacheInvalidator($this->cacheInvalidator);
    }

    public function testAssigned(): void
    {
        $themeId = Uuid::randomHex();
        $salesChannelId = Uuid::randomHex();
        $event = new ThemeAssignedEvent($themeId, $salesChannelId, Context::createDefaultContext());

        $this->cacheInvalidator->expects($this->once())->method('invalidate')->with([
            'theme-config-' . $themeId,
            CachedDomainLoader::CACHE_KEY,
            CachedDomainLoader::DOMAIN_COLLECTION_CACHE_KEY,
            Translator::tag($salesChannelId),
        ]);

        $this->themeConfigCacheInvalidator->assigned($event);
    }

    public function testInvalidate(): void
    {
        $themeId = Uuid::randomHex();
        $event = new ThemeConfigChangedEvent($themeId, ['test' => 'test'], Context::createDefaultContext());

        $this->cacheInvalidator->expects($this->once())->method('invalidate')->with(['theme-config-' . $themeId]);

        $this->themeConfigCacheInvalidator->invalidate($event);
    }
}
