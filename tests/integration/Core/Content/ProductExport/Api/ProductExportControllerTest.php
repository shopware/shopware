<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\ProductExport\Api;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\ProductExport\ProductExportException;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestUser;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('inventory')]
class ProductExportControllerTest extends TestCase
{
    use AdminApiTestBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private Context $context;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();
    }

    public function testValidate(): void
    {
        $this->createProductStream();
        TestUser::createNewTestUser(
            $this->getBrowser()->getContainer()->get(Connection::class),
            ['product_export:update']
        )->authorizeBrowser($this->getBrowser());

        $url = '/api/_action/product-export/validate';

        $content = json_encode([
            'salesChannelId' => $this->getSalesChannelDomain()->getSalesChannelId(),
            'salesChannelDomainId' => $this->getSalesChannelDomainId(),
            'productStreamId' => '137b079935714281ba80b40f83f8d7eb',
            'headerTemplate' => '',
            'bodyTemplate' => '{{ product.name }}',
            'footerTemplate' => '',
            'includeVariants' => false,
            'encoding' => 'UTF-8',
            'fileFormat' => 'CSV',
            'fileName' => 'test.csv',
            'accessKey' => 'test',
            'currencyId' => Defaults::CURRENCY,
        ], \JSON_THROW_ON_ERROR);

        if (!$content) {
            $content = '';
        }

        $this->getBrowser()->request(
            'POST',
            $url,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $content
        );

        static::assertSame(Response::HTTP_NO_CONTENT, $this->getBrowser()->getResponse()->getStatusCode());
    }

    public function testPreviewAndValidateRequireProductExportUpdatePrivilege(): void
    {
        foreach (['preview', 'validate'] as $action) {
            $browser = $this->getBrowser();
            TestUser::createNewTestUser(
                $browser->getContainer()->get(Connection::class),
                []
            )->authorizeBrowser($browser);

            $browser->request('POST', \sprintf('/api/_action/product-export/%s', $action));

            static::assertSame(Response::HTTP_FORBIDDEN, $browser->getResponse()->getStatusCode());
        }
    }

    public function testValidateFailure(): void
    {
        $this->createProductStream();

        $url = '/api/_action/product-export/validate';

        $content = json_encode([
            'salesChannelId' => $this->getSalesChannelDomain()->getSalesChannelId(),
            'salesChannelDomainId' => $this->getSalesChannelDomainId(),
            'productStreamId' => '137b079935714281ba80b40f83f8d7eb',
            'headerTemplate' => '',
            'bodyTemplate' => '{{ product.name }', // Missing closing curly brace
            'footerTemplate' => '',
            'includeVariants' => false,
            'encoding' => 'UTF-8',
            'fileFormat' => 'CSV',
            'fileName' => 'test.csv',
            'accessKey' => 'test',
            'currencyId' => Defaults::CURRENCY,
        ], \JSON_THROW_ON_ERROR);

        if (!$content) {
            $content = '';
        }

        $this->getBrowser()->request(
            'POST',
            $url,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $content
        );

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $responseContent = $response->getContent();
        static::assertIsString($responseContent);
        $body = json_decode($responseContent, true, 512, \JSON_THROW_ON_ERROR);
        static::assertArrayNotHasKey('content', $body);
        static::assertSame('400', $body['errors'][0]['status']);
        static::assertSame(ProductExportException::RENDER_PRODUCT_EXCEPTION, $body['errors'][0]['code']);
        static::assertIsString($body['errors'][0]['title']);
        static::assertIsString($body['errors'][0]['detail']);
        static::assertNotSame('', $body['errors'][0]['detail']);
    }

    public function testValidateReturnsRenderedContentAndXmlErrors(): void
    {
        $this->createProductStream();

        $browser = $this->getBrowser();
        $browser->jsonRequest('POST', '/api/_action/product-export/validate', [
            'salesChannelId' => $this->getSalesChannelDomain()->getSalesChannelId(),
            'salesChannelDomainId' => $this->getSalesChannelDomainId(),
            'productStreamId' => '137b079935714281ba80b40f83f8d7eb',
            'bodyTemplate' => '<product>{{ product.name }}',
            'includeVariants' => false,
            'encoding' => 'UTF-8',
            'fileFormat' => 'xml',
            'fileName' => 'test.xml',
            'accessKey' => 'test',
            'currencyId' => Defaults::CURRENCY,
        ]);

        $response = $browser->getResponse();
        $expectedStatus = Feature::isActive('v6.8.0.0') ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK;
        static::assertSame($expectedStatus, $response->getStatusCode());
        $responseContent = $response->getContent();
        static::assertIsString($responseContent);
        $body = json_decode($responseContent, true, 512, \JSON_THROW_ON_ERROR);
        static::assertStringContainsString('<product>', $body['content']);
        static::assertIsString($body['errors'][0]['message']);
        static::assertNotSame('', $body['errors'][0]['message']);
        static::assertIsInt($body['errors'][0]['line']);
        static::assertArrayHasKey('column', $body['errors'][0]);
    }

    public function testValidateReturnsStructuredProviderErrors(): void
    {
        // the agentic-commerce providers (open-ai/google) move to SwagAgenticCommerce with 6.8
        Feature::skipTestIfActive('v6.8.0.0', $this);

        $this->createProductStream();

        $content = json_encode([
            'salesChannelId' => $this->getSalesChannelDomain()->getSalesChannelId(),
            'salesChannelDomainId' => $this->getSalesChannelDomainId(),
            'productStreamId' => '137b079935714281ba80b40f83f8d7eb',
            'headerTemplate' => '',
            'bodyTemplate' => <<<'TWIG'
{"is_eligible_search": true, "is_eligible_checkout": false, "item_id": "{{ product.id }}", "title": "Example", "description": "Example description", "url": "https://example.com/product", "brand": "ACME", "image_url": "https://example.com/image.jpg", "price": "10.99 EUR", "availability": "in_stock", "group_id": "{{ product.id }}", "listing_has_variations": false, "seller_name": "Merchant", "seller_url": "https://example.com", "target_countries": ["DE"], "store_country": "DE"}
TWIG,
            'footerTemplate' => '',
            'includeVariants' => false,
            'encoding' => 'UTF-8',
            'fileFormat' => 'jsonl',
            'fileName' => 'test.jsonl',
            'accessKey' => 'test',
            'provider' => 'open-ai',
            'currencyId' => Defaults::CURRENCY,
        ], \JSON_THROW_ON_ERROR);

        if (!$content) {
            $content = '';
        }

        $this->getBrowser()->request(
            'POST',
            '/api/_action/product-export/validate',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $content
        );

        $responseContent = $this->getBrowser()->getResponse()->getContent();
        static::assertIsString($responseContent);

        /** @var array{content: string, errors: list<array{message: string, line: int|null, column: int|null}>} $response */
        $response = json_decode($responseContent, true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(Response::HTTP_OK, $this->getBrowser()->getResponse()->getStatusCode());
        static::assertNotSame('', $response['content']);
        static::assertCount(2, $response['errors']);
        static::assertSame('The field "return_policy" must be a valid absolute URL.', $response['errors'][0]['message']);
    }

    public function testValidateFalseDomain(): void
    {
        $url = '/api/_action/product-export/validate';

        $content = json_encode([
            'salesChannelId' => Uuid::randomHex(),
            'salesChannelDomainId' => Uuid::randomHex(),
            'productStreamId' => '',
            'headerTemplate' => '',
            'bodyTemplate' => '',
            'footerTemplate' => '',
            'includeVariants' => false,
            'encoding' => 'UTF-8',
            'fileFormat' => 'CSV',
            'fileName' => 'test.csv',
            'accessKey' => 'test',
            'currencyId' => Defaults::CURRENCY,
        ], \JSON_THROW_ON_ERROR);

        if (!$content) {
            $content = '';
        }

        $this->getBrowser()->request(
            'POST',
            $url,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $content
        );

        $browserResponseContent = $this->getBrowser()->getResponse()->getContent();

        if (!$browserResponseContent) {
            $browserResponseContent = '';
        }

        static::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $this->getBrowser()->getResponse()->getStatusCode());
        static::assertStringContainsString('CONTENT__PRODUCT_EXPORT_SALES_CHANNEL_DOMAIN_NOT_FOUND', $browserResponseContent);
    }

    public function testPreview(): void
    {
        // the agentic-commerce providers (open-ai/google) move to SwagAgenticCommerce with 6.8
        Feature::skipTestIfActive('v6.8.0.0', $this);

        $this->createProductStream();
        TestUser::createNewTestUser(
            $this->getBrowser()->getContainer()->get(Connection::class),
            ['product_export:update']
        )->authorizeBrowser($this->getBrowser());

        $url = '/api/_action/product-export/preview';

        $content = json_encode([
            'salesChannelId' => $this->getSalesChannelDomain()->getSalesChannelId(),
            'salesChannelDomainId' => $this->getSalesChannelDomainId(),
            'productStreamId' => '137b079935714281ba80b40f83f8d7eb',
            'headerTemplate' => '',
            'bodyTemplate' => '{{ productExport.salesChannelId }},{{ provider.name }}',
            'footerTemplate' => '',
            'includeVariants' => false,
            'encoding' => 'UTF-8',
            'fileFormat' => 'CSV',
            'fileName' => 'test.csv',
            'accessKey' => 'test',
            'currencyId' => Defaults::CURRENCY,
            'provider' => 'open-ai',
        ], \JSON_THROW_ON_ERROR);

        if (!$content) {
            $content = '';
        }

        $this->getBrowser()->request(
            'POST',
            $url,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $content
        );

        static::assertSame(Response::HTTP_OK, $this->getBrowser()->getResponse()->getStatusCode());
        $response = $this->getBrowser()->getResponse()->getContent();
        static::assertIsString($response);
        static::assertStringContainsString('open-ai', $response);
    }

    public function testPreviewProvidesConfiguredProviderInTransientExportEntity(): void
    {
        // the agentic-commerce providers (open-ai/google) move to SwagAgenticCommerce with 6.8
        Feature::skipTestIfActive('v6.8.0.0', $this);

        $this->createProductStream();

        $content = json_encode([
            'salesChannelId' => $this->getSalesChannelDomain()->getSalesChannelId(),
            'salesChannelDomainId' => $this->getSalesChannelDomainId(),
            'productStreamId' => '137b079935714281ba80b40f83f8d7eb',
            'headerTemplate' => '',
            'bodyTemplate' => '{{ provider.name }}',
            'footerTemplate' => '',
            'includeVariants' => false,
            'encoding' => 'UTF-8',
            'fileFormat' => 'CSV',
            'fileName' => 'test.csv',
            'accessKey' => 'test',
            'provider' => 'open-ai',
            'currencyId' => Defaults::CURRENCY,
        ], \JSON_THROW_ON_ERROR);

        if (!$content) {
            $content = '';
        }

        $this->getBrowser()->request(
            'POST',
            '/api/_action/product-export/preview',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $content
        );

        $responseContent = $this->getBrowser()->getResponse()->getContent();

        static::assertSame(Response::HTTP_OK, $this->getBrowser()->getResponse()->getStatusCode());
        static::assertIsString($responseContent);
        static::assertStringContainsString('open-ai', $responseContent);
    }

    public function testPreviewRendersFeedLabelFromRequestPayload(): void
    {
        $this->createProductStream();

        $content = json_encode([
            'salesChannelId' => $this->getSalesChannelDomain()->getSalesChannelId(),
            'salesChannelDomainId' => $this->getSalesChannelDomainId(),
            'productStreamId' => '137b079935714281ba80b40f83f8d7eb',
            'headerTemplate' => '',
            'bodyTemplate' => '{{ productExport.feedLabel|default("none") }}',
            'footerTemplate' => '',
            'includeVariants' => false,
            'encoding' => 'UTF-8',
            'fileFormat' => 'CSV',
            'fileName' => 'test.csv',
            'accessKey' => 'test',
            'currencyId' => Defaults::CURRENCY,
            'feedLabel' => 'SUMMER-2026',
        ], \JSON_THROW_ON_ERROR);

        if (!$content) {
            $content = '';
        }

        $this->getBrowser()->request(
            'POST',
            '/api/_action/product-export/preview',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $content
        );

        static::assertSame(Response::HTTP_OK, $this->getBrowser()->getResponse()->getStatusCode());
        $response = $this->getBrowser()->getResponse()->getContent();
        static::assertIsString($response);
        static::assertStringContainsString('SUMMER-2026', $response);
        static::assertStringNotContainsString('none', $response);
    }

    #[DataProvider('includeInactiveProductsPayloadProvider')]
    public function testPreviewRendersInactiveProductsOnlyWhenRequestPayloadIncludesThem(bool|string $includeInactiveProducts, bool $expectInactiveProduct): void
    {
        $ids = new IdsCollection();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'product-active'))
                ->price(10)
                ->visibility($this->getSalesChannelDomain()->getSalesChannelId())
                ->build(),
            (new ProductBuilder($ids, 'product-inactive'))
                ->price(10)
                ->active(false)
                ->visibility($this->getSalesChannelDomain()->getSalesChannelId())
                ->build(),
        ], $this->context);

        static::getContainer()->get('product_stream.repository')->create([
            [
                'id' => $ids->get('stream'),
                'name' => 'inactive product stream',
                'filters' => [[
                    'type' => 'equalsAny',
                    'field' => 'id',
                    'value' => implode('|', [$ids->get('product-active'), $ids->get('product-inactive')]),
                ]],
            ],
        ], $this->context);

        $content = json_encode([
            'salesChannelId' => $this->getSalesChannelDomain()->getSalesChannelId(),
            'salesChannelDomainId' => $this->getSalesChannelDomainId(),
            'productStreamId' => $ids->get('stream'),
            'headerTemplate' => '',
            'bodyTemplate' => '{{ product.productNumber }}',
            'footerTemplate' => '',
            'includeVariants' => false,
            'includeInactiveProducts' => $includeInactiveProducts,
            'encoding' => 'UTF-8',
            'fileFormat' => 'CSV',
            'fileName' => 'test.csv',
            'accessKey' => 'test',
            'currencyId' => Defaults::CURRENCY,
        ], \JSON_THROW_ON_ERROR);

        $this->getBrowser()->request(
            'POST',
            '/api/_action/product-export/preview',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $content
        );

        static::assertSame(Response::HTTP_OK, $this->getBrowser()->getResponse()->getStatusCode());
        $response = $this->getBrowser()->getResponse()->getContent();
        static::assertIsString($response);
        static::assertStringContainsString('product-active', $response);

        if ($expectInactiveProduct) {
            static::assertStringContainsString('product-inactive', $response);
        } else {
            static::assertStringNotContainsString('product-inactive', $response);
        }
    }

    /**
     * @return iterable<string, array{bool|string, bool}>
     */
    public static function includeInactiveProductsPayloadProvider(): iterable
    {
        yield 'boolean true includes inactive products' => [true, true];
        yield 'string "false" leaves inactive products out' => ['false', false];
    }

    public function testPreviewFalseDomain(): void
    {
        $this->createProductStream();

        $url = '/api/_action/product-export/preview';

        $content = json_encode([
            'salesChannelId' => $this->getSalesChannelDomain()->getSalesChannelId(),
            'salesChannelDomainId' => Uuid::randomHex(),
            'productStreamId' => '137b079935714281ba80b40f83f8d7eb',
            'headerTemplate' => '',
            'bodyTemplate' => '{{ productExport.salesChannelId }}',
            'footerTemplate' => '',
            'includeVariants' => false,
            'encoding' => 'UTF-8',
            'fileFormat' => 'CSV',
            'fileName' => 'test.csv',
            'accessKey' => 'test',
            'currencyId' => Defaults::CURRENCY,
        ], \JSON_THROW_ON_ERROR);

        if (!$content) {
            $content = '';
        }

        $this->getBrowser()->request(
            'POST',
            $url,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $content
        );

        $browserResponseContent = $this->getBrowser()->getResponse()->getContent();

        if (!$browserResponseContent) {
            $browserResponseContent = '';
        }

        static::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $this->getBrowser()->getResponse()->getStatusCode());
        static::assertStringContainsString('CONTENT__PRODUCT_EXPORT_SALES_CHANNEL_DOMAIN_NOT_FOUND', $browserResponseContent);
    }

    public function testPreviewFalseSalesChannel(): void
    {
        $this->createProductStream();

        $url = '/api/_action/product-export/preview';

        $content = json_encode([
            'salesChannelId' => Uuid::randomHex(),
            'salesChannelDomainId' => $this->getSalesChannelDomainId(),
            'productStreamId' => '137b079935714281ba80b40f83f8d7eb',
            'headerTemplate' => '',
            'bodyTemplate' => '{{ productExport.salesChannelId }}',
            'footerTemplate' => '',
            'includeVariants' => false,
            'encoding' => 'UTF-8',
            'fileFormat' => 'CSV',
            'fileName' => 'test.csv',
            'accessKey' => 'test',
            'currencyId' => Defaults::CURRENCY,
        ], \JSON_THROW_ON_ERROR);

        if (!$content) {
            $content = '';
        }

        $this->getBrowser()->request(
            'POST',
            $url,
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $content
        );

        $browserResponseContent = $this->getBrowser()->getResponse()->getContent();

        if (!$browserResponseContent) {
            $browserResponseContent = '';
        }

        static::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $this->getBrowser()->getResponse()->getStatusCode());
        static::assertStringContainsString('CONTENT__PRODUCT_EXPORT_SALES_CHANNEL_NOT_FOUND', $browserResponseContent);
    }

    private function getSalesChannelDomain(): SalesChannelDomainEntity
    {
        /** @var EntityRepository<SalesChannelDomainCollection> $repository */
        $repository = static::getContainer()->get('sales_channel_domain.repository');

        $first = $repository->search(new Criteria(), $this->context)->getEntities()->first();

        static::assertInstanceOf(SalesChannelDomainEntity::class, $first);

        return $first;
    }

    private function getSalesChannelDomainId(): string
    {
        return $this->getSalesChannelDomain()->getId();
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
                (UNHEX('272B4392E7B34EF2ABB4827A33630C1D'), UNHEX('137B079935714281BA80B40F83F8D7EB'), UNHEX('DA6CD9776BC84463B25D5B6210DDB57B'), 'multi', NULL, 'AND', NULL, NULL, 3, NULL, '2019-08-16 08:43:57.486', NULL),
                (UNHEX('4A7AEB36426A482A8BFFA049F795F5E7'), UNHEX('137B079935714281BA80B40F83F8D7EB'), UNHEX('DA6CD9776BC84463B25D5B6210DDB57B'), 'multi', NULL, 'AND', NULL, NULL, 0, NULL, '2019-08-16 08:43:57.470', NULL),
                (UNHEX('BB87D86524FB4E7EA01EE548DD43A5AC'), UNHEX('137B079935714281BA80B40F83F8D7EB'), UNHEX('DA6CD9776BC84463B25D5B6210DDB57B'), 'multi', NULL, 'AND', NULL, NULL, 2, NULL, '2019-08-16 08:43:57.483', NULL),
                (UNHEX('56C5DF0B41954334A7B0CDFEDFE1D7E9'), UNHEX('137B079935714281BA80B40F83F8D7EB'), UNHEX('272B4392E7B34EF2ABB4827A33630C1D'), 'range', 'width', NULL, NULL, '{\"lte\":932,\"gte\":221}', 1, NULL, '2019-08-16 08:43:57.488', NULL),
                (UNHEX('6382E03A768F444E9C2A809C63102BD4'), UNHEX('137B079935714281BA80B40F83F8D7EB'), UNHEX('BB87D86524FB4E7EA01EE548DD43A5AC'), 'range', 'height', NULL, NULL, '{\"gte\":182}', 2, NULL, '2019-08-16 08:43:57.485', NULL),
                (UNHEX('7CBC1236ABCD43CAA697E9600BF1DF6E'), UNHEX('137B079935714281BA80B40F83F8D7EB'), UNHEX('4A7AEB36426A482A8BFFA049F795F5E7'), 'range', 'width', NULL, NULL, '{\"lte\":245}', 1, NULL, '2019-08-16 08:43:57.476', NULL),
                (UNHEX('80B2B90171454467B769A4C161E74B87'), UNHEX('137B079935714281BA80B40F83F8D7EB'), UNHEX('0EE60B6A87774E9884A832D601BE6B8F'), 'equalsAny', 'id', NULL, '{$randomProductIds}', NULL, 1, NULL, '2019-08-16 08:43:57.480', NULL);
    ");
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function createProducts(): array
    {
        $productRepository = static::getContainer()->get('product.repository');
        $manufacturerId = Uuid::randomHex();
        $taxId = Uuid::randomHex();
        $salesChannelId = $this->getSalesChannelDomain()->getSalesChannelId();
        $products = [];

        for ($i = 0; $i < 10; ++$i) {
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
            ];
        }

        $productRepository->create($products, $this->context);

        return $products;
    }
}
