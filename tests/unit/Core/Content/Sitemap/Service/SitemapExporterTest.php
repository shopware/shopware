<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Sitemap\Service;

use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Shopware\Core\Checkout\Cart\CartRuleLoader;
use Shopware\Core\Content\Sitemap\Provider\AbstractUrlProvider;
use Shopware\Core\Content\Sitemap\Provider\CustomUrlProvider;
use Shopware\Core\Content\Sitemap\Service\SitemapExporter;
use Shopware\Core\Content\Sitemap\Service\SitemapHandleFactoryInterface;
use Shopware\Core\Content\Sitemap\Service\SitemapHandleInterface;
use Shopware\Core\Content\Sitemap\SitemapException;
use Shopware\Core\Content\Sitemap\Struct\Url;
use Shopware\Core\Content\Sitemap\Struct\UrlResult;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Generator;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(SitemapExporter::class)]
class SitemapExporterTest extends TestCase
{
    public function testGenerate(): void
    {
        $urlItems = [
            [
                'url' => '',
            ],
            [
                'url' => 'test/',
            ],
            [
                'url' => 'test',
            ],
        ];

        $urls = [];
        foreach ($urlItems as $item) {
            $url = new Url();
            $url->setLoc($item['url']);

            $urls[] = $url;
        }

        $urlResult = new UrlResult($urls, null);

        $customerUrlProvider = $this->createMock(CustomUrlProvider::class);
        $customerUrlProvider->expects($this->once())->method('getUrls')->willReturn($urlResult);

        $sitemapHandler1 = $this->createMock(SitemapHandleInterface::class);
        $sitemapHandler2 = $this->createMock(SitemapHandleInterface::class);
        $sitemapHandlerFactory = $this->createMock(SitemapHandleFactoryInterface::class);
        $sitemapHandlerFactory->expects($this->exactly(2))
            ->method('create')
            ->willReturnOnConsecutiveCalls(
                $sitemapHandler1,
                $sitemapHandler2
            );

        $cacheItemPoolInterface = static::createStub(CacheItemPoolInterface::class);
        $cacheItemPoolInterface->method('getItem')->willReturn(new CacheItem());

        $exporter = $this->createSitemapExporter($cacheItemPoolInterface, [$customerUrlProvider], $sitemapHandlerFactory);

        $languageId = Uuid::randomHex();
        $salesChannel = $this->createSalesChannel('testSalesChannel', $languageId);

        $domainA = $this->createSalesChannelDomain('testDomainA', 'https://test.com/', $languageId);
        $domainB = $this->createSalesChannelDomain('testDomainB', 'https://test.com', $languageId);

        $salesChannel->setDomains(new SalesChannelDomainCollection([$domainA, $domainB]));

        $salesChannelContext = $this->createSalesChannelContext($salesChannel, []);

        $expectedUrls = [];
        foreach ($urls as $url) {
            $expectedUrl = clone $url;
            $expectedUrl->setLoc('https://test.com/' . $url->getLoc());
            $expectedUrls[] = $expectedUrl;
        }

        $sitemapHandler1->expects($this->once())->method('write')->with($expectedUrls);
        $sitemapHandler2->expects($this->once())->method('write')->with($expectedUrls);
        $exporter->generate($salesChannelContext);
    }

    public function testDoesNotRefreshSalesChannelWithRules(): void
    {
        $salesChannel = $this->createSalesChannel('salesChannelWithRules');
        $rules = array_map(static fn (): string => Uuid::randomHex(), range(0, 2));

        $domain = $this->createSalesChannelDomain('testDomain', 'https://test.com', $salesChannel->getLanguageId());
        $salesChannel->setDomains(new SalesChannelDomainCollection([$domain]));

        $salesChannelContext = $this->createSalesChannelContext($salesChannel, $rules);

        $cache = static::createStub(CacheItemPoolInterface::class);
        $cache->method('getItem')->willReturn(new CacheItem());

        $cartRuleLoader = $this->createMock(CartRuleLoader::class);
        $exporter = $this->createSitemapExporter(cache: $cache, cartRuleLoader: $cartRuleLoader);
        $exporter->generate($salesChannelContext);

        $cartRuleLoader->expects($this->never())->method('loadByToken');
    }

    public function testGenerateSkipsHeadlessSalesChannelWithoutExternalStorefrontDomain(): void
    {
        $urlProvider = $this->createMock(CustomUrlProvider::class);
        $urlProvider->expects($this->never())->method('getUrls');

        $sitemapHandlerFactory = $this->createMock(SitemapHandleFactoryInterface::class);
        $sitemapHandlerFactory->expects($this->never())->method('create');

        $cache = static::createStub(CacheItemPoolInterface::class);
        $cache->method('getItem')->willReturn(new CacheItem());

        $exporter = $this->createSitemapExporter($cache, [$urlProvider], $sitemapHandlerFactory);

        $languageId = Uuid::randomHex();
        $salesChannel = $this->createSalesChannel('headlessSalesChannel', $languageId, typeId: Defaults::SALES_CHANNEL_TYPE_API);
        $salesChannel->setDomains(new SalesChannelDomainCollection([
            $this->createSalesChannelDomain('plainDomain', 'default.headless0', $languageId),
        ]));

        $result = $exporter->generate($this->createSalesChannelContext($salesChannel, []));

        static::assertTrue($result->isFinish());
    }

    public function testGenerateWritesOnlyExternalStorefrontDomainsForHeadlessSalesChannel(): void
    {
        $url = new Url();
        $url->setLoc('awesome-product');

        $urlProvider = $this->createMock(CustomUrlProvider::class);
        $urlProvider->expects($this->once())->method('getUrls')->willReturn(new UrlResult([$url], null));

        $sitemapHandle = $this->createMock(SitemapHandleInterface::class);
        $sitemapHandle->expects($this->once())->method('write')->willReturnCallback(static function (array $urls): void {
            static::assertCount(1, $urls);
            static::assertInstanceOf(Url::class, $urls[0]);
            static::assertSame('https://frontend.example/awesome-product', $urls[0]->getLoc());
        });

        $sitemapHandlerFactory = $this->createMock(SitemapHandleFactoryInterface::class);
        $sitemapHandlerFactory->expects($this->once())
            ->method('create')
            ->with(static::anything(), static::anything(), 'https://frontend.example', 'externalDomain')
            ->willReturn($sitemapHandle);

        $cache = static::createStub(CacheItemPoolInterface::class);
        $cache->method('getItem')->willReturn(new CacheItem());

        $exporter = $this->createSitemapExporter($cache, [$urlProvider], $sitemapHandlerFactory);

        $languageId = Uuid::randomHex();
        $salesChannel = $this->createSalesChannel('headlessSalesChannel', $languageId, typeId: Defaults::SALES_CHANNEL_TYPE_API);
        $salesChannel->setDomains(new SalesChannelDomainCollection([
            $this->createSalesChannelDomain('externalDomain', 'https://frontend.example', $languageId, isExternalStorefront: true),
            $this->createSalesChannelDomain('plainDomain', 'default.headless0', $languageId),
        ]));

        $result = $exporter->generate($this->createSalesChannelContext($salesChannel, []));

        static::assertTrue($result->isFinish());
    }

    public function testGenerateThrowsExceptionINoSitemapHandlesCreated(): void
    {
        $cache = static::createStub(CacheItemPoolInterface::class);
        $cache->method('getItem')->willReturn(new CacheItemMock());

        $exporter = $this->createSitemapExporter($cache);

        $salesChannel = $this->createSalesChannel('testSalesChannel');
        $salesChannelContext = $this->createSalesChannelContext($salesChannel, []);

        $this->expectExceptionObject(SitemapException::invalidDomain());
        $exporter->generate($salesChannelContext, true);
    }

    public function testGenerateThrowsExceptionIfSitemapIsAlreadyLocked(): void
    {
        $cache = static::createStub(CacheItemPoolInterface::class);
        $cache->method('getItem')->willReturn(new CacheItemMock());

        $exporter = $this->createSitemapExporter($cache);

        $salesChannel = $this->createSalesChannel('testSalesChannel');
        $salesChannelContext = $this->createSalesChannelContext($salesChannel, []);

        $this->expectExceptionObject(SitemapException::sitemapAlreadyLocked($salesChannelContext));
        $exporter->generate($salesChannelContext);
    }

    /**
     * @param iterable<AbstractUrlProvider>|null $urlProvider
     */
    private function createSitemapExporter(
        CacheItemPoolInterface&Stub $cache,
        ?iterable $urlProvider = null,
        (SitemapHandleFactoryInterface&MockObject)|null $sitemapHandleFactory = null,
        ?CartRuleLoader $cartRuleLoader = null
    ): SitemapExporter {
        return new SitemapExporter(
            $urlProvider ?? [],
            $cache,
            10,
            static::createStub(FilesystemOperator::class),
            $sitemapHandleFactory ?? static::createStub(SitemapHandleFactoryInterface::class),
            static::createStub(EventDispatcher::class),
            $cartRuleLoader ?? static::createStub(CartRuleLoader::class)
        );
    }

    private function createSalesChannel(
        string $salesChannelId,
        ?string $languageId = null,
        string $typeId = Defaults::SALES_CHANNEL_TYPE_STOREFRONT
    ): SalesChannelEntity {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($salesChannelId);
        $salesChannel->setLanguageId($languageId ?? Uuid::randomHex());
        $salesChannel->setTypeId($typeId);

        return $salesChannel;
    }

    private function createSalesChannelDomain(
        string $domainId,
        string $domainUrl,
        ?string $languageId = null,
        bool $isExternalStorefront = false
    ): SalesChannelDomainEntity {
        $salesChannelDomain = new SalesChannelDomainEntity();
        $salesChannelDomain->setId($domainId);
        $salesChannelDomain->setUrl($domainUrl);
        $salesChannelDomain->setLanguageId($languageId ?? Uuid::randomHex());
        $salesChannelDomain->setIsExternalStorefront($isExternalStorefront);

        return $salesChannelDomain;
    }

    /**
     * @param array<string> $ruleIds
     */
    private function createSalesChannelContext(SalesChannelEntity $salesChannel, array $ruleIds): SalesChannelContext
    {
        $context = new Context(
            source: new SystemSource(),
            ruleIds: $ruleIds,
            languageIdChain: [$salesChannel->getLanguageId()],
        );

        return Generator::generateSalesChannelContext(
            baseContext: $context,
            salesChannel: $salesChannel,
        );
    }
}

/**
 * @internal
 */
class CacheItemMock implements CacheItemInterface
{
    public function getKey(): string
    {
        return Uuid::randomHex();
    }

    public function get(): mixed
    {
        return null;
    }

    public function isHit(): bool
    {
        return true;
    }

    public function set(mixed $value): static
    {
        return $this;
    }

    public function expiresAt(?\DateTimeInterface $expiration): static
    {
        return $this;
    }

    public function expiresAfter(\DateInterval|int|null $time): static
    {
        return $this;
    }
}
