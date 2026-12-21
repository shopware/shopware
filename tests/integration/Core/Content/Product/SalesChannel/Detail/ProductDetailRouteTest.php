<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\SalesChannel\Detail;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\SalesChannel\Struct\BuyBoxStruct;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductDetailRoute;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('inventory')]
#[Group('store-api')]
class ProductDetailRouteTest extends TestCase
{
    use IntegrationTestBehaviour;
    use SalesChannelApiTestBehaviour;

    private const LANGUAGE_IDS = [
        'en' => Defaults::LANGUAGE_SYSTEM,
        'de' => '20354d7ae4fe47af8ff6187bc0dedede',
    ];

    private KernelBrowser $browser;

    private IdsCollection $ids;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();

        static::getContainer()->get(SystemConfigService::class)
            ->set('core.listing.hideCloseoutProductsWhenOutOfStock', false);
        static::getContainer()->get(SystemConfigService::class)
            ->set('core.listing.findBestVariant', false);

        $this->browser = $this->createCustomSalesChannelBrowser([
            'id' => $this->ids->create('sales-channel'),
        ]);

        $this->createData();
    }

    public function testLoadProduct(): void
    {
        $this->browser->request('POST', $this->getUrl($this->ids->get('product')));

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame('product_detail', $response['apiAlias']);
        static::assertArrayHasKey('product', $response);
    }

    public function testSeoCategoryIsUnchangedWhenRequestingMainCategories(): void
    {
        $context = Context::createDefaultContext();
        $salesChannelId = $this->ids->get('sales-channel');
        $salesChannel = static::getContainer()->get('sales_channel.repository')
            ->search(new Criteria([$salesChannelId]), $context)->getEntities()->first();
        static::assertInstanceOf(SalesChannelEntity::class, $salesChannel);

        $categoryId = $this->ids->create('main-category');
        static::getContainer()->get('category.repository')->create([[
            'id' => $categoryId,
            'parentId' => $salesChannel->getNavigationCategoryId(),
            'name' => 'Main category',
            'active' => true,
            'seoUrls' => [[
                'salesChannelId' => $salesChannelId,
                'languageId' => Defaults::LANGUAGE_SYSTEM,
                'routeName' => 'frontend.navigation.page',
                'pathInfo' => '/navigation/' . $categoryId,
                'seoPathInfo' => 'main-category/',
                'isCanonical' => true,
                'isModified' => true,
            ]],
        ]], $context);
        static::getContainer()->get('product.repository')->update([[
            'id' => $this->ids->get('product'),
            'categories' => [['id' => $categoryId]],
            'mainCategories' => [['categoryId' => $categoryId, 'salesChannelId' => $salesChannelId]],
        ]], $context);

        $this->browser->setServerParameter('HTTP_sw-include-seo-urls', '1');
        $this->browser->request('POST', $this->getUrl($this->ids->get('product')));
        static::assertSame(Response::HTTP_OK, $this->browser->getResponse()->getStatusCode());
        $withoutAssociation = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame($categoryId, $withoutAssociation['product']['seoCategory']['id']);
        static::assertSame('Main category', $withoutAssociation['product']['seoCategory']['translated']['name']);
        static::assertCount(1, $withoutAssociation['product']['seoCategory']['seoUrls']);
        static::assertSame('main-category/', $withoutAssociation['product']['seoCategory']['seoUrls'][0]['seoPathInfo']);

        $this->browser->request('POST', $this->getUrl($this->ids->get('product')), [
            'associations' => ['mainCategories' => []],
        ]);
        static::assertSame(Response::HTTP_OK, $this->browser->getResponse()->getStatusCode());
        $withAssociation = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertCount(1, $withAssociation['product']['mainCategories']);
        static::assertSame($withoutAssociation['product']['seoCategory'], $withAssociation['product']['seoCategory']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function nonVisibleAssociationPayloadProvider(): iterable
    {
        yield 'requested association' => [['associations' => ['searchKeywords' => []]]];
        yield 'partial field selection' => [['fields' => ['searchKeywords.keyword']]];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('nonVisibleAssociationPayloadProvider')]
    public function testStoreApiReadWithNonVisibleAssociations(array $payload): void
    {
        $url = $this->getUrl($this->ids->get('product'));
        $this->browser->request('POST', $url);

        $baseline = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(Response::HTTP_OK, $this->browser->getResponse()->getStatusCode(), print_r($baseline, true));

        $this->browser->request('POST', $url, $payload);

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        if (Feature::isActive('v6.8.0.0')) {
            static::assertSame(Response::HTTP_BAD_REQUEST, $this->browser->getResponse()->getStatusCode());
            static::assertSame('FRAMEWORK__ACCESSOR_NOT_ALLOWED', $response['errors'][0]['code']);
            static::assertArrayNotHasKey('product', $response);

            return;
        }

        static::assertSame(Response::HTTP_OK, $this->browser->getResponse()->getStatusCode(), print_r($response, true));
        static::assertSame($baseline['product'], $response['product']);
        static::assertArrayNotHasKey('searchKeywords', $response['product']);
    }

    public function testLoadProductWithMeasurementSystem(): void
    {
        $product = (new ProductBuilder($this->ids, 'measurement-system-product'))
            ->price(100)
            ->visibility($this->ids->get('sales-channel'))
            ->length(100.0)
            ->width(50.0)
            ->height(30.0)
            ->weight(1.5)
            ->build();

        static::getContainer()->get('product.repository')->create([$product], Context::createDefaultContext());

        $this->browser->request('POST', $this->getUrl($this->ids->get('measurement-system-product')));

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame('product_detail', $response['apiAlias']);
        static::assertArrayHasKey('product', $response);
        static::assertArrayHasKey('length', $response['product']);
        static::assertArrayHasKey('width', $response['product']);
        static::assertArrayHasKey('height', $response['product']);
        static::assertArrayHasKey('weight', $response['product']);

        // product dimension stay in the default unit
        static::assertSame(100, $response['product']['length']);
        static::assertSame(50, $response['product']['width']);
        static::assertSame(30, $response['product']['height']);
        static::assertSame(1.5, $response['product']['weight']);

        // measurements is calculated in the response
        static::assertArrayHasKey('measurements', $response['product']);
        static::assertSame([
            'width' => [
                'value' => 50,
                'unit' => 'mm',
            ],
            'height' => [
                'value' => 30,
                'unit' => 'mm',
            ],
            'length' => [
                'value' => 100,
                'unit' => 'mm',
            ],
            'weight' => [
                'value' => 1.5,
                'unit' => 'kg',
            ],
            'apiAlias' => 'converted_unit_set',
        ], $response['product']['measurements']);

        // change the default unit to imperial
        $salesChannelRepository = static::getContainer()->get('sales_channel.repository');
        $salesChannelRepository->update([
            [
                'id' => $this->ids->get('sales-channel'),
                'measurementUnits' => [
                    'system' => 'imperial',
                    'units' => [
                        'length' => 'in',
                        'weight' => 'lb',
                    ],
                ],
            ],
        ], Context::createDefaultContext());

        $this->browser->request('POST', $this->getUrl($this->ids->get('measurement-system-product')));

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame('product_detail', $response['apiAlias']);
        static::assertArrayHasKey('product', $response);
        static::assertArrayHasKey('length', $response['product']);
        static::assertArrayHasKey('width', $response['product']);
        static::assertArrayHasKey('height', $response['product']);
        static::assertArrayHasKey('weight', $response['product']);

        // product dimension stay in the default unit
        static::assertSame(100, $response['product']['length']);
        static::assertSame(50, $response['product']['width']);
        static::assertSame(30, $response['product']['height']);
        static::assertSame(1.5, $response['product']['weight']);

        // measurements is calculated in the response
        static::assertArrayHasKey('measurements', $response['product']);
        static::assertSame([
            'width' => [
                'value' => 1.97,
                'unit' => 'in',
            ],
            'height' => [
                'value' => 1.18,
                'unit' => 'in',
            ],
            'length' => [
                'value' => 3.94,
                'unit' => 'in',
            ],
            'weight' => [
                'value' => 3.31,
                'unit' => 'lb',
            ],
            'apiAlias' => 'converted_unit_set',
        ], $response['product']['measurements']);
    }

    public function testLoadProductVariantShowBestVariant(): void
    {
        $this->createVariantProducts(['displayParent' => true]);

        $this->browser->request('POST', $this->getUrl($this->ids->get('variants')));

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame('product_detail', $response['apiAlias']);
        static::assertArrayHasKey('product', $response);

        $product = $response['product'];
        static::assertArrayHasKey('productNumber', $product);
        static::assertSame('variant-2', $product['productNumber']);
    }

    public function testLoadProductVariantShowSelectedSingleVariant(): void
    {
        $this->createVariantProducts([
            'mainVariantId' => $this->ids->get('variant-3'),
            'displayParent' => false,
        ]);

        $this->browser->request('POST', $this->getUrl($this->ids->get('variants')));

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame('product_detail', $response['apiAlias']);
        static::assertArrayHasKey('product', $response);

        $product = $response['product'];
        static::assertArrayHasKey('productNumber', $product);
        static::assertSame('variant-3', $product['productNumber']);
    }

    public function testLoadParentSearchUsesMatchedVariantWhenFindBestVariantEnabled(): void
    {
        static::getContainer()->get(SystemConfigService::class)
            ->set('core.listing.findBestVariant', true);

        $this->createVariantProducts([
            'mainVariantId' => $this->ids->get('variant-2'),
            'displayParent' => false,
        ]);

        $this->browser->request('POST', $this->getUrl($this->ids->get('variants')) . '?search=variant-3');

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(Response::HTTP_OK, $this->browser->getResponse()->getStatusCode(), print_r($response, true));
        static::assertSame('variant-3', $response['product']['productNumber']);
    }

    public function testLoadParentSearchKeepsMainVariantWhenFindBestVariantDisabled(): void
    {
        $this->createVariantProducts([
            'mainVariantId' => $this->ids->get('variant-2'),
            'displayParent' => false,
        ]);

        $this->browser->request('POST', $this->getUrl($this->ids->get('variants')) . '?search=variant-3');

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(Response::HTTP_OK, $this->browser->getResponse()->getStatusCode(), print_r($response, true));
        static::assertSame('variant-2', $response['product']['productNumber']);
    }

    /**
     * @param array<string, mixed> $variantListingConfig
     */
    #[DataProvider('variantListingConfigProvider')]
    public function testLoadParentReturnsNotFoundWhenAllVariantsAreInactive(array $variantListingConfig): void
    {
        $this->createVariantProducts($variantListingConfig);

        static::getContainer()->get('product.repository')->update([
            ['id' => $this->ids->get('variant-1'), 'active' => false],
            ['id' => $this->ids->get('variant-2'), 'active' => false],
            ['id' => $this->ids->get('variant-3'), 'active' => false],
        ], Context::createDefaultContext());

        $this->browser->request('POST', $this->getUrl($this->ids->get('variants')));

        static::assertSame(Response::HTTP_NOT_FOUND, $this->browser->getResponse()->getStatusCode());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function variantListingConfigProvider(): iterable
    {
        yield 'display parent' => [['displayParent' => true]];
        yield 'without variant listing config' => [[]];
    }

    public function testLoadParentReturnsNotFoundWhenAllVariantsAreHiddenCloseouts(): void
    {
        static::getContainer()->get(SystemConfigService::class)
            ->set('core.listing.hideCloseoutProductsWhenOutOfStock', true);

        $this->createVariantProducts(['displayParent' => true]);

        static::getContainer()->get('product.repository')->update([
            ['id' => $this->ids->get('variant-2'), 'stock' => 0],
            ['id' => $this->ids->get('variant-3'), 'stock' => 0],
        ], Context::createDefaultContext());

        $this->browser->request('POST', $this->getUrl($this->ids->get('variants')));

        static::assertSame(Response::HTTP_NOT_FOUND, $this->browser->getResponse()->getStatusCode());
    }

    public function testLoadParentResolvesRemainingActiveVariant(): void
    {
        $this->createVariantProducts(['displayParent' => true]);

        static::getContainer()->get('product.repository')->update([
            ['id' => $this->ids->get('variant-1'), 'active' => false],
            ['id' => $this->ids->get('variant-2'), 'active' => false],
        ], Context::createDefaultContext());

        $this->browser->request('POST', $this->getUrl($this->ids->get('variants')));

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(Response::HTTP_OK, $this->browser->getResponse()->getStatusCode(), print_r($response, true));
        static::assertSame('variant-3', $response['product']['productNumber']);
    }

    public function testIncludes(): void
    {
        $this->browser->request(
            'POST',
            $this->getUrl($this->ids->get('product')),
            [
                'includes' => [
                    'product' => ['id', 'name'],
                ],
            ]
        );

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame('product_detail', $response['apiAlias']);
        static::assertArrayHasKey('product', $response);

        $product = $response['product'];
        $properties = array_keys($product);

        $expected = ['id', 'name', 'apiAlias'];
        sort($expected);
        sort($properties);

        static::assertSame($expected, $properties);
    }

    public function testExtendCriteria(): void
    {
        $this->browser->request(
            'POST',
            $this->getUrl($this->ids->get('product')),
            [
                'includes' => [
                    'product' => ['id', 'name', 'manufacturer'],
                ],
                'associations' => [
                    'manufacturer' => [],
                ],
            ]
        );

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame('product_detail', $response['apiAlias']);
        static::assertArrayHasKey('product', $response);
        static::assertArrayHasKey('manufacturer', $response['product']);
        static::assertIsArray($response['product']['manufacturer']);
        static::assertNotCount(0, $response['product']['manufacturer']);
    }

    public function testProtectedReviewCustomerAssociationCannotBeExposedThroughIncludes(): void
    {
        $this->browser->request(
            'POST',
            $this->getUrl($this->ids->get('product')),
            [
                'associations' => [
                    'productReviews' => [
                        'associations' => [
                            'customer' => [
                                'associations' => [
                                    'defaultBillingAddress' => [],
                                ],
                            ],
                        ],
                    ],
                ],
                'includes' => [
                    'product_review' => ['id', 'customer.id'],
                ],
            ]
        );

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        if (Feature::isActive('v6.8.0.0')) {
            static::assertSame(Response::HTTP_BAD_REQUEST, $this->browser->getResponse()->getStatusCode());
            static::assertArrayNotHasKey('product', $response);
            static::assertSame('FRAMEWORK__ACCESSOR_NOT_ALLOWED', $response['errors'][0]['code']);

            return;
        }

        static::assertSame(Response::HTTP_OK, $this->browser->getResponse()->getStatusCode());
        foreach ($response['product']['productReviews'] as $review) {
            static::assertArrayNotHasKey('customer', $review);
        }
    }

    public function testIncludeForCustomFields(): void
    {
        $product = (new ProductBuilder($this->ids, 'custom-fields-product'))
            ->price(100)
            ->visibility($this->ids->get('sales-channel'))
            ->customField('foo', 'foo')
            ->customField('bar', 'baz')
            ->customField('nested', [
                'foo' => 'foo',
                'bar' => 'baz',
            ])
            ->build();

        static::getContainer()->get('product.repository')->create([$product], Context::createDefaultContext());

        $this->browser->request(
            'POST',
            $this->getUrl($this->ids->get('custom-fields-product')),
            [
                'includes' => [
                    'product' => ['id', 'customFields'],
                ],
            ]
        );

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('product', $response);
        static::assertArrayHasKey('customFields', $response['product']);
        static::assertArrayHasKey('foo', $response['product']['customFields']);
        static::assertArrayHasKey('bar', $response['product']['customFields']);
        static::assertArrayHasKey('nested', $response['product']['customFields']);

        $this->browser->request(
            'POST',
            $this->getUrl($this->ids->get('custom-fields-product')),
            [
                'includes' => [
                    'product' => ['id', 'customFields.foo'],
                ],
            ]
        );

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('product', $response);
        static::assertArrayHasKey('customFields', $response['product']);
        static::assertArrayHasKey('foo', $response['product']['customFields']);
        static::assertArrayNotHasKey('bar', $response['product']['customFields']);
        static::assertArrayNotHasKey('nested', $response['product']['customFields']);

        $this->browser->request(
            'POST',
            $this->getUrl($this->ids->get('custom-fields-product')),
            [
                'includes' => [
                    'product' => ['id', 'customFields.nested.foo'],
                ],
            ]
        );

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('product', $response);
        static::assertArrayHasKey('customFields', $response['product']);
        static::assertArrayNotHasKey('foo', $response['product']['customFields']);
        static::assertArrayNotHasKey('bar', $response['product']['customFields']);
        static::assertArrayHasKey('nested', $response['product']['customFields']);
        static::assertArrayHasKey('foo', $response['product']['customFields']['nested']);
        static::assertArrayNotHasKey('bar', $response['product']['customFields']['nested']);
    }

    public function testRecursionEncodingWithLayout(): void
    {
        $this->browser->request(
            'POST',
            $this->getUrl($this->ids->get('with-layout')),
            [
                'associations' => [
                    'media' => [
                        'sort' => [['field' => 'position']],
                        'associations' => [
                            'media' => [],
                        ],
                    ],
                    'manufacturer' => [],
                    'crossSellings' => [],
                    'productReviews' => [],
                ],
            ]
        );

        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(Response::HTTP_OK, $this->browser->getResponse()->getStatusCode(), print_r($response, true));

        $expected = str_replace(
            '__stream-1__',
            $this->ids->get('stream-1'),
            (string) file_get_contents(__DIR__ . '/_fixtures/recursion_encoding_with_layout_result.json')
        );

        $expected = json_decode($expected, true, 512, \JSON_THROW_ON_ERROR);

        $this->assertArray($expected, $response);
    }

    public function testLoadProductCmsSlotConfigFromParentLanguageOverride(): void
    {
        $context = Context::createDefaultContext();
        $this->createLanguages($context);

        $slotId = $this->ids->create('translated-slot');
        static::getContainer()->get('product.repository')->create([[
            'id' => $this->ids->create('translated-product'),
            'name' => 'Translated product',
            'productNumber' => 'translated-product',
            'stock' => 10,
            'active' => true,
            'price' => [
                ['currencyId' => Defaults::CURRENCY, 'gross' => 15, 'net' => 10, 'linked' => false],
            ],
            'tax' => ['name' => 'tax', 'taxRate' => 15],
            'visibilities' => [
                ['salesChannelId' => $this->ids->get('sales-channel'), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL],
            ],
            'cmsPage' => [
                'id' => $this->ids->create('translated-product-cms-page'),
                'type' => 'product_detail',
                'sections' => [[
                    'id' => $this->ids->create('translated-section'),
                    'type' => 'default',
                    'position' => 0,
                    'blocks' => [[
                        'id' => $this->ids->create('translated-block'),
                        'type' => 'text',
                        'position' => 0,
                        'slots' => [[
                            'id' => $slotId,
                            'type' => 'text',
                            'slot' => 'content',
                            'config' => [
                                'content' => [
                                    'source' => 'static',
                                    'value' => 'layout placeholder',
                                ],
                            ],
                        ]],
                    ]],
                ]],
            ],
            'slotConfig' => [
                $slotId => [
                    'content' => [
                        'source' => 'static',
                        'value' => 'default language override',
                    ],
                ],
            ],
        ]], $context);

        $this->browser = $this->createCustomSalesChannelBrowser([
            'id' => $this->ids->get('sales-channel'),
            'languageId' => self::LANGUAGE_IDS['de'],
            'languages' => [
                ['id' => self::LANGUAGE_IDS['en']],
                ['id' => self::LANGUAGE_IDS['de']],
            ],
            'domains' => [[
                'languageId' => self::LANGUAGE_IDS['de'],
                'currencyId' => Defaults::CURRENCY,
                'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
                'url' => 'http://localhost/de-test',
            ]],
        ]);

        $this->browser->request('GET', '/store-api/context');
        $contextResponse = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $salesChannelContext = static::getContainer()->get(SalesChannelContextFactory::class)->create(
            $contextResponse['token'],
            $this->ids->get('sales-channel'),
            [SalesChannelContextService::LANGUAGE_ID => self::LANGUAGE_IDS['de']],
        );

        $response = static::getContainer()->get(ProductDetailRoute::class)->load(
            $this->ids->get('translated-product'),
            new Request(),
            $salesChannelContext,
            new Criteria(),
        );

        $slot = $response->getProduct()
            ->getCmsPage()?->getSections()?->first()?->getBlocks()?->first()?->getSlots()?->first();

        static::assertSame(
            'default language override',
            $slot?->getConfig()['content']['value'] ?? null
        );
    }

    public function testLoadInheritedProductCmsSlotConfigFromParentProductLanguageOverride(): void
    {
        $context = Context::createDefaultContext();
        $this->createLanguages($context);

        $slotId = $this->ids->create('translated-parent-slot');
        $parentProductId = $this->ids->create('translated-parent-product');
        $variantProductId = $this->ids->create('translated-variant-product');

        static::getContainer()->get('product.repository')->create([[
            'id' => $parentProductId,
            'name' => 'Translated parent product',
            'productNumber' => 'translated-parent-product',
            'stock' => 10,
            'active' => true,
            'type' => ProductDefinition::TYPE_PHYSICAL,
            'price' => [
                ['currencyId' => Defaults::CURRENCY, 'gross' => 15, 'net' => 10, 'linked' => false],
            ],
            'tax' => ['name' => 'tax', 'taxRate' => 15],
            'visibilities' => [
                ['salesChannelId' => $this->ids->get('sales-channel'), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL],
            ],
            'cmsPage' => [
                'id' => $this->ids->create('translated-parent-product-cms-page'),
                'type' => 'product_detail',
                'sections' => [[
                    'id' => $this->ids->create('translated-parent-section'),
                    'type' => 'default',
                    'position' => 0,
                    'blocks' => [[
                        'id' => $this->ids->create('translated-parent-block'),
                        'type' => 'text',
                        'position' => 0,
                        'slots' => [[
                            'id' => $slotId,
                            'type' => 'text',
                            'slot' => 'content',
                            'config' => [
                                'content' => [
                                    'source' => 'static',
                                    'value' => 'layout placeholder',
                                ],
                            ],
                        ]],
                    ]],
                ]],
            ],
            'slotConfig' => [
                $slotId => [
                    'content' => [
                        'source' => 'static',
                        'value' => 'default language override',
                    ],
                ],
            ],
            'children' => [[
                'id' => $variantProductId,
                'productNumber' => 'translated-variant-product',
                'stock' => 10,
                'active' => true,
                'type' => ProductDefinition::TYPE_PHYSICAL,
                'options' => [],
                'price' => [
                    ['currencyId' => Defaults::CURRENCY, 'gross' => 15, 'net' => 10, 'linked' => false],
                ],
            ]],
            'configuratorSettings' => [],
        ]], $context);

        $this->browser = $this->createCustomSalesChannelBrowser([
            'id' => $this->ids->get('sales-channel'),
            'languageId' => self::LANGUAGE_IDS['de'],
            'languages' => [
                ['id' => self::LANGUAGE_IDS['en']],
                ['id' => self::LANGUAGE_IDS['de']],
            ],
            'domains' => [[
                'languageId' => self::LANGUAGE_IDS['de'],
                'currencyId' => Defaults::CURRENCY,
                'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
                'url' => 'http://localhost/de-test',
            ]],
        ]);

        $this->browser->request('GET', '/store-api/context');
        $contextResponse = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $salesChannelContext = static::getContainer()->get(SalesChannelContextFactory::class)->create(
            $contextResponse['token'],
            $this->ids->get('sales-channel'),
            [SalesChannelContextService::LANGUAGE_ID => self::LANGUAGE_IDS['de']],
        );

        $response = static::getContainer()->get(ProductDetailRoute::class)->load(
            $parentProductId,
            new Request(),
            $salesChannelContext,
            new Criteria(),
        );

        static::assertSame($variantProductId, $response->getProduct()->getId());

        $slot = $response->getProduct()
            ->getCmsPage()?->getSections()?->first()?->getBlocks()?->first()?->getSlots()?->first();

        static::assertSame(
            'default language override',
            $slot?->getConfig()['content']['value'] ?? null
        );
    }

    public function testLoadVariantCmsSlotConfigWhenOnlyNonSystemLanguageTranslationExists(): void
    {
        $context = Context::createDefaultContext();
        $this->createLanguages($context);

        $slotId = $this->ids->create('de-only-variant-slot');
        $parentProductId = $this->ids->create('de-only-parent-product');
        $variantProductId = $this->ids->create('de-only-variant-product');

        static::getContainer()->get('product.repository')->create([[
            'id' => $parentProductId,
            'name' => 'Parent product',
            'productNumber' => 'de-only-parent-product',
            'stock' => 10,
            'active' => true,
            'type' => ProductDefinition::TYPE_PHYSICAL,
            'price' => [
                ['currencyId' => Defaults::CURRENCY, 'gross' => 15, 'net' => 10, 'linked' => false],
            ],
            'tax' => ['name' => 'tax', 'taxRate' => 15],
            'visibilities' => [
                ['salesChannelId' => $this->ids->get('sales-channel'), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL],
            ],
            'cmsPage' => [
                'id' => $this->ids->create('de-only-cms-page'),
                'type' => 'product_detail',
                'sections' => [[
                    'id' => $this->ids->create('de-only-section'),
                    'type' => 'default',
                    'position' => 0,
                    'blocks' => [[
                        'id' => $this->ids->create('de-only-block'),
                        'type' => 'text',
                        'position' => 0,
                        'slots' => [[
                            'id' => $slotId,
                            'type' => 'text',
                            'slot' => 'content',
                            'config' => [
                                'content' => [
                                    'source' => 'static',
                                    'value' => 'layout placeholder',
                                ],
                            ],
                        ]],
                    ]],
                ]],
            ],
            'children' => [[
                'id' => $variantProductId,
                'productNumber' => 'de-only-variant-product',
                'stock' => 10,
                'active' => true,
                'type' => ProductDefinition::TYPE_PHYSICAL,
                'options' => [],
            ]],
            'configuratorSettings' => [],
        ]], $context);

        static::getContainer()->get('product.repository')->update([[
            'id' => $variantProductId,
            'translations' => [
                self::LANGUAGE_IDS['de'] => [
                    'slotConfig' => [
                        $slotId => [
                            'content' => [
                                'source' => 'static',
                                'value' => 'german variant override',
                            ],
                        ],
                    ],
                ],
            ],
        ]], $context);

        $this->browser = $this->createCustomSalesChannelBrowser([
            'id' => $this->ids->get('sales-channel'),
            'languageId' => self::LANGUAGE_IDS['de'],
            'languages' => [
                ['id' => self::LANGUAGE_IDS['en']],
                ['id' => self::LANGUAGE_IDS['de']],
            ],
            'domains' => [[
                'languageId' => self::LANGUAGE_IDS['de'],
                'currencyId' => Defaults::CURRENCY,
                'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
                'url' => 'http://localhost/de-test',
            ]],
        ]);

        $this->browser->request('GET', '/store-api/context');
        $contextResponse = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $salesChannelContext = static::getContainer()->get(SalesChannelContextFactory::class)->create(
            $contextResponse['token'],
            $this->ids->get('sales-channel'),
            [SalesChannelContextService::LANGUAGE_ID => self::LANGUAGE_IDS['de']],
        );

        $response = static::getContainer()->get(ProductDetailRoute::class)->load(
            $variantProductId,
            new Request(),
            $salesChannelContext,
            new Criteria(),
        );

        $slot = $response->getProduct()
            ->getCmsPage()?->getSections()?->first()?->getBlocks()?->first()?->getSlots()?->first();

        static::assertSame(
            'german variant override',
            $slot?->getConfig()['content']['value'] ?? null
        );
    }

    public function testBuyBoxSlotReusesPreloadedConfiguratorWithoutRecursion(): void
    {
        $product = (new ProductBuilder($this->ids, 'configured-parent'))
            ->price(100)
            ->visibility($this->ids->get('sales-channel'))
            ->layout('variant-layout')
            ->configuratorSetting('red', 'color')
            ->configuratorSetting('blue', 'color')
            ->variant(
                (new ProductBuilder($this->ids, 'variant-red'))
                    ->price(100)
                    ->option('red', 'color')
                    ->build()
            )
            ->variant(
                (new ProductBuilder($this->ids, 'variant-blue'))
                    ->price(100)
                    ->option('blue', 'color')
                    ->build()
            )
            ->build();

        static::getContainer()->get('product.repository')->create([$product], Context::createDefaultContext());

        $this->browser->request('GET', '/store-api/context');
        $contextResponse = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $salesChannelContext = static::getContainer()->get(SalesChannelContextFactory::class)->create(
            $contextResponse['token'],
            $this->ids->get('sales-channel'),
        );

        $response = static::getContainer()->get(ProductDetailRoute::class)->load(
            $this->ids->get('variant-red'),
            new Request(),
            $salesChannelContext,
            new Criteria(),
        );

        $configurator = $response->getConfigurator();
        static::assertNotNull($configurator);
        static::assertCount(1, $configurator);

        $buyBoxSlot = $response->getProduct()->getCmsPage()?->getFirstElementOfType('buy-box');
        static::assertNotNull($buyBoxSlot);

        $buyBox = $buyBoxSlot->getData();
        static::assertInstanceOf(BuyBoxStruct::class, $buyBox);
        static::assertSame(
            $configurator,
            $buyBox->getConfiguratorSettings(),
            'Buy-box CMS slot should reuse the configurator collection already loaded by ProductDetailRoute.'
        );

        $this->browser->request('POST', $this->getUrl($this->ids->get('variant-red')));
        static::assertSame(Response::HTTP_OK, $this->browser->getResponse()->getStatusCode());

        $encoded = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertCount(1, $encoded['configurator']);
        static::assertSame($this->ids->get('color'), $encoded['configurator'][0]['id']);

        $buyBoxConfigurators = [];
        foreach ($encoded['product']['cmsPage']['sections'] as $section) {
            foreach ($section['blocks'] as $block) {
                foreach ($block['slots'] as $slot) {
                    if ($slot['type'] === 'buy-box') {
                        $buyBoxConfigurators[] = $slot['data']['configuratorSettings'];
                    }
                }
            }
        }

        static::assertCount(1, $buyBoxConfigurators);
        static::assertSame($encoded['configurator'], $buyBoxConfigurators[0]);
    }

    /**
     * @param array<string, string> $expected
     * @param array<string, string> $actual
     */
    private function assertArray(array $expected, array $actual, string $pointer = ''): void
    {
        foreach ($expected as $key => $value) {
            $current = \implode('.', \array_filter([$pointer, (string) $key]));

            static::assertArrayHasKey($key, $actual, \sprintf('Missing key %s', $current));

            if (\is_array($value)) {
                static::assertIsArray($actual[$key], \sprintf('Field %s is not an array', $current));

                $this->assertArray($value, $actual[$key], $current);

                continue;
            }

            static::assertSame($value, $actual[$key], \sprintf('Value for key %s not matching', $current));
        }
    }

    private function createData(): void
    {
        $products = [
            (new ProductBuilder($this->ids, 'product'))
                ->price(15)
                ->manufacturer('m1')
                ->visibility($this->ids->get('sales-channel'))
                ->build(),

            // regression test for: NEXT-17603
            (new ProductBuilder($this->ids, 'with-layout'))
                ->price(100)
                ->media('m1', 1)
                ->media('m2', 2)
                ->media('m3', 3)
                ->review('Test', 'test')
                ->manufacturer('m1')
                ->crossSelling('selling', 'stream-1')
                ->visibility($this->ids->get('sales-channel'))
                ->layout('l1')
                ->build(),
        ];

        static::getContainer()->get('product.repository')
            ->create($products, Context::createDefaultContext());
    }

    private function createLanguages(Context $context): void
    {
        static::getContainer()->get('language.repository')->create([[
            'id' => self::LANGUAGE_IDS['de'],
            'name' => 'TestGerman',
            'parentId' => self::LANGUAGE_IDS['en'],
            'active' => true,
            'locale' => [
                'id' => $this->ids->create('locale-de'),
                'name' => 'TestGerman',
                'territory' => 'TestGermany',
                'code' => 'de-DE-test',
            ],
            'translationCodeId' => $this->ids->get('locale-de'),
        ]], $context);
    }

    /**
     * @param array<mixed> $variantListingConfig
     */
    private function createVariantProducts(array $variantListingConfig): void
    {
        $products = [
            (new ProductBuilder($this->ids, 'variants'))
                ->price(10)
                ->media('m1', 1)
                ->visibility($this->ids->get('sales-channel'))
                ->closeout(true)
                ->stock(10)
                ->variant(
                    (new ProductBuilder($this->ids, 'variant-1'))
                        ->price(5)
                        ->visibility($this->ids->get('sales-channel'))
                        ->closeout(true)
                        ->stock(0)
                        ->build()
                )
                ->variant(
                    (new ProductBuilder($this->ids, 'variant-2'))
                        ->price(15)
                        ->visibility($this->ids->get('sales-channel'))
                        ->closeout(true)
                        ->stock(10)
                        ->build()
                )
                ->variant(
                    (new ProductBuilder($this->ids, 'variant-3'))
                        ->price(40)
                        ->visibility($this->ids->get('sales-channel'))
                        ->closeout(true)
                        ->stock(10)
                        ->build()
                )
                ->variantListingConfig($variantListingConfig)
                ->build(),
        ];

        static::getContainer()->get('product.repository')
            ->create($products, Context::createDefaultContext());
    }

    private function getUrl(string $id): string
    {
        return '/store-api/product/' . $id;
    }
}
