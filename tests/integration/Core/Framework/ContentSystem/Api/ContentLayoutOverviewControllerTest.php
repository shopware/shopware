<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Api;

use Opis\JsonSchema\Helper;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class ContentLayoutOverviewControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    private const BASE_URL = '/api/_action/content-system/layout/';

    protected function tearDown(): void
    {
        // The system config cache outlives the rolled back transaction, so the default is unset explicitly.
        $systemConfigService = static::getContainer()->get(SystemConfigService::class);
        $systemConfigService->delete(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT);
        $systemConfigService->delete(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, TestDefaults::SALES_CHANNEL);
    }

    #[TestDox('answers an empty list for a shop without layouts')]
    public function testShopWithoutLayoutsHasNoItems(): void
    {
        static::assertSame(['items' => []], $this->requestJson('GET', 'overview'));
    }

    #[TestDox('answers one item per layout with the fields the Layout overview shows')]
    public function testAnswersOneItemPerLayout(): void
    {
        $defaultId = $this->createLayout('Product Detail', 'product');
        $blogPostId = $this->createLayout('Blog post', 'none');
        static::getContainer()->get(SystemConfigService::class)->set(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $defaultId);
        $productId = $this->createProduct();
        $this->getRepository('product_content_layout.repository')->create([[
            'productId' => $productId,
            'contentLayoutId' => $defaultId,
        ]], Context::createDefaultContext());
        $this->createProduct();

        $items = array_column($this->requestJson('GET', 'overview')['items'], null, 'name');

        static::assertSame(['Blog post', 'Product Detail'], array_keys($items));
        static::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $items['Product Detail']['createdAt']);
        static::assertSame($items['Product Detail']['createdAt'], $items['Product Detail']['lastEditedAt']);
        static::assertSame([
            'id' => $defaultId,
            'name' => 'Product Detail',
            'kind' => 'product',
            'status' => 'published',
            'lastEditedAt' => $items['Product Detail']['lastEditedAt'],
            'createdAt' => $items['Product Detail']['createdAt'],
            'usage' => 2,
            'assignedCount' => 1,
            'unused' => false,
            'default' => true,
            'defaultSalesChannels' => [],
        ], $items['Product Detail']);
        static::assertSame([
            'id' => $blogPostId,
            'name' => 'Blog post',
            'kind' => null,
            'status' => 'published',
            'lastEditedAt' => $items['Blog post']['lastEditedAt'],
            'createdAt' => $items['Blog post']['createdAt'],
            'usage' => null,
            'assignedCount' => 0,
            'unused' => false,
            'default' => false,
            'defaultSalesChannels' => [],
        ], $items['Blog post']);
    }

    #[TestDox('serves a body that validates against the schema the route declares')]
    public function testResponseMatchesItsSchema(): void
    {
        $this->createLayout('Blog post', 'none');
        $this->createLayout('Summer sale', 'landing_page');
        $this->createLayout('Category', 'category');
        $defaultId = $this->createLayout('Product Detail', 'product');
        $salesChannelDefaultId = $this->createLayout('Product Detail B2B', 'product');
        $systemConfigService = static::getContainer()->get(SystemConfigService::class);
        $systemConfigService->set(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $defaultId);
        $systemConfigService->set(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $salesChannelDefaultId, TestDefaults::SALES_CHANNEL);
        $this->createProduct();

        $items = array_column($this->requestJson('GET', 'overview')['items'], null, 'name');

        static::assertCount(5, $items);
        static::assertSame([TestDefaults::SALES_CHANNEL], array_column($items['Product Detail B2B']['defaultSalesChannels'], 'id'));
        $schemaFile = file_get_contents(__DIR__ . '/../../../../../../src/Core/Framework/Api/ApiDefinition/Generator/Schema/AdminApi/paths/content-system-layout-overview.json');
        static::assertNotFalse($schemaFile);
        $document = json_decode($schemaFile, true, flags: \JSON_THROW_ON_ERROR);
        $schema = Helper::toJSON($document['paths']['/_action/content-system/layout/overview']['get']['responses']['200']['content']['application/json']['schema']);
        static::assertIsObject($schema);
        $body = json_decode((string) $this->getBrowser()->getResponse()->getContent(), false, flags: \JSON_THROW_ON_ERROR);
        static::assertNull((new Validator())->validate($body, $schema)->error());
    }

    #[Group('spec:ES-OVERVIEW-028')]
    #[TestDox('answers the unpublished change of one user as the status for another user')]
    public function testAllUsersSeeTheSameStatus(): void
    {
        $layoutId = $this->createLayout('Summer sale', 'landing_page');
        $draft = $this->requestJson('POST', $layoutId . '/create-draft')['draft'];
        static::assertSame('published', $this->requestJson('GET', 'overview')['items'][0]['status']);
        $this->requestJson('POST', $layoutId . '/remove-element', [
            'elementId' => 'second',
            'draftId' => $draft['id'],
            'expectedHeadRevisionId' => $draft['headRevisionId'],
        ]);

        $this->actAs(['content_layout:read']);
        $items = $this->requestJson('GET', 'overview')['items'];

        static::assertSame(['Summer sale'], array_column($items, 'name'));
        static::assertSame('unpublished_changes', $items[0]['status']);
    }

    #[TestDox('requires the read privilege')]
    public function testRequiresTheReadPrivilege(): void
    {
        $this->actAs([]);

        $this->getBrowser()->jsonRequest('GET', self::BASE_URL . 'overview');

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), (string) $response->getContent());
        $error = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['errors'][0];
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $error['code']);
        static::assertSame(['content_layout:read'], json_decode($error['detail'], true, 512, \JSON_THROW_ON_ERROR)['missingPrivileges']);
    }

    /**
     * Replaces the default admin browser with one authenticated as a non-admin user holding exactly $privileges, so
     * every later request in the test runs through the route ACL.
     *
     * @param list<string> $privileges
     */
    private function actAs(array $privileges): void
    {
        $this->resetBrowser();
        $this->getBrowser(true, [], $privileges);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function requestJson(string $method, string $path, array $payload = []): array
    {
        $this->getBrowser()->jsonRequest($method, self::BASE_URL . $path, $payload);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function createLayout(string $name, string $rootSource): string
    {
        $id = Uuid::randomHex();

        $this->getRepository('content_layout.repository')->create([[
            'id' => $id,
            'name' => $name,
            'version' => '1.0.0',
            'rootSource' => $rootSource,
            'layout' => array_map(
                static fn (string $elementId): array => ['id' => $elementId, 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []],
                ['first', 'second'],
            ),
        ]], Context::createDefaultContext());

        return $id;
    }

    private function createProduct(): string
    {
        $id = Uuid::randomHex();

        $this->getRepository('product.repository')->create([[
            'id' => $id,
            'productNumber' => $id,
            'name' => 'Easel',
            'stock' => 1,
            'taxId' => $this->getValidTaxId(),
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10, 'net' => 9, 'linked' => false]],
        ]], Context::createDefaultContext());

        return $id;
    }

    /**
     * @return EntityRepository<EntityCollection<Entity>>
     */
    private function getRepository(string $serviceId): EntityRepository
    {
        $repository = static::getContainer()->get($serviceId);
        static::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }
}
