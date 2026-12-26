<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Administration\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('framework')]
class AdminProductStreamControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;
    use SalesChannelApiTestBehaviour;

    private IdsCollection $ids;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->prepareTestData();
    }

    public function testPreview(): void
    {
        $data = [
            'page' => 1,
            'limit' => 25,
            'filter' => [
                [
                    'field' => null,
                    'type' => 'multi',
                    'operator' => 'OR',
                    'value' => null,
                    'parameters' => null,
                    'queries' => [
                        [
                            'field' => null,
                            'type' => 'multi',
                            'operator' => 'AND',
                            'value' => null,
                            'parameters' => null,
                            'queries' => [
                                [
                                    'field' => 'cheapestPrice',
                                    'type' => 'range',
                                    'operator' => null,
                                    'value' => null,
                                    'parameters' => [
                                        'lt' => '500',
                                    ],
                                    'queries' => [],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->getBrowser()->jsonRequest(
            'POST',
            '/api/_admin/product-stream-preview/' . TestDefaults::SALES_CHANNEL,
            $data
        );
        $response = $this->getBrowser()->getResponse();

        static::assertSame(200, $this->getBrowser()->getResponse()->getStatusCode());

        $content = json_decode($response->getContent() ?: '', true, 512, \JSON_THROW_ON_ERROR);

        static::assertCount(4, $content['elements']);
        $names = array_column($content['elements'], 'name');
        static::assertContains('v.1.1', $names);
        static::assertNotContains('v.1.2', $names);
        static::assertContains('v.2.1', $names);
        static::assertContains('v.2.2', $names);
        static::assertContains('p.2', $names);
        // the price of a parent is only approximated when several price rules are active: for rule-b, v.1.1 counts with its default price
        static::assertNotContains('p.1', $names);
    }

    public function testEqualsAllPreview(): void
    {
        $this->ids->create('rot');
        $this->ids->create('grün');

        $data = [
            'page' => 1,
            'limit' => 25,
            'filter' => [
                [
                    'field' => null,
                    'type' => 'multi',
                    'operator' => 'OR',
                    'value' => null,
                    'parameters' => null,
                    'queries' => [
                        [
                            'field' => null,
                            'type' => 'multi',
                            'operator' => 'AND',
                            'value' => null,
                            'parameters' => null,
                            'queries' => [
                                [
                                    'field' => 'properties.id',
                                    'type' => 'equalsAll',
                                    'operator' => null,
                                    'value' => $this->ids->get('grün') . '|' . $this->ids->get('rot'),
                                    'parameters' => null,
                                    'queries' => [],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->getBrowser()->jsonRequest(
            'POST',
            '/api/_admin/product-stream-preview/' . TestDefaults::SALES_CHANNEL,
            $data
        );
        $response = $this->getBrowser()->getResponse();

        static::assertSame(200, $this->getBrowser()->getResponse()->getStatusCode());

        $content = json_decode($response->getContent() ?: '', true, 512, \JSON_THROW_ON_ERROR);

        static::assertCount(3, $content['elements']);
        $names = array_column($content['elements'], 'name');
        static::assertContains('v.1.1', $names);
        static::assertContains('v.1.2', $names);
        static::assertNotContains('v.2.1', $names);
        static::assertNotContains('v.2.2', $names);
    }

    public function testGroupedPreviewReflectsStorefrontPresentation(): void
    {
        $data = [
            'page' => 1,
            'limit' => 25,
            'filter' => [
                [
                    'type' => 'equalsAny',
                    'field' => 'id',
                    'value' => implode('|', $this->ids->getList(['p.1', 'v.1.1', 'v.1.2'])),
                ],
            ],
        ];

        $productRepository = static::getContainer()->get('product.repository');

        $productRepository->update([[
            'id' => $this->ids->get('p.1'),
            'variantListingConfig' => ['displayParent' => false, 'mainVariantId' => $this->ids->get('v.1.2')],
        ]], Context::createDefaultContext());
        static::assertSame(['v.1.2'], $this->fetchGroupedPreviewNames($data));

        $productRepository->update([[
            'id' => $this->ids->get('p.1'),
            'variantListingConfig' => ['displayParent' => false, 'mainVariantId' => $this->ids->get('v.1.1')],
        ]], Context::createDefaultContext());
        static::assertSame(['v.1.1'], $this->fetchGroupedPreviewNames($data));

        $productRepository->update([[
            'id' => $this->ids->get('p.1'),
            'variantListingConfig' => ['displayParent' => true, 'mainVariantId' => null],
        ]], Context::createDefaultContext());
        static::assertSame(['p.1'], $this->fetchGroupedPreviewNames($data));
    }

    public function testGroupedPreviewKeepsInactiveAndSoldOutCloseoutProducts(): void
    {
        static::getContainer()->get(SystemConfigService::class)
            ->set('core.listing.hideCloseoutProductsWhenOutOfStock', true);

        static::getContainer()->get('product.repository')->update([
            ['id' => $this->ids->get('v.1.1'), 'isCloseout' => true, 'stock' => 0],
            ['id' => $this->ids->get('v.1.2'), 'isCloseout' => true, 'stock' => 0],
            ['id' => $this->ids->get('v.2.1'), 'active' => false],
            ['id' => $this->ids->get('v.2.2'), 'active' => false],
        ], Context::createDefaultContext());

        $names = $this->fetchGroupedPreviewNames([
            'page' => 1,
            'limit' => 25,
            'filter' => [
                [
                    'type' => 'equalsAny',
                    'field' => 'id',
                    'value' => implode('|', $this->ids->getList(['v.1.1', 'v.1.2', 'v.2.1', 'v.2.2'])),
                ],
            ],
        ], 2);

        static::assertCount(2, $names);
    }

    public function testGroupedPreviewShowsConfiguredVariantEvenIfUnavailable(): void
    {
        static::getContainer()->get(SystemConfigService::class)
            ->set('core.listing.hideCloseoutProductsWhenOutOfStock', true);

        static::getContainer()->get('product.repository')->update([
            ['id' => $this->ids->get('v.1.2'), 'active' => false],
            ['id' => $this->ids->get('p.1'), 'variantListingConfig' => ['displayParent' => false, 'mainVariantId' => $this->ids->get('v.1.2')]],
            ['id' => $this->ids->get('v.2.2'), 'isCloseout' => true, 'stock' => 0],
            ['id' => $this->ids->get('p.2'), 'variantListingConfig' => ['displayParent' => false, 'mainVariantId' => $this->ids->get('v.2.2')]],
        ], Context::createDefaultContext());

        $names = $this->fetchGroupedPreviewNames([
            'page' => 1,
            'limit' => 25,
            'filter' => [
                [
                    'type' => 'equalsAny',
                    'field' => 'id',
                    'value' => implode('|', $this->ids->getList(['v.1.1', 'v.1.2', 'v.2.1', 'v.2.2'])),
                ],
            ],
        ], 2);

        sort($names);
        static::assertSame(['v.1.2', 'v.2.2'], $names);
    }

    public function testPreviewListsProductsOfEverySalesChannelWhenVisibilityIsIgnored(): void
    {
        $otherSalesChannelId = $this->ids->create('other-sales-channel');
        $this->createSalesChannel(['id' => $otherSalesChannelId, 'domains' => [['url' => 'http://other-sales-channel.test']]]);

        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'other-channel'))->price(100)->visibility($otherSalesChannelId)->build(),
            (new ProductBuilder($this->ids, 'no-channel'))->price(100)->build(),
        ], Context::createDefaultContext());

        $data = [
            'page' => 1,
            'limit' => 25,
            'filter' => [
                ['type' => 'equalsAny', 'field' => 'id', 'value' => array_values($this->ids->getList(['other-channel', 'no-channel']))],
            ],
        ];

        static::assertSame([], $this->fetchGroupedPreviewNames($data, 0));
        static::assertSame(['other-channel'], $this->fetchGroupedPreviewNames($data, 1, '&ignoreVisibility=1'));
    }

    public function testPreviewRequiresProductReadPrivilege(): void
    {
        $browser = $this->getBrowser(permissions: ['sales_channel:read']);
        $browser->jsonRequest('POST', '/api/_admin/product-stream-preview/' . TestDefaults::SALES_CHANNEL);

        static::assertSame(403, $browser->getResponse()->getStatusCode());

        $this->resetBrowser();

        $browser = $this->getBrowser(permissions: ['product:read']);
        $browser->jsonRequest('POST', '/api/_admin/product-stream-preview/' . TestDefaults::SALES_CHANNEL);

        static::assertSame(200, $browser->getResponse()->getStatusCode());
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private function fetchGroupedPreviewNames(array $data, int $expectedTotal = 1, string $additionalQuery = ''): array
    {
        $this->getBrowser()->jsonRequest(
            'POST',
            '/api/_admin/product-stream-preview/' . TestDefaults::SALES_CHANNEL . '?displayAsGroup=1' . $additionalQuery,
            $data
        );
        $response = $this->getBrowser()->getResponse();

        static::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $content = json_decode($response->getContent() ?: '', true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame($expectedTotal, $content['total']);

        return array_column($content['elements'], 'name');
    }

    private function prepareTestData(): void
    {
        static::getContainer()->get(Connection::class)->executeStatement('DELETE FROM product');

        $products = [
            (new ProductBuilder($this->ids, 'p.1'))
                ->price(900)
                ->property('rot', 'Farbe')
                ->property('grün', 'Farbe')
                ->visibility(TestDefaults::SALES_CHANNEL)
                ->prices('rule-a', 220, 'default', null, 3, true)
                ->variant(
                    (new ProductBuilder($this->ids, 'v.1.1'))
                        ->build()
                )
                ->variant(
                    (new ProductBuilder($this->ids, 'v.1.2'))
                        ->prices('rule-a', 210, 'default', null, 3, true)
                        ->prices('rule-b', 501, 'default', null, 3, true)
                        ->build()
                )
                ->build(),
            (new ProductBuilder($this->ids, 'p.2'))
                ->price(800)
                ->property('grün', 'Farbe')
                ->visibility(TestDefaults::SALES_CHANNEL)
                ->prices('rule-c', 200, 'default', null, 3, true)
                ->variant(
                    (new ProductBuilder($this->ids, 'v.2.1'))
                        ->build()
                )
                ->variant(
                    (new ProductBuilder($this->ids, 'v.2.2'))
                        ->prices('rule-d', 501, 'default', null, 3, true)
                        ->prices('rule-e', 100, 'default', null, 3, true)
                        ->build()
                )
                ->build(),
        ];

        static::getContainer()->get('product.repository')
            ->create($products, Context::createDefaultContext());

        static::getContainer()->get('rule.repository')->upsert(
            [
                ['id' => $this->ids->get('rule-a'), 'priority' => 1],
                ['id' => $this->ids->get('rule-b'), 'priority' => 2],
                ['id' => $this->ids->get('rule-c'), 'priority' => 3],
                ['id' => $this->ids->get('rule-d'), 'priority' => 4],
                ['id' => $this->ids->get('rule-e'), 'priority' => 5],
            ],
            Context::createDefaultContext()
        );
    }
}
