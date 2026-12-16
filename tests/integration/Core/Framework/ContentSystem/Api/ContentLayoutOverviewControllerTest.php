<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\TestDefaults;
use Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewFixtures;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class ContentLayoutOverviewControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;
    use LayoutOverviewApiTestBehaviour;

    private const BASE_URL = '/api/_action/content-system/layout/';

    private LayoutOverviewFixtures $fixtures;

    protected function setUp(): void
    {
        $this->fixtures = new LayoutOverviewFixtures(static::getContainer());
    }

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
        static::assertSame([
            'items' => [],
            'total' => 0,
            'totalWithoutSearch' => 0,
            'page' => 1,
            'selected' => null,
            'views' => ['all' => 0, 'product' => 0, 'category' => 0, 'landing_page' => 0, 'unused' => 0],
            'defaults' => ['product' => null, 'category' => null],
            'workspaces' => [],
        ], $this->requestJson('POST', 'overview'));
    }

    #[TestDox('answers one item per layout with the fields the Layout overview shows')]
    public function testAnswersOneItemPerLayout(): void
    {
        $defaultId = $this->fixtures->createLayout('Product Detail', 'product');
        $blogPostId = $this->fixtures->createLayout('Blog post', 'none');
        static::getContainer()->get(SystemConfigService::class)->set(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $defaultId);
        $productId = $this->createProduct();
        $this->getRepository('product_content_layout.repository')->create([[
            'productId' => $productId,
            'contentLayoutId' => $defaultId,
        ]], Context::createDefaultContext());
        // This product uses the default without an assignment, so the usage does not count it.
        $this->createProduct();

        $overview = $this->requestJson('POST', 'overview', ['sort' => 'name']);
        $items = array_column($overview['items'], null, 'name');

        static::assertSame(['Blog post', 'Product Detail'], array_keys($items));
        static::assertSame(['product' => $defaultId, 'category' => null], $overview['defaults']);
        static::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $items['Product Detail']['createdAt']);
        static::assertSame($items['Product Detail']['createdAt'], $items['Product Detail']['lastEditedAt']);
        static::assertSame([
            'id' => $defaultId,
            'name' => 'Product Detail',
            'kind' => 'product',
            'status' => 'published',
            'lastEditedAt' => $items['Product Detail']['lastEditedAt'],
            'createdAt' => $items['Product Detail']['createdAt'],
            'usage' => 1,
            'assignedCount' => 1,
            'keptLandingPageCount' => 0,
            'unused' => false,
            'default' => true,
            'defaultSalesChannels' => [],
            'workspaces' => [],
            'labelIds' => [],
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
            'keptLandingPageCount' => 0,
            'unused' => false,
            'default' => false,
            'defaultSalesChannels' => [],
            'workspaces' => [],
            'labelIds' => [],
        ], $items['Blog post']);
    }

    #[TestDox('serves a body that validates against the schema the route declares')]
    public function testResponseMatchesItsSchema(): void
    {
        $this->fixtures->createLayout('Blog post', 'none');
        $this->fixtures->createLayout('Summer sale', 'landing_page');
        $this->fixtures->createLayout('Category', 'category');
        $defaultId = $this->fixtures->createLayout('Product Detail', 'product');
        $salesChannelDefaultId = $this->fixtures->createLayout('Product Detail B2B', 'product');
        $systemConfigService = static::getContainer()->get(SystemConfigService::class);
        $systemConfigService->set(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $defaultId);
        $systemConfigService->set(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $salesChannelDefaultId, TestDefaults::SALES_CHANNEL);
        $this->createProduct();
        $this->fixtures->createWorkspace('Hero ideas', ['Product Detail']);
        $this->fixtures->createWorkspace('Autumn 2026', []);

        $overview = $this->requestJson('POST', 'overview', ['selectedId' => $defaultId]);
        $items = array_column($overview['items'], null, 'name');

        static::assertCount(5, $items);
        static::assertSame('Product Detail', $overview['selected']['name']);
        static::assertSame(['Autumn 2026', 'Hero ideas'], array_column($overview['workspaces'], 'name'));
        static::assertSame(['Hero ideas'], array_column($items['Product Detail']['workspaces'], 'name'));
        static::assertSame([TestDefaults::SALES_CHANNEL], array_column($items['Product Detail B2B']['defaultSalesChannels'], 'id'));
        $this->assertResponseMatchesSchema('content-system-layout-overview.json', '/_action/content-system/layout/overview', 'post');
    }

    #[Group('spec:ES-OVERVIEW-028')]
    #[TestDox('answers the unpublished change of one user as the status for another user')]
    public function testAllUsersSeeTheSameStatus(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $draft = $this->requestJson('POST', $layoutId . '/create-draft')['draft'];
        static::assertSame('published', $this->requestJson('POST', 'overview')['items'][0]['status']);
        $this->requestJson('POST', $layoutId . '/remove-element', [
            'elementId' => 'second',
            'draftId' => $draft['id'],
            'expectedHeadRevisionId' => $draft['headRevisionId'],
        ]);

        $this->actAs(['content_layout:read']);
        $items = $this->requestJson('POST', 'overview')['items'];

        static::assertSame(['Summer sale'], array_column($items, 'name'));
        static::assertSame('unpublished_changes', $items[0]['status']);
    }

    #[TestDox('answers the workspaces and the items of each to every user who may read workspaces')]
    public function testAllUsersSeeTheSameWorkspaces(): void
    {
        $this->fixtures->createLayout('Community', 'landing_page');
        $this->fixtures->createLayout('Summer sale', 'landing_page');
        $heroIdeasId = $this->fixtures->createWorkspace('Hero ideas', ['Community']);
        $this->fixtures->createWorkspace('Autumn 2026', []);

        $this->actAs(['content_layout:read', 'content_workspace:read']);
        $overview = $this->requestJson('POST', 'overview');

        static::assertSame(['Autumn 2026', 'Hero ideas'], array_column($overview['workspaces'], 'name'));
        static::assertSame([0, 1], array_column($overview['workspaces'], 'itemCount'));
        static::assertSame([null, null], array_column($overview['workspaces'], 'createdBy'));
        $items = array_column($overview['items'], null, 'name');
        static::assertSame([['id' => $heroIdeasId, 'name' => 'Hero ideas', 'change' => null]], $items['Community']['workspaces']);
        static::assertSame([], $items['Summer sale']['workspaces']);
    }

    #[TestDox('answers the items without any workspace to a user who may not read workspaces')]
    public function testWorkspacesNeedTheirReadPrivilege(): void
    {
        $this->fixtures->createLayout('Community', 'landing_page');
        $this->fixtures->createWorkspace('Hero ideas', ['Community']);

        $this->actAs(['content_layout:read']);
        $overview = $this->requestJson('POST', 'overview');

        static::assertSame([], $overview['workspaces']);
        static::assertSame(['Community'], array_column($overview['items'], 'name'));
        static::assertSame([], $overview['items'][0]['workspaces']);
    }

    #[TestDox('names the sales channels in which an item is the default only to a user who may read sales channels')]
    public function testSalesChannelNamesNeedTheirReadPrivilege(): void
    {
        $defaultId = $this->fixtures->createLayout('Product Detail B2B', 'product');
        static::getContainer()->get(SystemConfigService::class)->set(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $defaultId, TestDefaults::SALES_CHANNEL);

        $this->actAs(['content_layout:read', 'sales_channel:read']);
        $named = $this->requestJson('POST', 'overview')['items'][0]['defaultSalesChannels'];
        $this->actAs(['content_layout:read']);
        $unnamed = $this->requestJson('POST', 'overview')['items'][0]['defaultSalesChannels'];

        static::assertSame([TestDefaults::SALES_CHANNEL], array_column($named, 'id'));
        static::assertIsString($named[0]['name']);
        static::assertNotSame('', $named[0]['name']);
        static::assertSame([['id' => TestDefaults::SALES_CHANNEL, 'name' => null]], $unnamed);
    }

    #[TestDox('lists one page of the items that match the search and the filters, in the sort order')]
    public function testListsOnePage(): void
    {
        foreach (['Summer sale', 'Winter sale', 'Spring sale', 'Inspiration'] as $name) {
            $this->fixtures->createLayout($name, 'landing_page');
        }
        $this->fixtures->createLayout('Sale category', 'category');

        $overview = $this->requestJson('POST', 'overview', [
            'view' => 'landing_page',
            'term' => 'SALE',
            'statuses' => ['published'],
            'sort' => 'name',
            'direction' => 'desc',
            'page' => 2,
            'limit' => 2,
        ]);

        static::assertSame(['Spring sale'], array_column($overview['items'], 'name'));
        static::assertSame(3, $overview['total']);
        static::assertSame(4, $overview['totalWithoutSearch']);
        static::assertSame(2, $overview['page']);
        static::assertSame(['all' => 5, 'product' => 0, 'category' => 1, 'landing_page' => 4, 'unused' => 5], $overview['views']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidRequestProvider(): iterable
    {
        yield 'an unknown view' => [['view' => 'blog']];
        yield 'an unknown kind' => [['kinds' => ['blog']]];
        yield 'an unknown sort field' => [['sort' => 'createdAt']];
        yield 'a page before the first' => [['page' => 0]];
        yield 'a limit above 100' => [['limit' => 101]];
        yield 'a label id that is no text' => [['labelIds' => [42]]];
        yield 'a label id that is no id' => [['labelIds' => ['no id']]];
        yield 'an upper-case label id' => [['labelId' => str_repeat('A', 32)]];
        yield 'a workspace id that is no id' => [['workspaceId' => 'spring']];
        yield 'a selected id that is no id' => [['selectedId' => 'imprint']];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidRequestProvider')]
    #[TestDox('rejects a request with $_dataName')]
    public function testRejectsAnInvalidRequest(array $payload): void
    {
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'overview', $payload);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
    }

    #[TestDox('rejects a field it does not know')]
    public function testRejectsAnUnknownField(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'overview', ['search' => 'sale']);

        static::assertSame(ContentSystemException::UNKNOWN_REQUEST_FIELD, $this->getError(Response::HTTP_BAD_REQUEST)['code']);
    }

    #[TestDox('requires the read privilege')]
    public function testRequiresTheReadPrivilege(): void
    {
        $this->actAs([]);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'overview');

        $error = $this->getError(Response::HTTP_FORBIDDEN);
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $error['code']);
        static::assertSame(['content_layout:read'], json_decode($error['detail'], true, 512, \JSON_THROW_ON_ERROR)['missingPrivileges']);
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
