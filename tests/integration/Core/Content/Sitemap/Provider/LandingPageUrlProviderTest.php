<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Sitemap\Provider;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\LandingPage\LandingPageCollection;
use Shopware\Core\Content\LandingPage\LandingPageEntity;
use Shopware\Core\Content\Seo\SeoUrl\SeoUrlCollection;
use Shopware\Core\Content\Seo\SeoUrlRoute\EntityRouteResolver;
use Shopware\Core\Content\Seo\SeoUrlRoute\LandingPageStoreApiUrlRoute;
use Shopware\Core\Content\Sitemap\Provider\LandingPageUrlProvider;
use Shopware\Core\Content\Sitemap\Service\ConfigHandler;
use Shopware\Core\Content\Sitemap\Struct\Url;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * @internal
 */
#[Package('discovery')]
class LandingPageUrlProviderTest extends TestCase
{
    use SalesChannelFunctionalTestBehaviour;

    private SalesChannelContext $salesChannelContext;

    private LandingPageUrlProvider $landingPageUrlProvider;

    /**
     * @var EntityRepository<LandingPageCollection>
     */
    private EntityRepository $landingPageRepository;

    protected function setUp(): void
    {
        $this->landingPageRepository = static::getContainer()->get('landing_page.repository');

        $this->salesChannelContext = $this->createHeadlessSalesChannelContext('http://landing-page-sitemap.headless.test');

        $this->landingPageUrlProvider = static::getContainer()->get(LandingPageUrlProvider::class);
    }

    public function testLandingPageUrlIsCorrect(): void
    {
        $this->createLandingPages();

        $urlResult = $this->landingPageUrlProvider->getUrls($this->salesChannelContext, 20);

        static::assertCount(10, $urlResult->getUrls());

        $invalidUrl = array_filter($urlResult->getUrls(), static function (Url $url): bool {
            return \in_array($url->getLoc(), [
                '/landing-page-11',
                '/landing-page-12',
                '/landing-page-13',
            ], true);
        });

        static::assertCount(0, $invalidUrl);

        [$firstUrl] = $urlResult->getUrls();

        static::assertSame('daily', $firstUrl->getChangefreq());
        static::assertSame(0.5, $firstUrl->getPriority());
        static::assertSame(LandingPageEntity::class, $firstUrl->getResource());
        static::assertTrue(Uuid::isValid($firstUrl->getIdentifier()));
    }

    public function testExcludedUrlsAreNotReturned(): void
    {
        $excludedId = Uuid::randomHex();

        $configHandler = $this->createMock(ConfigHandler::class);
        $configHandler
            ->expects($this->once())
            ->method('get')
            ->with(ConfigHandler::EXCLUDED_URLS_KEY)
            ->willReturn([
                [
                    'resource' => LandingPageEntity::class,
                    'salesChannelId' => $this->salesChannelContext->getSalesChannelId(),
                    'identifier' => $excludedId,
                ],
            ]);

        $this->landingPageRepository->upsert([
            [
                'id' => $excludedId,
                'name' => 'Landing page 1',
                'url' => 'landing-page-1',
                'active' => true,
                'versionId' => Defaults::LIVE_VERSION,
                'salesChannels' => [
                    ['id' => $this->salesChannelContext->getSalesChannelId()],
                ],
            ],
            [
                'name' => 'Landing page 2',
                'url' => 'landing-page-2',
                'active' => true,
                'versionId' => Defaults::LIVE_VERSION,
                'salesChannels' => [
                    ['id' => $this->salesChannelContext->getSalesChannelId()],
                ],
            ],
        ], $this->salesChannelContext->getContext());

        $landingPageUrlProvider = new LandingPageUrlProvider(
            $configHandler,
            static::getContainer()->get(Connection::class),
            static::getContainer()->get(EntityRouteResolver::class),
            static::getContainer()->get('event_dispatcher'),
        );

        $urlResult = $landingPageUrlProvider->getUrls($this->salesChannelContext, 20);

        static::assertCount(1, $urlResult->getUrls());
        static::assertSame('landing-page-2', $urlResult->getUrls()[0]->getLoc());
    }

    public function testNoSeoPathInfo(): void
    {
        $id = Uuid::randomHex();

        $this->landingPageRepository->upsert([
            [
                'id' => $id,
                'name' => 'Landing page 1',
                'url' => 'landing-page-1',
                'active' => true,
                'versionId' => Defaults::LIVE_VERSION,
                'salesChannels' => [
                    ['id' => $this->salesChannelContext->getSalesChannelId()],
                ],
            ],
        ], $this->salesChannelContext->getContext());

        // we delete the seo url to test the fallback
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('foreignKey', $id));

        /** @var EntityRepository<SeoUrlCollection> $seuUrlRepository */
        $seuUrlRepository = static::getContainer()->get('seo_url.repository');

        $seoUrl = $seuUrlRepository->search($criteria, $this->salesChannelContext->getContext())->getEntities()->first();

        static::assertNotNull($seoUrl);

        $seuUrlRepository->delete([
            [
                'id' => $seoUrl->getId(),
            ],
        ], $this->salesChannelContext->getContext());

        $urlResult = $this->landingPageUrlProvider->getUrls($this->salesChannelContext, 20);
        [$firstUrl] = $urlResult->getUrls();

        static::assertCount(1, $urlResult->getUrls());
        static::assertSame('/store-api/landing-page/' . $id, $firstUrl->getLoc());

        // we add a custom seo url
        $seuUrlRepository->upsert([
            [
                'routeName' => LandingPageStoreApiUrlRoute::ROUTE_NAME,
                'foreignKey' => $id,
                'pathInfo' => '/store-api/landing-page/' . $id,
                'seoPathInfo' => 'seo-landing-page-1',
                'salesChannelId' => $this->salesChannelContext->getSalesChannelId(),
                'isCanonical' => true,
                'isModified' => true,
            ],
        ], $this->salesChannelContext->getContext());

        $urlResult = $this->landingPageUrlProvider->getUrls($this->salesChannelContext, 20);
        [$firstUrl] = $urlResult->getUrls();

        static::assertCount(1, $urlResult->getUrls());
        static::assertSame('seo-landing-page-1', $firstUrl->getLoc());
    }

    public function testReturnedOffsetIsCorrect(): void
    {
        $this->createLandingPages();

        // first run
        $urlResult = $this->landingPageUrlProvider->getUrls($this->salesChannelContext, 3);
        static::assertCount(3, $urlResult->getUrls());
        static::assertSame(3, $urlResult->getNextOffset());

        // 1+n run
        $urlResult = $this->landingPageUrlProvider->getUrls($this->salesChannelContext, 2, $urlResult->getNextOffset());
        static::assertCount(2, $urlResult->getUrls());
        static::assertSame(5, $urlResult->getNextOffset());

        // last run
        $urlResult = $this->landingPageUrlProvider->getUrls($this->salesChannelContext, 100, $urlResult->getNextOffset()); // test with high number to get last chunk
        static::assertNull($urlResult->getNextOffset());
    }

    private function createLandingPages(): void
    {
        $validLandingPages = [];
        // add valid landing pages
        for ($i = 1; $i <= 10; ++$i) {
            $validLandingPages[] = [
                'name' => 'Landing page ' . $i,
                'url' => 'landing-page-' . $i,
                'active' => true,
                'versionId' => Defaults::LIVE_VERSION,
                'salesChannels' => [
                    ['id' => $this->salesChannelContext->getSalesChannelId()],
                ],
            ];
        }

        $this->landingPageRepository->upsert($validLandingPages, $this->salesChannelContext->getContext());

        $newSalesChannelContext = $this->createHeadlessSalesChannelContext('http://other-landing-page-sitemap.headless.test');

        // add invalid landing pages
        $this->landingPageRepository->upsert([
            // different sales channel
            [
                'name' => 'Landing page 11',
                'url' => 'landing-page-11',
                'active' => true,
                'versionId' => Defaults::LIVE_VERSION,
                'salesChannels' => [
                    ['id' => $newSalesChannelContext->getSalesChannelId()],
                ],
            ],
            // not active
            [
                'name' => 'Landing page 12',
                'url' => 'landing-page-12',
                'active' => false,
                'versionId' => Defaults::LIVE_VERSION,
                'salesChannels' => [
                    ['id' => $this->salesChannelContext->getSalesChannelId()],
                ],
            ],
            // not live version
            [
                'name' => 'Landing page 13',
                'url' => 'landing-page-13',
                'active' => true,
                'versionId' => Uuid::randomHex(),
                'salesChannels' => [
                    ['id' => $this->salesChannelContext->getSalesChannelId()],
                ],
            ],
        ], Context::createDefaultContext());
    }

    /**
     * A headless sales channel resolves its routes through the core store-api SEO URL routes,
     * so the provider is tested without depending on the Storefront bundle.
     */
    private function createHeadlessSalesChannelContext(string $externalStorefrontUrl): SalesChannelContext
    {
        return $this->createSalesChannelContext([
            'typeId' => Defaults::SALES_CHANNEL_TYPE_API,
            'domains' => [[
                'languageId' => Defaults::LANGUAGE_SYSTEM,
                'currencyId' => Defaults::CURRENCY,
                'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
                'url' => $externalStorefrontUrl,
                'isExternalStorefront' => true,
            ]],
        ]);
    }
}
