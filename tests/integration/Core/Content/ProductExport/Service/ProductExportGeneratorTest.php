<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\ProductExport\Service;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Service\CategoryBreadcrumbBuilder;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\ProductCloseoutFilterFactory;
use Shopware\Core\Content\ProductExport\Event\ProductExportChangeEncodingEvent;
use Shopware\Core\Content\ProductExport\Event\ProductExportLoggingEvent;
use Shopware\Core\Content\ProductExport\Event\ProductExportProductCriteriaEvent;
use Shopware\Core\Content\ProductExport\Event\ProductExportRenderBodyContextEvent;
use Shopware\Core\Content\ProductExport\ProductExportCollection;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\ProductExportException;
use Shopware\Core\Content\ProductExport\Service\ProductExportGenerator;
use Shopware\Core\Content\ProductExport\Service\ProductExportGeneratorInterface;
use Shopware\Core\Content\ProductExport\Service\ProductExportRenderer;
use Shopware\Core\Content\ProductExport\Service\ProductExportValidator;
use Shopware\Core\Content\ProductExport\Struct\ExportBehavior;
use Shopware\Core\Content\ProductExport\Struct\ProductExportResult;
use Shopware\Core\Content\ProductStream\DataAbstractionLayer\ProductStreamIndexer;
use Shopware\Core\Content\ProductStream\Service\ProductStreamBuilder;
use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Translation\Translator;
use Shopware\Core\Framework\Adapter\Twig\TwigVariableParserFactory;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexingMessage;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Locale\LanguageLocaleCodeProvider;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextPersister;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('inventory')]
class ProductExportGeneratorTest extends TestCase
{
    use IntegrationTestBehaviour;
    use SalesChannelApiTestBehaviour;

    /**
     * @var EntityRepository<ProductExportCollection>
     */
    private EntityRepository $repository;

    private Context $context;

    private ProductExportGeneratorInterface $service;

    protected function setUp(): void
    {
        $this->repository = static::getContainer()->get('product_export.repository');
        $this->service = static::getContainer()->get(ProductExportGenerator::class);
        $this->context = Context::createDefaultContext();
    }

    public function testExport(): void
    {
        $productExportId = $this->createTestEntity();

        $criteria = $this->createProductExportCriteria($productExportId);

        $productExport = $this->repository->search($criteria, $this->context)->getEntities()->first();
        static::assertInstanceOf(ProductExportEntity::class, $productExport);

        $exportResult = $this->service->generate($productExport, new ExportBehavior());

        static::assertInstanceOf(ProductExportResult::class, $exportResult);
        static::assertStringEqualsFile(__DIR__ . '/fixtures/test-export.csv', $exportResult->getContent());
    }

    public function testExportEncodesMediaUrls(): void
    {
        $productExportId = $this->createTestEntity([
            'bodyTemplate' => '{{ product.cover.media.url }}',
        ]);

        $criteria = $this->createProductExportCriteria($productExportId);
        $productExport = $this->repository->search($criteria, $this->context)->getEntities()->first();
        static::assertInstanceOf(ProductExportEntity::class, $productExport);

        $exportResult = $this->service->generate($productExport, new ExportBehavior());

        static::assertInstanceOf(ProductExportResult::class, $exportResult);
        static::assertStringContainsString('product%20image.jpg', $exportResult->getContent());
    }

    public function testProductExportGenerationEvents(): void
    {
        $productExportId = $this->createTestEntity();

        $criteria = $this->createProductExportCriteria($productExportId);

        $productExport = $this->repository->search($criteria, $this->context)->getEntities()->first();

        static::assertInstanceOf(ProductExportEntity::class, $productExport);

        $exportBehavior = new ExportBehavior();

        $eventDispatcher = static::getContainer()->get('event_dispatcher');

        $productExportProductCriteriaEventDispatched = false;
        $productExportProductCriteriaCallback = static function () use (
            &$productExportProductCriteriaEventDispatched
        ): void {
            $productExportProductCriteriaEventDispatched = true;
        };
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            ProductExportProductCriteriaEvent::class,
            $productExportProductCriteriaCallback
        );

        $productExportRenderBodyContextEventDispatched = false;
        $productExportRenderBodyContextCallback = static function () use (
            &$productExportRenderBodyContextEventDispatched
        ): void {
            $productExportRenderBodyContextEventDispatched = true;
        };
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            ProductExportRenderBodyContextEvent::class,
            $productExportRenderBodyContextCallback
        );

        $productExportChangeEncodingEventDispatched = false;
        $productExportChangeEncodingCallback = static function () use (
            &$productExportChangeEncodingEventDispatched
        ): void {
            $productExportChangeEncodingEventDispatched = true;
        };
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            ProductExportChangeEncodingEvent::class,
            $productExportChangeEncodingCallback
        );

        $exportGenerator = new ProductExportGenerator(
            static::getContainer()->get(ProductStreamBuilder::class),
            static::getContainer()->get('sales_channel.product.repository'),
            static::getContainer()->get(ProductExportRenderer::class),
            $eventDispatcher,
            static::getContainer()->get(ProductExportValidator::class),
            static::getContainer()->get(SalesChannelContextService::class),
            static::getContainer()->get(Translator::class),
            static::getContainer()->get(SalesChannelContextPersister::class),
            static::getContainer()->get(Connection::class),
            100,
            static::getContainer()->get(SeoUrlPlaceholderHandlerInterface::class),
            static::getContainer()->get('twig'),
            static::getContainer()->get(ProductDefinition::class),
            static::getContainer()->get(LanguageLocaleCodeProvider::class),
            static::getContainer()->get(TwigVariableParserFactory::class),
            static::getContainer()->get(CategoryBreadcrumbBuilder::class),
            static::getContainer()->get(SystemConfigService::class),
            static::getContainer()->get(ProductCloseoutFilterFactory::class)
        );

        $exportGenerator->generate($productExport, $exportBehavior);

        static::assertTrue($productExportProductCriteriaEventDispatched, 'ProductExportProductCriteriaEvent was not dispatched');
        static::assertTrue($productExportRenderBodyContextEventDispatched, 'ProductExportRenderBodyContextEvent was not dispatched');
        static::assertTrue($productExportChangeEncodingEventDispatched, 'ProductExportChangeEncodingEvent was not dispatched');
    }

    public function testEmptyProductExportGenerationEvents(): void
    {
        $productExportId = $this->createTestEntity();

        $criteria = $this->createProductExportCriteria($productExportId);

        $productExport = $this->repository->search($criteria, $this->context)->getEntities()->first();
        static::assertInstanceOf(ProductExportEntity::class, $productExport);

        $exportBehavior = new ExportBehavior();

        $eventDispatcher = static::getContainer()->get('event_dispatcher');

        $productExportProductCriteriaEventDispatched = false;
        $productExportProductCriteriaCallback = static function (ProductExportProductCriteriaEvent $event) use (
            &$productExportProductCriteriaEventDispatched
        ): void {
            $productExportProductCriteriaEventDispatched = true;
            // Change filters to guarantee empty export for this test
            $event->getCriteria()->addFilter(new EqualsFilter('active', true));
            $event->getCriteria()->addFilter(new EqualsFilter('active', false));
        };
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            ProductExportProductCriteriaEvent::class,
            $productExportProductCriteriaCallback
        );

        $productExportLoggingEventDispatched = false;
        $productExportLoggingCallback = static function () use (
            &$productExportLoggingEventDispatched
        ): void {
            $productExportLoggingEventDispatched = true;
        };
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            ProductExportLoggingEvent::class,
            $productExportLoggingCallback
        );

        $exportGenerator = new ProductExportGenerator(
            static::getContainer()->get(ProductStreamBuilder::class),
            static::getContainer()->get('sales_channel.product.repository'),
            static::getContainer()->get(ProductExportRenderer::class),
            $eventDispatcher,
            static::getContainer()->get(ProductExportValidator::class),
            static::getContainer()->get(SalesChannelContextService::class),
            static::getContainer()->get(Translator::class),
            static::getContainer()->get(SalesChannelContextPersister::class),
            static::getContainer()->get(Connection::class),
            100,
            static::getContainer()->get(SeoUrlPlaceholderHandlerInterface::class),
            static::getContainer()->get('twig'),
            static::getContainer()->get(ProductDefinition::class),
            static::getContainer()->get(LanguageLocaleCodeProvider::class),
            static::getContainer()->get(TwigVariableParserFactory::class),
            static::getContainer()->get(CategoryBreadcrumbBuilder::class),
            static::getContainer()->get(SystemConfigService::class),
            static::getContainer()->get(ProductCloseoutFilterFactory::class)
        );

        try {
            $exportGenerator->generate($productExport, $exportBehavior);
        } catch (ProductExportException) {
        }

        static::assertTrue($productExportProductCriteriaEventDispatched, 'ProductExportProductCriteriaEvent was not dispatched');
        static::assertTrue($productExportLoggingEventDispatched, 'ProductExportLoggingEvent was not dispatched');
    }

    public function testExportWithNestedAssociations(): void
    {
        $productExportId = $this->createTestEntity([
            'bodyTemplate' => '{{ product.name }},{{ product.stock }},{{ product.options.first.group.name }}',
        ]);

        $criteria = $this->createProductExportCriteria($productExportId);

        $productExport = $this->repository->search($criteria, $this->context)->getEntities()->first();
        static::assertInstanceOf(ProductExportEntity::class, $productExport);

        $exportResult = $this->service->generate($productExport, new ExportBehavior());

        static::assertInstanceOf(ProductExportResult::class, $exportResult);
        static::assertStringContainsString('options-group', $exportResult->getContent());
    }

    public function testExportWithForLoop(): void
    {
        $productExportId = $this->createTestEntity([
            'bodyTemplate' => '{% for foo in product.options %} {{ foo.group.name }} {% endfor %}',
        ]);

        $criteria = $this->createProductExportCriteria($productExportId);

        $productExport = $this->repository->search($criteria, $this->context)->getEntities()->first();
        static::assertInstanceOf(ProductExportEntity::class, $productExport);

        $exportResult = $this->service->generate($productExport, new ExportBehavior());

        static::assertInstanceOf(ProductExportResult::class, $exportResult);
        static::assertStringContainsString('options-group', $exportResult->getContent());
    }

    #[DataProvider('isoCodeProvider')]
    public function testExportRendersGivenCurrencies(string $code): void
    {
        $currencyId = $this->getCurrencyIdByIso($code);
        static::getContainer()->get('sales_channel_currency.repository')->create([
            [
                'salesChannelId' => $this->getSalesChannelDomain()->getSalesChannelId(),
                'currencyId' => $currencyId,
            ],
        ], $this->context);

        $productExportId = $this->createTestEntity([
            'currencyId' => $currencyId,
            'bodyTemplate' => '{{ context.currency.isoCode }}',
        ]);

        $criteria = $this->createProductExportCriteria($productExportId);

        $productExport = $this->repository->search($criteria, $this->context)->getEntities()->first();
        static::assertInstanceOf(ProductExportEntity::class, $productExport);

        $result = $this->service->generate($productExport, new ExportBehavior());

        static::assertInstanceOf(ProductExportResult::class, $result);
        static::assertStringContainsString($code, $result->getContent());
    }

    public function testExportWithEmptyProductStreamIncludesVariants(): void
    {
        $variantId = $this->createVariantProduct();
        $productStreamId = $this->createEmptyProductStream();

        static::getContainer()->get(ProductStreamIndexer::class)->handle(new EntityIndexingMessage([$productStreamId]));

        $productExportId = $this->createProductExportForProductStream($productStreamId, [
            'includeVariants' => true,
            'headerTemplate' => '',
            'bodyTemplate' => '{{ product.id }};',
            'footerTemplate' => '',
        ]);

        $criteria = $this->createProductExportCriteria($productExportId);

        $productExport = $this->repository->search($criteria, $this->context)->getEntities()->first();
        static::assertInstanceOf(ProductExportEntity::class, $productExport);

        $result = $this->service->generate($productExport, new ExportBehavior(false, false, false, false, false));

        static::assertInstanceOf(ProductExportResult::class, $result);
        static::assertStringContainsString($variantId, $result->getContent());
    }

    public static function isoCodeProvider(): \Generator
    {
        yield 'Polish zloty iso code' => ['PLN'];
        yield 'Euro iso code' => ['EUR'];
        yield 'US dollar iso code' => ['USD'];
        yield 'British pound iso code' => ['GBP'];
    }

    /**
     * @param list<string> $expectedIds
     */
    #[DataProvider('exportResultProductIdDataProvider')]
    public function testExportWithIncludedAndExcludedVariants(bool $includeVariants, array $expectedIds): void
    {
        $ids = $this->createMixedVariantAndStandAloneProducts();
        $productStreamId = $this->getProductStreamId(array_values($ids->all()));

        $productExportId = Uuid::randomHex();
        $this->repository->upsert([
            [
                'id' => $productExportId,
                'fileName' => 'Testexport.csv',
                'accessKey' => Uuid::randomHex(),
                'encoding' => ProductExportEntity::ENCODING_UTF8,
                'fileFormat' => ProductExportEntity::FILE_FORMAT_CSV,
                'interval' => 0,
                'headerTemplate' => 'id',
                'bodyTemplate' => '{{ product.id }}',
                'productStreamId' => $productStreamId,
                'storefrontSalesChannelId' => $this->getSalesChannelDomain()->getSalesChannelId(),
                'salesChannelId' => $this->getSalesChannelId(),
                'salesChannelDomainId' => $this->getSalesChannelDomainId(),
                'generateByCronjob' => false,
                'currencyId' => Defaults::CURRENCY,
                'includeVariants' => $includeVariants,
            ],
        ], $this->context);

        $criteria = $this->createProductExportCriteria($productExportId);

        $productExport = $this->repository->search($criteria, $this->context)->getEntities()->first();
        static::assertInstanceOf(ProductExportEntity::class, $productExport);

        $exportResult = $this->service->generate($productExport, new ExportBehavior());

        static::assertInstanceOf(ProductExportResult::class, $exportResult);
        $expectedContent = 'id' . \PHP_EOL . implode(\PHP_EOL, $ids->getList($expectedIds)) . \PHP_EOL;
        static::assertSame($expectedContent, $exportResult->getContent());
    }

    public static function exportResultProductIdDataProvider(): \Generator
    {
        yield 'included variants' => [true, ['variant-1', 'variant-2', 'stand-alone-1']];
        yield 'excluded variants' => [false, ['parent-1', 'stand-alone-1']];
    }

    /**
     * @param list<string> $expectedProductNumbers
     */
    #[DataProvider('hideCloseoutProductsProvider')]
    public function testExportLeavesOutSoldOutCloseoutProductsWhenTheStorefrontHidesThem(bool $hideCloseoutProducts, array $expectedProductNumbers): void
    {
        $salesChannelId = $this->getSalesChannelDomain()->getSalesChannelId();
        static::getContainer()->get(SystemConfigService::class)
            ->set('core.listing.hideCloseoutProductsWhenOutOfStock', $hideCloseoutProducts, $salesChannelId);

        $ids = new IdsCollection();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'closeout-in-stock'))->price(10)->closeout()->stock(5)->visibility($salesChannelId)->build(),
            (new ProductBuilder($ids, 'closeout-sold-out'))->price(10)->closeout()->stock(0)->visibility($salesChannelId)->build(),
            (new ProductBuilder($ids, 'regular-sold-out'))->price(10)->stock(0)->visibility($salesChannelId)->build(),
        ], $this->context);

        $content = $this->exportProductNumbers($ids, ['closeout-in-stock', 'closeout-sold-out', 'regular-sold-out'], includeVariants: false);

        static::assertSame(implode(\PHP_EOL, $expectedProductNumbers) . \PHP_EOL, $content);
    }

    public static function hideCloseoutProductsProvider(): \Generator
    {
        yield 'storefront hides sold-out closeouts' => [true, ['closeout-in-stock', 'regular-sold-out']];
        yield 'storefront shows sold-out closeouts' => [false, ['closeout-in-stock', 'closeout-sold-out', 'regular-sold-out']];
    }

    public function testExportWithVariantsLeavesOutSoldOutVariantsOfACloseoutProduct(): void
    {
        $salesChannelId = $this->getSalesChannelDomain()->getSalesChannelId();
        static::getContainer()->get(SystemConfigService::class)
            ->set('core.listing.hideCloseoutProductsWhenOutOfStock', true, $salesChannelId);

        $ids = new IdsCollection();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'closeout-parent'))
                ->price(10)
                ->closeout()
                ->stock(5)
                ->visibility($salesChannelId)
                ->variant((new ProductBuilder($ids, 'variant-in-stock'))->closeout(null)->stock(5)->build())
                ->variant((new ProductBuilder($ids, 'variant-sold-out'))->closeout(null)->stock(0)->build())
                ->build(),
        ], $this->context);

        $content = $this->exportProductNumbers($ids, ['closeout-parent', 'variant-in-stock', 'variant-sold-out'], includeVariants: true);

        static::assertSame('variant-in-stock' . \PHP_EOL, $content);
    }

    public function testExportWithoutVariantsKeepsAParentWhoseVariantsAreInStock(): void
    {
        $salesChannelId = $this->getSalesChannelDomain()->getSalesChannelId();
        static::getContainer()->get(SystemConfigService::class)
            ->set('core.listing.hideCloseoutProductsWhenOutOfStock', true, $salesChannelId);

        $ids = new IdsCollection();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'closeout-parent'))
                ->price(10)
                ->closeout()
                ->stock(0)
                ->visibility($salesChannelId)
                ->variant((new ProductBuilder($ids, 'variant-in-stock'))->closeout(null)->stock(5)->build())
                ->build(),
        ], $this->context);

        $content = $this->exportProductNumbers($ids, ['closeout-parent', 'variant-in-stock'], includeVariants: false);

        static::assertSame('closeout-parent' . \PHP_EOL, $content);
    }

    /**
     * @param list<string> $expectedProductNumbers
     */
    #[DataProvider('cheapestPriceStreamProvider')]
    public function testExportWithCheapestPriceStream(bool $includeVariants, array $expectedProductNumbers): void
    {
        $salesChannelId = $this->getSalesChannelDomain()->getSalesChannelId();
        $ids = new IdsCollection();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'cheap-parent'))
                ->price(100)
                ->visibility($salesChannelId)
                ->variant((new ProductBuilder($ids, 'cheap-variant'))->price(40)->build())
                ->variant((new ProductBuilder($ids, 'expensive-variant'))->build())
                ->build(),
            (new ProductBuilder($ids, 'expensive-parent'))
                ->price(100)
                ->visibility($salesChannelId)
                ->variant((new ProductBuilder($ids, 'other-expensive-variant'))->build())
                ->build(),
        ], $this->context);

        static::getContainer()->get('product_stream.repository')->create([[
            'id' => $ids->get('stream'),
            'name' => 'Cheap products',
            'filters' => [
                ['type' => 'range', 'field' => 'cheapestPrice', 'parameters' => ['gt' => 0, 'lt' => 50]],
                ['type' => 'equalsAny', 'field' => 'id', 'value' => implode('|', $ids->getList([
                    'cheap-parent', 'cheap-variant', 'expensive-variant', 'expensive-parent', 'other-expensive-variant',
                ]))],
            ],
        ]], $this->context);

        $productExportId = $this->createProductExportForProductStream($ids->get('stream'), [
            'headerTemplate' => '',
            'bodyTemplate' => '{{ product.productNumber }}',
            'includeVariants' => $includeVariants,
        ]);
        $productExport = $this->repository->search($this->createProductExportCriteria($productExportId), $this->context)->getEntities()->first();
        static::assertInstanceOf(ProductExportEntity::class, $productExport);

        $exportResult = $this->service->generate($productExport, new ExportBehavior());

        static::assertInstanceOf(ProductExportResult::class, $exportResult);
        static::assertSame(implode(\PHP_EOL, $expectedProductNumbers) . \PHP_EOL, $exportResult->getContent());
    }

    public static function cheapestPriceStreamProvider(): \Generator
    {
        yield 'parent is exported by its cheapest variant when variants are excluded' => [false, ['cheap-parent']];
        yield 'only the matching variant is exported when variants are included' => [true, ['cheap-variant']];
    }

    /**
     * @param list<string> $expectedKeys
     */
    #[DataProvider('includeInactiveProductsDataProvider')]
    public function testExportIncludesInactiveProductsOnlyWhenSwitchedOn(bool $includeInactiveProducts, array $expectedKeys): void
    {
        $ids = new IdsCollection();
        $storefrontSalesChannelId = $this->getSalesChannelDomain()->getSalesChannelId();

        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'active'))->price(10)->visibility($storefrontSalesChannelId)->build(),
            (new ProductBuilder($ids, 'inactive'))->price(10)->active(false)->visibility($storefrontSalesChannelId)->build(),
            (new ProductBuilder($ids, 'inactive-without-visibility'))->price(10)->active(false)->build(),
        ], $this->context);

        $productExportId = $this->createProductExportForProductStream(
            $this->getProductStreamId(array_values($ids->all())),
            [
                'headerTemplate' => 'id',
                'bodyTemplate' => '{{ product.id }}',
                'includeInactiveProducts' => $includeInactiveProducts,
            ]
        );

        $productExport = $this->repository->search($this->createProductExportCriteria($productExportId), $this->context)->getEntities()->first();
        static::assertInstanceOf(ProductExportEntity::class, $productExport);

        $exportResult = $this->service->generate($productExport, new ExportBehavior());

        static::assertInstanceOf(ProductExportResult::class, $exportResult);
        static::assertSame(
            'id' . \PHP_EOL . implode(\PHP_EOL, $ids->getList($expectedKeys)) . \PHP_EOL,
            $exportResult->getContent()
        );
    }

    public static function includeInactiveProductsDataProvider(): \Generator
    {
        yield 'switch off exports only active products' => [false, ['active']];
        yield 'switch on also exports inactive products that are visible in the storefront sales channel' => [true, ['active', 'inactive']];
    }

    public function testExportWithHeadlessSalesChannel(): void
    {
        $headlessSalesChannelId = Uuid::randomHex();
        $headlessSalesChannelDomainId = Uuid::randomHex();
        $domainUrl = 'https://composable-frontends.test';

        $this->createSalesChannel([
            'id' => $headlessSalesChannelId,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_API,
            'name' => 'Headless sales channel',
            'domains' => [
                [
                    'id' => $headlessSalesChannelDomainId,
                    'languageId' => Defaults::LANGUAGE_SYSTEM,
                    'currencyId' => Defaults::CURRENCY,
                    'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
                    'url' => $domainUrl,
                    'isExternalStorefront' => true,
                ],
            ],
        ]);

        $productIds = $this->createHeadlessProducts($headlessSalesChannelId);

        $expectedUrls = [
            'https://composable-frontends.test/headless-product-1/headless-product-1',
            'https://composable-frontends.test/headless-product-2/headless-product-2',
            'https://composable-frontends.test/headless-product-3/headless-product-3',
        ];

        $productExportId = Uuid::randomHex();
        $this->repository->upsert([
            [
                'id' => $productExportId,
                'fileName' => 'Testexport.csv',
                'accessKey' => Uuid::randomHex(),
                'encoding' => ProductExportEntity::ENCODING_UTF8,
                'fileFormat' => ProductExportEntity::FILE_FORMAT_CSV,
                'interval' => 0,
                'headerTemplate' => '',
                'bodyTemplate' => '{{ entitySeoUrl("product", product.id) }}',
                'productStreamId' => $this->getProductStreamId($productIds),
                'storefrontSalesChannelId' => $headlessSalesChannelId,
                'salesChannelId' => $headlessSalesChannelId,
                'salesChannelDomainId' => $headlessSalesChannelDomainId,
                'generateByCronjob' => false,
                'currencyId' => Defaults::CURRENCY,
            ],
        ], $this->context);

        $criteria = $this->createProductExportCriteria($productExportId);

        $productExport = $this->repository->search($criteria, $this->context)->getEntities()->first();
        static::assertInstanceOf(ProductExportEntity::class, $productExport);

        $exportResult = $this->service->generate($productExport, new ExportBehavior());
        static::assertInstanceOf(ProductExportResult::class, $exportResult);

        static::assertSame(implode(\PHP_EOL, $expectedUrls) . \PHP_EOL, $exportResult->getContent());
    }

    /**
     * @param list<string> $keys
     */
    private function exportProductNumbers(IdsCollection $ids, array $keys, bool $includeVariants): string
    {
        $productExportId = $this->createProductExportForProductStream($this->getProductStreamId(array_values($ids->getList($keys))), [
            'headerTemplate' => '',
            'bodyTemplate' => '{{ product.productNumber }}',
            'includeVariants' => $includeVariants,
        ]);

        $productExport = $this->repository->search($this->createProductExportCriteria($productExportId), $this->context)->getEntities()->first();
        static::assertInstanceOf(ProductExportEntity::class, $productExport);

        $exportResult = $this->service->generate($productExport, new ExportBehavior());
        static::assertInstanceOf(ProductExportResult::class, $exportResult);

        return $exportResult->getContent();
    }

    private function createProductExportCriteria(string $id): Criteria
    {
        $criteria = new Criteria([$id]);
        $criteria->addAssociations([
            'salesChannel',
            'salesChannelDomain.language',
        ]);

        return $criteria;
    }

    private function getSalesChannelId(): string
    {
        /** @var EntityRepository<SalesChannelCollection> $repository */
        $repository = static::getContainer()->get('sales_channel.repository');

        $salesChannel = $repository->search(new Criteria(), $this->context)->getEntities()->first();
        static::assertInstanceOf(SalesChannelEntity::class, $salesChannel);

        return $salesChannel->getId();
    }

    private function getSalesChannelDomain(): SalesChannelDomainEntity
    {
        /** @var EntityRepository<SalesChannelDomainCollection> $repository */
        $repository = static::getContainer()->get('sales_channel_domain.repository');

        $salesChannelDomain = $repository->search(new Criteria(), $this->context)->getEntities()->first();
        static::assertInstanceOf(SalesChannelDomainEntity::class, $salesChannelDomain);

        return $salesChannelDomain;
    }

    private function getSalesChannelDomainId(): string
    {
        return $this->getSalesChannelDomain()->getId();
    }

    /**
     * @param array<string, mixed> $override
     */
    private function createTestEntity(array $override = []): string
    {
        $this->createProductStream();

        return $this->createProductExportForProductStream('137b079935714281ba80b40f83f8d7eb', $override);
    }

    /**
     * @param array<string, mixed> $override
     */
    private function createProductExportForProductStream(string $productStreamId, array $override = []): string
    {
        $id = Uuid::randomHex();
        $this->repository->upsert([
            array_merge([
                'id' => $id,
                'fileName' => 'Testexport.csv',
                'accessKey' => Uuid::randomHex(),
                'encoding' => ProductExportEntity::ENCODING_UTF8,
                'fileFormat' => ProductExportEntity::FILE_FORMAT_CSV,
                'interval' => 0,
                'headerTemplate' => 'name,stock,category',
                'bodyTemplate' => '{{ product.name }},{{ product.stock }},{%- if product.categories.count > 0 -%}{{ product.categories.first.name }}{%- endif -%}',
                'productStreamId' => $productStreamId,
                'storefrontSalesChannelId' => $this->getSalesChannelDomain()->getSalesChannelId(),
                'salesChannelId' => $this->getSalesChannelId(),
                'salesChannelDomainId' => $this->getSalesChannelDomainId(),
                'generateByCronjob' => false,
                'currencyId' => Defaults::CURRENCY,
            ], $override),
        ], $this->context);

        return $id;
    }

    private function createEmptyProductStream(): string
    {
        $productStreamId = Uuid::randomHex();
        $connection = static::getContainer()->get(Connection::class);

        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO `product_stream` (`id`, `api_filter`, `invalid`, `created_at`, `updated_at`)
                VALUES (UNHEX(:productStreamId), NULL, 1, '2019-08-16 08:43:57.488', NULL)
            SQL,
            ['productStreamId' => $productStreamId]
        );

        $connection->executeStatement(
            <<<'SQL'
                INSERT INTO `product_stream_filter`
                    (`id`, `product_stream_id`, `parent_id`, `type`, `field`, `operator`, `value`, `parameters`, `position`, `custom_fields`, `created_at`, `updated_at`)
                VALUES
                    (UNHEX('DA6CD9776BC84463B25D5B6210DDB57B'), UNHEX(:productStreamId), NULL, 'multi', NULL, 'OR', NULL, NULL, 0, NULL, '2019-08-16 08:43:57.469', NULL),
                    (UNHEX('80B2B90171454467B769A4C161E74B87'), UNHEX(:productStreamId), UNHEX('DA6CD9776BC84463B25D5B6210DDB57B'), 'equalsAny', 'id', NULL, '', NULL, 1, NULL, '2019-08-16 08:43:57.480', NULL)
            SQL,
            ['productStreamId' => $productStreamId]
        );

        return $productStreamId;
    }

    private function createProductStream(): void
    {
        $connection = static::getContainer()->get(Connection::class);

        $randomProductIds = implode('|', \array_slice(array_column($this->createProducts(), 'id'), 0, 2));

        $connection->executeStatement("
            INSERT INTO `product_stream` (`id`, `api_filter`, `invalid`, `created_at`, `updated_at`)
            VALUES
                (UNHEX('137B079935714281BA80B40F83F8D7EB'), '[{\"type\": \"multi\", \"queries\": [{\"type\": \"multi\", \"queries\": [{\"type\": \"equalsAny\", \"field\": \"product.id\", \"value\": \"{$randomProductIds}\"}], \"operator\": \"AND\"}, {\"type\": \"multi\", \"queries\": [{\"type\": \"range\", \"field\": \"product.width\", \"parameters\": {\"gte\": 221, \"lte\": 932}}], \"operator\": \"AND\"}, {\"type\": \"multi\", \"queries\": [{\"type\": \"range\", \"field\": \"product.width\", \"parameters\": {\"lte\": 245}}], \"operator\": \"AND\"}, {\"type\": \"multi\", \"queries\": [{\"type\": \"equals\", \"field\": \"product.manufacturer.id\", \"value\": \"02f6b9aa385d4f40aaf573661b2cf919\"}, {\"type\": \"range\", \"field\": \"product.height\", \"parameters\": {\"gte\": 182}}], \"operator\": \"AND\"}], \"operator\": \"OR\"}]', 0, '2019-08-16 08:43:57.488', NULL);
        ");

        $connection->executeStatement("
            INSERT INTO `product_stream_filter` (`id`, `product_stream_id`, `parent_id`, `type`, `field`, `operator`, `value`, `parameters`, `position`, `custom_fields`, `created_at`, `updated_at`)
            VALUES
                (UNHEX('DA6CD9776BC84463B25D5B6210DDB57B'), UNHEX('137B079935714281BA80B40F83F8D7EB'), NULL, 'multi', NULL, 'OR', NULL, NULL, 0, NULL, '2019-08-16 08:43:57.469', NULL),
                (UNHEX('0EE60B6A87774E9884A832D601BE6B8F'), UNHEX('137B079935714281BA80B40F83F8D7EB'), UNHEX('DA6CD9776BC84463B25D5B6210DDB57B'), 'multi', NULL, 'AND', NULL, NULL, 1, NULL, '2019-08-16 08:43:57.478', NULL),
                (UNHEX('80B2B90171454467B769A4C161E74B87'), UNHEX('137B079935714281BA80B40F83F8D7EB'), UNHEX('0EE60B6A87774E9884A832D601BE6B8F'), 'equalsAny', 'id', NULL, '{$randomProductIds}', NULL, 1, NULL, '2019-08-16 08:43:57.480', NULL);
    ");
    }

    /**
     * @return array<array<string, mixed>>
     */
    private function createProducts(): array
    {
        $productRepository = static::getContainer()->get('product.repository');
        $manufacturerId = Uuid::randomHex();
        $taxId = Uuid::randomHex();
        $salesChannelId = $this->getSalesChannelDomain()->getSalesChannelId();
        $products = [];

        for ($i = 0; $i < 10; ++$i) {
            $groupId = Uuid::randomHex();
            $productMediaId = Uuid::randomHex();
            $mediaId = Uuid::randomHex();

            $products[] = [
                'id' => Uuid::randomHex(),
                'productNumber' => Uuid::randomHex(),
                'stock' => 1,
                'name' => 'Test',
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10, 'net' => 9, 'linked' => false]],
                'manufacturer' => ['id' => $manufacturerId, 'name' => 'test'],
                'tax' => ['id' => $taxId, 'taxRate' => 17, 'name' => 'with id'],
                'visibilities' => [
                    ['salesChannelId' => $salesChannelId, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL],
                ],
                'coverId' => $productMediaId,
                'media' => [
                    [
                        'id' => $productMediaId,
                        'position' => 1,
                        'media' => [
                            'id' => $mediaId,
                            'fileName' => 'product image',
                            'fileExtension' => 'jpg',
                            'mimeType' => 'image/jpeg',
                            'path' => 'media/product image.jpg',
                        ],
                    ],
                ],
                'options' => [
                    [
                        'id' => Uuid::randomHex(),
                        'position' => 99,
                        'colorHexCode' => '#189eff',
                        'group' => [
                            'id' => $groupId,
                            'position' => 1,
                            'translations' => [
                                Defaults::LANGUAGE_SYSTEM => [
                                    'name' => 'options-group',
                                    'description' => 'Default',
                                    'displayType' => 'Default',
                                    'sortingType' => 'Default',
                                ],
                            ],
                        ],
                        'translations' => [
                            Defaults::LANGUAGE_SYSTEM => [
                                'name' => 'Default',
                            ],
                        ],
                    ],
                    [
                        'id' => Uuid::randomHex(),
                        'position' => 98,
                        'colorHexCode' => '#ff0000',
                        'groupId' => $groupId,
                        'translations' => [
                            Defaults::LANGUAGE_SYSTEM => [
                                'name' => 'options-group',
                            ],
                        ],
                    ],
                ],
                'categories' => [
                    ['id' => Uuid::randomHex(), 'name' => 'Foobar', 'active' => $i % 2 === 0],
                ],
            ];
        }

        $productRepository->create($products, $this->context);

        return $products;
    }

    /**
     * @return list<string>
     */
    private function createHeadlessProducts(string $salesChannelId): array
    {
        $ids = new IdsCollection();
        $keys = ['headless-product-1', 'headless-product-2', 'headless-product-3'];

        $products = [];
        foreach ($keys as $key) {
            $products[] = (new ProductBuilder($ids, $key))
                ->price(10)
                ->visibility($salesChannelId)
                ->build();
        }

        static::getContainer()->get('product.repository')->create($products, $this->context);

        return array_values($ids->getList($keys));
    }

    /**
     * @param list<string> $productIds
     */
    private function getProductStreamId(array $productIds): string
    {
        $id = Uuid::randomHex();

        static::getContainer()->get('product_stream.repository')->create([
            [
                'id' => $id,
                'filters' => [
                    [
                        'type' => 'equalsAny',
                        'field' => 'id',
                        'value' => implode('|', $productIds),
                    ],
                ],
                'name' => 'testStream',
            ],
        ], $this->context);

        return $id;
    }

    private function createMixedVariantAndStandAloneProducts(): IdsCollection
    {
        $ids = new IdsCollection();
        $productRepository = static::getContainer()->get('product.repository');

        $products = [
            (new ProductBuilder($ids, 'parent-1'))
                ->price(100)
                ->visibility($this->getSalesChannelDomain()->getSalesChannelId())
                ->variant(
                    (new ProductBuilder($ids, 'variant-1'))->build()
                )
                ->variant(
                    (new ProductBuilder($ids, 'variant-2'))->build()
                )
                ->build(),
            (new ProductBuilder($ids, 'stand-alone-1'))
                ->price(100)
                ->visibility($this->getSalesChannelDomain()->getSalesChannelId())
                ->build(),
        ];

        $productRepository->create($products, Context::createDefaultContext());

        return $ids;
    }

    private function createVariantProduct(): string
    {
        $productRepository = static::getContainer()->get('product.repository');
        $manufacturerId = Uuid::randomHex();
        $taxId = Uuid::randomHex();
        $parentId = Uuid::randomHex();
        $variantId = Uuid::randomHex();
        $salesChannelId = $this->getSalesChannelDomain()->getSalesChannelId();

        $productRepository->create([
            [
                'id' => $parentId,
                'productNumber' => Uuid::randomHex(),
                'active' => true,
                'stock' => 10,
                'name' => 'Empty Stream Parent',
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10, 'net' => 9, 'linked' => false]],
                'manufacturer' => ['id' => $manufacturerId, 'name' => 'test'],
                'tax' => ['id' => $taxId, 'taxRate' => 19, 'name' => 'test'],
                'visibilities' => [
                    ['salesChannelId' => $salesChannelId, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL],
                ],
            ],
            [
                'id' => $variantId,
                'parentId' => $parentId,
                'productNumber' => Uuid::randomHex(),
                'active' => true,
                'stock' => 10,
                'name' => 'Empty Stream Variant',
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 11, 'net' => 10, 'linked' => false]],
                'manufacturerId' => $manufacturerId,
                'taxId' => $taxId,
                'visibilities' => [
                    ['salesChannelId' => $salesChannelId, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL],
                ],
            ],
        ], $this->context);

        return $variantId;
    }
}
