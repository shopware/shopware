<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Seo;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Seo\SeoException;
use Shopware\Core\Content\Seo\SeoUrl\SeoUrlEntity;
use Shopware\Core\Content\Seo\SeoUrlGenerator;
use Shopware\Core\Content\Seo\SeoUrlPersister;
use Shopware\Core\Content\Seo\SeoUrlRoute\SeoUrlRouteInterface;
use Shopware\Core\Content\Seo\SeoUrlRoute\SeoUrlRouteRegistry;
use Shopware\Core\Content\Seo\SeoUrlUpdater;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageLoaderInterface;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Storefront\Framework\Seo\SeoUrlRoute\ProductPageSeoUrlRoute;
use Shopware\Tests\Unit\Core\System\Language\Stubs\StaticLanguageLoader;

/**
 * @internal
 *
 * @phpstan-import-type LanguageData from LanguageLoaderInterface
 */
#[Package('inventory')]
#[CoversClass(SeoUrlUpdater::class)]
class SeoUrlUpdaterTest extends TestCase
{
    private SeoUrlRouteRegistry $seoUrlRouteRegistry;

    private SeoUrlGenerator&MockObject $seoUrlGenerator;

    private SeoUrlPersister&MockObject $seoUrlPersister;

    private Connection&Stub $connection;

    protected function setUp(): void
    {
        $this->seoUrlGenerator = $this->createMock(SeoUrlGenerator::class);
        $this->seoUrlPersister = $this->createMock(SeoUrlPersister::class);
        $this->connection = static::createStub(Connection::class);
    }

    public function testUpdateWithoutDomain(): void
    {
        $seoUrlUpdater = $this->createSeoUrlUpdater([], [], [new ProductPageSeoUrlRoute(new ProductDefinition())]);

        $this->connection->method('fetchAllAssociative')->willReturn([]);
        $this->seoUrlGenerator->expects($this->never())->method('generate');
        $this->seoUrlPersister->expects($this->never())->method('updateSeoUrls');

        $seoUrlUpdater->update(ProductPageSeoUrlRoute::ROUTE_NAME, []);
    }

    public function testUpdateWithoutDefaultTemplates(): void
    {
        $seoUrlUpdater = $this->createSeoUrlUpdater([], [], [new ProductPageSeoUrlRoute(new ProductDefinition())]);

        $this->connection->method('fetchAllAssociative')->willReturn([
            [
                'salesChannelId' => Uuid::randomHex(),
                'languageId' => Uuid::randomHex(),
            ],
        ]);
        $this->connection->method('fetchAllKeyValue')->willReturn([]);

        $this->seoUrlGenerator->expects($this->never())->method('generate');
        $this->seoUrlPersister->expects($this->never())->method('updateSeoUrls');

        $this->expectExceptionObject(new \RuntimeException('Default templates not configured'));
        $seoUrlUpdater->update(ProductPageSeoUrlRoute::ROUTE_NAME, []);
    }

    public function testUpdateWithoutRoute(): void
    {
        $seoUrlUpdater = $this->createSeoUrlUpdater();

        $this->connection->method('fetchAllAssociative')->willReturn([
            [
                'salesChannelId' => Uuid::randomHex(),
                'languageId' => Uuid::randomHex(),
            ],
        ]);

        $this->connection->method('fetchAllKeyValue')->willReturn(
            [
                '' => '{{ product.translated.name }}/{{ product.productNumber }}',
            ]
        );

        $this->seoUrlGenerator->expects($this->never())->method('generate');
        $this->seoUrlPersister->expects($this->never())->method('updateSeoUrls');
        $this->expectExceptionObject(SeoException::seoUrlRouteNotFound('test'));

        $seoUrlUpdater->update('test', []);
    }

    public function testUpdateWithOutSalesChannel(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            [
                'salesChannelId' => Uuid::randomHex(),
                'languageId' => Uuid::randomHex(),
            ],
        ]);

        $this->connection->method('fetchAllKeyValue')->willReturn(
            [
                '' => '{{ product.translated.name }}/{{ product.productNumber }}',
            ]
        );

        $seoUrlUpdater = $this->createSeoUrlUpdater(
            [],
            [
                new SalesChannelCollection([]),
            ],
            [
                new ProductPageSeoUrlRoute(new ProductDefinition()),
            ]
        );

        $this->seoUrlGenerator->expects($this->never())->method('generate');
        $this->seoUrlPersister->expects($this->never())->method('updateSeoUrls');

        $seoUrlUpdater->update(ProductPageSeoUrlRoute::ROUTE_NAME, []);
    }

    public function testUpdateGetPersisted(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            [
                'salesChannelId' => 'testSalsesChannelId',
                'languageId' => 'testLanguageId',
            ],
        ]);

        $this->connection->method('fetchAllKeyValue')->willReturn(
            [
                '' => '{{ product.translated.name }}/{{ product.productNumber }}',
            ]
        );

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId('testSalsesChannelId');

        $seoUrlUpdater = $this->createSeoUrlUpdater(
            ['testLanguageId' => ['id' => 'testLanguageId', 'code' => 'en-GB']],
            [
                new SalesChannelCollection([
                    $salesChannel,
                ]),
            ],
            [
                new ProductPageSeoUrlRoute(new ProductDefinition()),
            ]
        );

        $this->seoUrlGenerator->expects($this->once())->method('generate');
        $this->seoUrlPersister->expects($this->once())->method('updateSeoUrls');

        $seoUrlUpdater->update(ProductPageSeoUrlRoute::ROUTE_NAME, []);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function languageChainProvider(): iterable
    {
        yield 'language with a parent language' => ['child-language-id', ['child-language-id', 'parent-language-id', Defaults::LANGUAGE_SYSTEM]];
        yield 'system language' => [Defaults::LANGUAGE_SYSTEM, [Defaults::LANGUAGE_SYSTEM]];
        yield 'language with the system language as parent' => ['system-child-language-id', ['system-child-language-id', Defaults::LANGUAGE_SYSTEM]];
    }

    /**
     * @param list<string> $expectedChain
     */
    #[DataProvider('languageChainProvider')]
    public function testUpdateGeneratesInTheLanguageChainOfTheDomainLanguage(string $languageId, array $expectedChain): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['salesChannelId' => 'sales-channel-id', 'languageId' => $languageId],
        ]);
        $this->connection->method('fetchAllKeyValue')->willReturn(['' => '{{ product.productNumber }}']);

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId('sales-channel-id');

        $seoUrlUpdater = $this->createSeoUrlUpdater(
            [
                'child-language-id' => ['id' => 'child-language-id', 'code' => 'de-CH', 'parentId' => 'parent-language-id'],
                'parent-language-id' => ['id' => 'parent-language-id', 'code' => 'de-DE', 'parentId' => null],
                Defaults::LANGUAGE_SYSTEM => ['id' => Defaults::LANGUAGE_SYSTEM, 'code' => 'en-GB', 'parentId' => null],
                'system-child-language-id' => ['id' => 'system-child-language-id', 'code' => 'en-US', 'parentId' => Defaults::LANGUAGE_SYSTEM],
            ],
            [new SalesChannelCollection([$salesChannel])],
            [new ProductPageSeoUrlRoute(new ProductDefinition())]
        );

        $languageChains = [];
        $this->seoUrlGenerator->expects($this->once())->method('generate')->willReturnCallback(
            static function (array $ids, string $template, SeoUrlRouteInterface $route, Context $context) use (&$languageChains): array {
                $languageChains[] = $context->getLanguageIdChain();

                return [];
            }
        );
        $this->seoUrlPersister->expects($this->once())->method('updateSeoUrls');

        $seoUrlUpdater->update(ProductPageSeoUrlRoute::ROUTE_NAME, []);

        static::assertSame([$expectedChain], $languageChains);
    }

    public function testResetToTemplateForceUpdatesTheGeneratedUrlWithoutWriteProtection(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['salesChannelId' => 'sales-channel-id', 'languageId' => 'language-id'],
            ['salesChannelId' => 'sales-channel-id', 'languageId' => 'other-language-id'],
            ['salesChannelId' => 'other-sales-channel-id', 'languageId' => 'language-id'],
        ]);
        $this->connection->method('fetchAllKeyValue')->willReturn(['' => '{{ product.productNumber }}']);

        $generatedUrl = new SeoUrlEntity();
        $generatedUrl->setSeoPathInfo('SW-1');
        $generatedUrl->setIsModified(true);

        $this->seoUrlGenerator->expects($this->once())->method('generate')
            ->with(['product-id'], '{{ product.productNumber }}', static::anything(), static::anything(), static::callback(
                static fn (SalesChannelEntity $salesChannel): bool => $salesChannel->getId() === 'sales-channel-id'
            ))
            ->willReturn([$generatedUrl]);
        $this->seoUrlPersister->expects($this->never())->method('updateSeoUrls');
        $this->seoUrlPersister->expects($this->once())->method('forceUpdateSeoUrls')
            ->with(static::anything(), ProductPageSeoUrlRoute::ROUTE_NAME, ['product-id'], [$generatedUrl], static::anything());

        $reset = $this->createSeoUrlUpdaterForReset()
            ->resetToTemplate(ProductPageSeoUrlRoute::ROUTE_NAME, 'PRODUCT-ID', 'SALES-CHANNEL-ID', 'LANGUAGE-ID', false);

        static::assertTrue($reset);
        static::assertFalse($generatedUrl->getIsModified());
    }

    public function testResetToTemplateWritesNothingWhenTheSalesChannelHasNoDomainInTheLanguage(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['salesChannelId' => 'sales-channel-id', 'languageId' => 'other-language-id'],
        ]);
        $this->connection->method('fetchAllKeyValue')->willReturn(['' => '{{ product.productNumber }}']);

        $this->seoUrlGenerator->expects($this->never())->method('generate');
        $this->seoUrlPersister->expects($this->never())->method('forceUpdateSeoUrls');

        static::assertFalse(
            $this->createSeoUrlUpdater([], [], [new ProductPageSeoUrlRoute(new ProductDefinition())])
                ->resetToTemplate(ProductPageSeoUrlRoute::ROUTE_NAME, 'product-id', 'sales-channel-id', 'language-id', false)
        );
    }

    public function testResetToTemplateWritesNothingWhenTheTemplateGeneratesNoUsableUrl(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['salesChannelId' => 'sales-channel-id', 'languageId' => 'language-id'],
        ]);
        $this->connection->method('fetchAllKeyValue')->willReturn(['' => '{{ product.productNumber }}']);

        $failedUrl = new SeoUrlEntity();
        $failedUrl->setSeoPathInfo('SW-1');
        $failedUrl->setError('Category is not available for sales channel');
        $emptyUrl = new SeoUrlEntity();
        $emptyUrl->setSeoPathInfo('');

        $this->seoUrlGenerator->expects($this->once())->method('generate')->willReturn([$failedUrl, $emptyUrl]);
        $this->seoUrlPersister->expects($this->never())->method('forceUpdateSeoUrls');

        static::assertFalse(
            $this->createSeoUrlUpdaterForReset()
                ->resetToTemplate(ProductPageSeoUrlRoute::ROUTE_NAME, 'product-id', 'sales-channel-id', 'language-id', false)
        );
    }

    public function testResetToTemplateForAHeadlessSalesChannelRequiresAStoreApiRoute(): void
    {
        $this->seoUrlGenerator->expects($this->never())->method('generate');
        $this->seoUrlPersister->expects($this->never())->method('forceUpdateSeoUrls');

        $this->expectExceptionObject(SeoException::seoUrlRouteNotFound(ProductPageSeoUrlRoute::ROUTE_NAME));

        $this->createSeoUrlUpdaterForReset()
            ->resetToTemplate(ProductPageSeoUrlRoute::ROUTE_NAME, 'product-id', 'sales-channel-id', 'language-id', true);
    }

    private function createSeoUrlUpdaterForReset(): SeoUrlUpdater
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId('sales-channel-id');

        return $this->createSeoUrlUpdater(
            ['language-id' => ['id' => 'language-id', 'code' => 'en-GB']],
            [new SalesChannelCollection([$salesChannel])],
            [new ProductPageSeoUrlRoute(new ProductDefinition())]
        );
    }

    /**
     * @param LanguageData $languages
     * @param SalesChannelCollection[] $salesChannelSearches
     * @param SeoUrlRouteInterface[] $seoUrlRoutes
     */
    private function createSeoUrlUpdater(
        array $languages = [],
        array $salesChannelSearches = [],
        array $seoUrlRoutes = []
    ): SeoUrlUpdater {
        $this->seoUrlRouteRegistry = new SeoUrlRouteRegistry($seoUrlRoutes);
        $salesChannelRepository = new StaticEntityRepository($salesChannelSearches);

        return new SeoUrlUpdater(
            new StaticLanguageLoader($languages),
            $this->seoUrlRouteRegistry,
            $this->seoUrlGenerator,
            $this->seoUrlPersister,
            $this->connection,
            $salesChannelRepository
        );
    }
}
