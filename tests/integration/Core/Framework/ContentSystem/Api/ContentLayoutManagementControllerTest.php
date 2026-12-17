<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Api;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Context;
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
class ContentLayoutManagementControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;
    use LayoutOverviewApiTestBehaviour;

    private LayoutOverviewFixtures $fixtures;

    protected function setUp(): void
    {
        $this->fixtures = new LayoutOverviewFixtures(static::getContainer());
    }

    protected function tearDown(): void
    {
        // The system config cache outlives the rolled back transaction, so the defaults are unset explicitly.
        $systemConfigService = static::getContainer()->get(SystemConfigService::class);
        $systemConfigService->delete(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT);
        $systemConfigService->delete(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, TestDefaults::SALES_CHANNEL);
    }

    #[TestDox('copies a layout for a caller that may read and create layouts, and answers with the copy')]
    public function testCopiesALayout(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $this->actAs(['content_layout:read', 'content_layout:create']);

        $this->getBrowser()->request('POST', $this->copyUrl($layoutId));

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $copied = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame('Summer sale (Copy)', $copied['name']);
        static::assertFalse($copied['originalHasUnpublishedChanges']);
        static::assertSame('Summer sale (Copy)', $this->getConnection()->fetchOne(
            'SELECT `name` FROM `content_layout` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($copied['id'])],
        ));
        $this->assertResponseMatchesSchema('content-system-layout-management.json', '/_action/content-system/layout/{layoutId}/copy', 'post');
    }

    #[TestDox('requires the privilege to create a layout for a copy')]
    public function testCopyRequiresTheCreatePrivilege(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $layoutCount = $this->countLayouts();
        $this->actAs(['content_layout:read']);

        $this->getBrowser()->request('POST', $this->copyUrl($layoutId));

        $error = $this->getError(Response::HTTP_FORBIDDEN);
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $error['code']);
        static::assertSame(['content_layout:create'], json_decode($error['detail'], true, 512, \JSON_THROW_ON_ERROR)['missingPrivileges']);
        static::assertSame($layoutCount, $this->countLayouts());
    }

    #[TestDox('answers a copy of a layout that does not exist with not found')]
    public function testCopyOfAnUnknownLayoutIsNotFound(): void
    {
        $this->getBrowser()->request('POST', $this->copyUrl(Uuid::randomHex()));

        static::assertSame(ContentSystemException::CONTENT_LAYOUT_NOT_FOUND, $this->getError(Response::HTTP_NOT_FOUND)['code']);
    }

    #[TestDox('deletes a layout and answers with no content')]
    public function testDeletesALayout(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $this->actAs(['content_layout:delete']);

        $this->getBrowser()->request('DELETE', $this->deleteUrl($layoutId));

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
        static::assertFalse($this->layoutExists($layoutId));
    }

    #[TestDox('requires the privilege to delete a layout')]
    public function testDeleteRequiresTheDeletePrivilege(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $this->actAs(['content_layout:read']);

        $this->getBrowser()->request('DELETE', $this->deleteUrl($layoutId));

        $error = $this->getError(Response::HTTP_FORBIDDEN);
        static::assertSame(['content_layout:delete'], json_decode($error['detail'], true, 512, \JSON_THROW_ON_ERROR)['missingPrivileges']);
        static::assertTrue($this->layoutExists($layoutId));
    }

    /**
     * The generic routes of the assignments check the delete privileges of the assignment entities, which would allow
     * the change of any assignment without the editor role. The deleter role of the Experience Studio grants none of
     * them.
     */
    #[Group('spec:ES-MANAGE-052')]
    #[TestDox('deletes a template with its assignments with the privileges of the deleter role, which allow no other assignment through the generic API')]
    public function testTheDeleterRoleDeletesATemplateWithItsAssignmentsButNoOtherAssignment(): void
    {
        $oldId = $this->fixtures->createLayout('Product Detail Old', 'product');
        $wideId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $wallpaperId = $this->createAssignedProduct('Ida Wallpaper', $oldId);
        $brushId = $this->createAssignedProduct('Pinsel Pro Brush', $wideId);
        $brushAssignmentId = $this->findAssignmentId($brushId);
        static::assertNotNull($brushAssignmentId);
        $this->actAs(['content_layout:read', 'product:read', 'product_content_layout:read', 'content_layout:delete', 'content_workspace:delete']);

        $this->getBrowser()->request('DELETE', $this->deleteUrl($oldId));

        static::assertSame(Response::HTTP_NO_CONTENT, $this->getBrowser()->getResponse()->getStatusCode(), (string) $this->getBrowser()->getResponse()->getContent());
        static::assertFalse($this->layoutExists($oldId));
        static::assertNull($this->findAssignmentId($wallpaperId));

        $this->getBrowser()->request('DELETE', '/api/product-content-layout/' . $brushAssignmentId);

        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $this->getError(Response::HTTP_FORBIDDEN)['code']);
        static::assertSame($brushAssignmentId, $this->findAssignmentId($brushId));
    }

    #[TestDox('answers the delete of a default template with a conflict and keeps it')]
    public function testDeleteOfADefaultTemplateIsAConflict(): void
    {
        $layoutId = $this->fixtures->createLayout('Product detail', 'product');
        static::getContainer()->get(SystemConfigService::class)->set(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $layoutId);

        $this->getBrowser()->request('DELETE', $this->deleteUrl($layoutId));

        static::assertSame(ContentSystemException::LAYOUT_IS_DEFAULT, $this->getError(Response::HTTP_CONFLICT)['code']);
        static::assertTrue($this->layoutExists($layoutId));
    }

    #[TestDox('deletes a page with the number of landing pages the caller confirmed, and answers a different number with a conflict')]
    public function testDeleteOfAPageChecksTheConfirmedNumberOfLandingPages(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');

        $this->getBrowser()->request('DELETE', $this->deleteUrl($layoutId) . '?landingPageCount=1');

        static::assertSame(ContentSystemException::LAYOUT_LANDING_PAGES_CHANGED, $this->getError(Response::HTTP_CONFLICT)['code']);
        static::assertTrue($this->layoutExists($layoutId));

        $this->getBrowser()->request('DELETE', $this->deleteUrl($layoutId) . '?landingPageCount=0');

        static::assertSame(Response::HTTP_NO_CONTENT, $this->getBrowser()->getResponse()->getStatusCode());
        static::assertFalse($this->layoutExists($layoutId));
    }

    #[DataProvider('invalidLandingPageCountProvider')]
    #[TestDox('rejects a number of landing pages that is $_dataName')]
    public function testDeleteRejectsAnInvalidNumberOfLandingPages(string $landingPageCount): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');

        $this->getBrowser()->request('DELETE', $this->deleteUrl($layoutId) . '?landingPageCount=' . $landingPageCount);

        static::assertSame(Response::HTTP_BAD_REQUEST, $this->getBrowser()->getResponse()->getStatusCode());
        static::assertTrue($this->layoutExists($layoutId));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidLandingPageCountProvider(): iterable
    {
        yield 'no number' => ['two'];
        yield 'below zero' => ['-1'];
    }

    #[TestDox('answers the delete of a layout that does not exist with not found')]
    public function testDeleteOfAnUnknownLayoutIsNotFound(): void
    {
        $this->getBrowser()->request('DELETE', $this->deleteUrl(Uuid::randomHex()));

        static::assertSame(ContentSystemException::CONTENT_LAYOUT_NOT_FOUND, $this->getError(Response::HTTP_NOT_FOUND)['code']);
    }

    #[TestDox('assigns a product of a different template, so the overview shows the new usage of both templates')]
    #[Group('spec:ES-MANAGE-010')]
    public function testAssignsAProductOfADifferentTemplate(): void
    {
        $wideId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $oldId = $this->fixtures->createLayout('Product Detail Old', 'product');
        $this->createAssignedProduct('Ida Wallpaper', $wideId);
        $brushId = $this->createAssignedProduct('Pinsel Pro Brush', $oldId);
        static::assertSame([$wideId => 1, $oldId => 1], $this->overviewUsage($wideId, $oldId));
        $this->actAs(['content_layout:read', 'product_content_layout:create', 'product_content_layout:update', 'product_content_layout:delete']);

        $this->getBrowser()->jsonRequest('POST', $this->assignmentsUrl($wideId), ['assign' => [$brushId]]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame([$wideId => 2, $oldId => 0], $this->overviewUsage($wideId, $oldId));
    }

    #[TestDox('changes no assignment when an id is to assign and to unassign')]
    public function testAssignmentsRejectAnIdInBothLists(): void
    {
        $layoutId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $productId = Uuid::randomHex();

        $this->getBrowser()->jsonRequest('POST', $this->assignmentsUrl($layoutId), ['assign' => [$productId], 'unassign' => [$productId]]);

        static::assertSame(Response::HTTP_BAD_REQUEST, $this->getBrowser()->getResponse()->getStatusCode());
    }

    #[DataProvider('tooManyIdsProvider')]
    #[TestDox('changes no assignment when $_dataName')]
    public function testAssignmentsRejectMoreIdsThanAListHas(string $list): void
    {
        $layoutId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $productIds = array_map(static fn (): string => Uuid::randomHex(), range(0, LayoutOverviewQuery::MAX_IDS_PER_LIST));

        $this->getBrowser()->jsonRequest('POST', $this->assignmentsUrl($layoutId), [$list => $productIds]);

        $this->getError(Response::HTTP_BAD_REQUEST);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function tooManyIdsProvider(): iterable
    {
        yield 'more products to assign than a list has' => ['assign'];
        yield 'more products to unassign than a list has' => ['unassign'];
    }

    #[TestDox('assigns nothing to a page')]
    public function testAssignmentsToAPageAreRejected(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');

        $this->getBrowser()->jsonRequest('POST', $this->assignmentsUrl($layoutId), ['assign' => [Uuid::randomHex()]]);

        static::assertSame(ContentSystemException::LAYOUT_NOT_ASSIGNABLE, $this->getError(Response::HTTP_BAD_REQUEST)['code']);
    }

    #[TestDox('requires the privilege to create an assignment for a new assignment')]
    public function testAssignmentsRequireThePrivilegeOfTheChange(): void
    {
        $layoutId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        $productId = $this->createAssignedProduct('Easel', null);
        $this->actAs(['content_layout:read']);

        $this->getBrowser()->jsonRequest('POST', $this->assignmentsUrl($layoutId), ['assign' => [$productId]]);

        $error = $this->getError(Response::HTTP_FORBIDDEN);
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $error['code']);
        static::assertStringContainsString('product_content_layout:create', $error['detail']);
        static::assertSame(0, (int) $this->getConnection()->fetchOne('SELECT COUNT(*) FROM `product_content_layout` WHERE `product_id` = :id', ['id' => Uuid::fromHexToBytes($productId)]));
    }

    #[TestDox('assigns nothing when no layout has the id')]
    public function testAssignmentsOfAnUnknownLayoutAreNotFound(): void
    {
        $this->getBrowser()->jsonRequest('POST', $this->assignmentsUrl(Uuid::randomHex()), ['assign' => []]);

        static::assertSame(ContentSystemException::CONTENT_LAYOUT_NOT_FOUND, $this->getError(Response::HTTP_NOT_FOUND)['code']);
    }

    #[TestDox('makes a template the default for a caller with the editor privileges and the privileges of the system settings')]
    #[Group('spec:ES-MANAGE-008')]
    public function testMakesATemplateTheDefault(): void
    {
        $previousId = $this->fixtures->createLayout('Product Detail', 'product');
        $wideId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        static::getContainer()->get(SystemConfigService::class)->set(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $previousId);
        $this->actAs(['content_layout:update', 'system_config:update', 'system_config:create']);

        $this->getBrowser()->request('POST', $this->defaultUrl($wideId));

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame($wideId, static::getContainer()->get(SystemConfigService::class)->get(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT));
    }

    #[TestDox('requires the privileges of the system settings to make a template the default')]
    public function testMakeDefaultRequiresThePrivilegesOfTheSystemSettings(): void
    {
        $previousId = $this->fixtures->createLayout('Product Detail', 'product');
        $wideId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        static::getContainer()->get(SystemConfigService::class)->set(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $previousId);
        $this->actAs(['content_layout:read', 'content_layout:update']);

        $this->getBrowser()->request('POST', $this->defaultUrl($wideId));

        $error = $this->getError(Response::HTTP_FORBIDDEN);
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $error['code']);
        static::assertSame(['system_config:update'], json_decode($error['detail'], true, 512, \JSON_THROW_ON_ERROR)['missingPrivileges']);
        static::assertSame($previousId, static::getContainer()->get(SystemConfigService::class)->get(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT));
    }

    #[TestDox('names the sales channels that keep their own default for a caller that may read layouts and sales channels')]
    #[Group('spec:ES-MANAGE-040')]
    public function testNamesTheSalesChannelsThatKeepTheirOwnDefault(): void
    {
        $ownId = $this->fixtures->createLayout('Product Detail Storefront', 'product');
        $wideId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        static::getContainer()->get(SystemConfigService::class)->set(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $ownId, TestDefaults::SALES_CHANNEL);
        $this->actAs(['content_layout:read', 'sales_channel:read']);

        $kept = $this->requestKeptDefaults($wideId);

        static::assertCount(1, $kept);
        static::assertSame([TestDefaults::SALES_CHANNEL, $ownId, 'Product Detail Storefront'], [$kept[0]['salesChannelId'], $kept[0]['layoutId'], $kept[0]['layoutName']]);
        static::assertIsString($kept[0]['salesChannelName']);
        static::assertNotSame('', $kept[0]['salesChannelName']);
        $this->assertResponseMatchesSchema('content-system-layout-management.json', '/_action/content-system/layout/{layoutId}/default', 'get');
    }

    #[TestDox('lists the sales channels that keep their own default without their names for a caller that may not read sales channels')]
    public function testKeptDefaultsNeedTheSalesChannelReadPrivilegeForTheNames(): void
    {
        $ownId = $this->fixtures->createLayout('Product Detail Storefront', 'product');
        $wideId = $this->fixtures->createLayout('Product Detail Wide', 'product');
        static::getContainer()->get(SystemConfigService::class)->set(ProductContentLayoutDefinition::CONFIG_KEY_DEFAULT_CONTENT_LAYOUT, $ownId, TestDefaults::SALES_CHANNEL);
        $this->actAs(['content_layout:read']);

        static::assertSame([[
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'salesChannelName' => null,
            'layoutId' => $ownId,
            'layoutName' => 'Product Detail Storefront',
        ]], $this->requestKeptDefaults($wideId));
        $this->assertResponseMatchesSchema('content-system-layout-management.json', '/_action/content-system/layout/{layoutId}/default', 'get');
    }

    #[TestDox('rejects a page as a default, because only products and categories use a default')]
    public function testMakeDefaultOfAPageIsRejected(): void
    {
        $pageId = $this->fixtures->createLayout('Summer sale', 'landing_page');

        $this->getBrowser()->request('POST', $this->defaultUrl($pageId));

        static::assertSame(ContentSystemException::LAYOUT_CANNOT_BE_DEFAULT, $this->getError(Response::HTTP_BAD_REQUEST)['code']);
    }

    #[TestDox('answers the default of a layout that does not exist with not found')]
    public function testDefaultOfAnUnknownLayoutIsNotFound(): void
    {
        $this->getBrowser()->request('GET', $this->defaultUrl(Uuid::randomHex()));

        static::assertSame(ContentSystemException::CONTENT_LAYOUT_NOT_FOUND, $this->getError(Response::HTTP_NOT_FOUND)['code']);
    }

    /**
     * @param list<string> $privileges
     */
    #[DataProvider('missingRoutePrivilegeProvider')]
    #[TestDox('answers $_dataName with forbidden and names the missing privilege')]
    public function testRouteRequiresEachOfItsPrivileges(string $method, string $action, array $privileges, string $missingPrivilege): void
    {
        $layoutId = $this->fixtures->createLayout('Product Detail', 'product');
        $this->actAs($privileges);

        $this->getBrowser()->request($method, '/api/_action/content-system/layout/' . $layoutId . $action);

        $error = $this->getError(Response::HTTP_FORBIDDEN);
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $error['code']);
        static::assertSame([$missingPrivilege], json_decode($error['detail'], true, 512, \JSON_THROW_ON_ERROR)['missingPrivileges']);
    }

    /**
     * @return iterable<string, array{string, string, list<string>, string}>
     */
    public static function missingRoutePrivilegeProvider(): iterable
    {
        yield 'a copy without the privilege to read layouts' => ['POST', '/copy', ['content_layout:create'], 'content_layout:read'];
        yield 'a copy without the privilege to create layouts' => ['POST', '/copy', ['content_layout:read'], 'content_layout:create'];
        yield 'a delete without the privilege to delete layouts' => ['DELETE', '', ['content_layout:read'], 'content_layout:delete'];
        yield 'a change of the assignments without the privilege to read layouts' => ['POST', '/assignments', ['product_content_layout:create', 'product_content_layout:update', 'product_content_layout:delete'], 'content_layout:read'];
        yield 'the sales channels that keep their own default without the privilege to read layouts' => ['GET', '/default', ['sales_channel:read'], 'content_layout:read'];
        yield 'a new default without the privilege to update layouts' => ['POST', '/default', ['content_layout:read', 'system_config:update', 'system_config:create'], 'content_layout:update'];
        yield 'a new default without the privilege to update the system settings' => ['POST', '/default', ['content_layout:update', 'system_config:create'], 'system_config:update'];
        yield 'a new default without the privilege to create system settings' => ['POST', '/default', ['content_layout:update', 'system_config:update'], 'system_config:create'];
    }

    /**
     * @return string the id of a product that is visible in the default sales channel and, unless `$layoutId` is
     *                `null`, assigned to the layout for all sales channels
     */
    private function createAssignedProduct(string $name, ?string $layoutId): string
    {
        $productId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        static::getContainer()->get('product.repository')->create([[
            'id' => $productId,
            'productNumber' => $productId,
            'name' => $name,
            'stock' => 1,
            'tax' => ['name' => 'Standard', 'taxRate' => 19],
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10, 'net' => 9, 'linked' => false]],
            'visibilities' => [['salesChannelId' => TestDefaults::SALES_CHANNEL, 'visibility' => 30]],
        ]], $context);

        if ($layoutId !== null) {
            static::getContainer()->get('product_content_layout.repository')->create([[
                'productId' => $productId,
                'salesChannelId' => null,
                'contentLayoutId' => $layoutId,
            ]], $context);
        }

        return $productId;
    }

    /**
     * Reads the overview as an admin, so the browser of the test keeps its privileges.
     *
     * @return array<string, int|null> the usage of each layout, keyed by layout id
     */
    private function overviewUsage(string ...$layoutIds): array
    {
        $browser = $this->createClient();
        $this->authorizeBrowser($browser);
        $browser->jsonRequest('POST', '/api/_action/content-system/layout/overview', ['limit' => 100]);
        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        $items = array_column(json_decode((string) $browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['items'], 'usage', 'id');

        return array_map(static fn (string $layoutId): ?int => $items[$layoutId] ?? null, array_combine($layoutIds, $layoutIds));
    }

    private function copyUrl(string $layoutId): string
    {
        return '/api/_action/content-system/layout/' . $layoutId . '/copy';
    }

    private function assignmentsUrl(string $layoutId): string
    {
        return '/api/_action/content-system/layout/' . $layoutId . '/assignments';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function requestKeptDefaults(string $layoutId): array
    {
        $this->getBrowser()->request('GET', $this->defaultUrl($layoutId));

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['keptDefaults'];
    }

    private function defaultUrl(string $layoutId): string
    {
        return '/api/_action/content-system/layout/' . $layoutId . '/default';
    }

    private function deleteUrl(string $layoutId): string
    {
        return '/api/_action/content-system/layout/' . $layoutId;
    }

    private function countLayouts(): int
    {
        return (int) $this->getConnection()->fetchOne('SELECT COUNT(*) FROM `content_layout`');
    }

    private function findAssignmentId(string $productId): ?string
    {
        $id = $this->getConnection()->fetchOne(
            'SELECT LOWER(HEX(`id`)) FROM `product_content_layout` WHERE `product_id` = :productId',
            ['productId' => Uuid::fromHexToBytes($productId)],
        );

        return \is_string($id) ? $id : null;
    }

    private function layoutExists(string $layoutId): bool
    {
        return $this->getConnection()->fetchOne('SELECT 1 FROM `content_layout` WHERE `id` = :id', ['id' => Uuid::fromHexToBytes($layoutId)]) !== false;
    }

    private function getConnection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
