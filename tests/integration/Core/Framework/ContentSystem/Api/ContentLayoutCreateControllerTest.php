<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Api;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\LandingPage\Aggregate\LandingPageContentLayout\LandingPageContentLayoutCollection;
use Shopware\Core\Content\LandingPage\LandingPageCollection;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutCreator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class ContentLayoutCreateControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;
    use LayoutOverviewApiTestBehaviour;

    private const URL = '/api/_action/content-system/layout/create';

    /**
     * The privileges of the creator role of the Experience Studio for a page: none for landing pages.
     */
    private const PAGE_PRIVILEGES = ['content_layout:create', 'landing_page_content_layout:create'];

    /**
     * The tables that a create writes to.
     */
    private const CREATED_TABLES = ['content_layout', 'landing_page', 'landing_page_content_layout'];

    /**
     * The number of rows of each of {@see self::CREATED_TABLES} before the test.
     *
     * @var array<string, int>
     */
    private array $rowCounts;

    protected function setUp(): void
    {
        $this->rowCounts = $this->countRows();
    }

    #[TestDox('creates a product template with its name and one empty root, and no landing page')]
    public function testCreatesAProductTemplate(): void
    {
        $created = $this->create(['name' => 'Product Detail Wide', 'kind' => 'product']);

        static::assertNull($created['landingPageId']);
        $layout = $this->getLayouts()->get($created['id']);
        static::assertNotNull($layout);
        static::assertSame('Product Detail Wide', $layout->getName());
        static::assertSame('product', $layout->getRootSource());
        static::assertSame([LayoutCreator::ROOT_COMPONENT], array_column($layout->getLayout(), 'component'));
        static::assertSame($this->rowCounts['landing_page'], $this->countRows()['landing_page']);
    }

    #[TestDox('creates a category template for a caller that has no landing page privilege')]
    public function testCreatesATemplateWithoutLandingPagePrivileges(): void
    {
        $this->actAs(['content_layout:create']);

        $created = $this->create(['name' => 'Sale category', 'kind' => 'category']);

        $layout = $this->getLayouts()->get($created['id']);
        static::assertNotNull($layout);
        static::assertSame('category', $layout->getRootSource());
    }

    #[Group('spec:ES-MANAGE-043')]
    #[Group('spec:ES-MANAGE-051')]
    #[TestDox('creates a page with an inactive landing page that has its name, URL and sales channel and shows the page, without the privileges for landing pages')]
    public function testCreatesAPageWithItsInactiveLandingPage(): void
    {
        $this->actAs(self::PAGE_PRIVILEGES);

        $created = $this->create(['name' => 'Winter sale', 'kind' => 'landing_page', 'url' => 'winter-sale', 'salesChannelIds' => [TestDefaults::SALES_CHANNEL]]);

        $layout = $this->getLayouts()->get($created['id']);
        static::assertNotNull($layout);
        static::assertSame('Winter sale', $layout->getName());
        static::assertSame('landing_page', $layout->getRootSource());

        static::assertIsString($created['landingPageId']);
        $criteria = new Criteria([$created['landingPageId']]);
        $criteria->addAssociation('salesChannels');
        /** @var LandingPageCollection $landingPages */
        $landingPages = static::getContainer()->get('landing_page.repository')->search($criteria, Context::createDefaultContext())->getEntities();
        $landingPage = $landingPages->first();
        static::assertNotNull($landingPage);
        static::assertFalse($landingPage->isActive());
        static::assertSame('Winter sale', $landingPage->getName());
        static::assertSame('winter-sale', $landingPage->getUrl());
        static::assertSame([TestDefaults::SALES_CHANNEL], array_values($landingPage->getSalesChannels()?->getIds() ?? []));

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('landingPageId', $created['landingPageId']));
        /** @var LandingPageContentLayoutCollection $assignments */
        $assignments = static::getContainer()->get('landing_page_content_layout.repository')->search($criteria, Context::createDefaultContext())->getEntities();
        static::assertCount(1, $assignments);
        static::assertSame($created['id'], $assignments->first()?->getContentLayoutId());
        static::assertNull($assignments->first()->getSalesChannelId());
    }

    #[Group('spec:ES-MANAGE-034')]
    #[TestDox('does not create a page without a name')]
    public function testPageWithoutANameIsNotCreated(): void
    {
        $this->request(['name' => '   ', 'kind' => 'landing_page', 'url' => 'winter-sale', 'salesChannelIds' => [TestDefaults::SALES_CHANNEL]]);

        $this->assertNothingCreated(Response::HTTP_BAD_REQUEST);
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidPayloadProvider')]
    #[TestDox('rejects $_dataName and creates nothing')]
    public function testInvalidPayloadIsABadRequest(array $payload): void
    {
        $this->request($payload);

        $this->assertNothingCreated(Response::HTTP_BAD_REQUEST);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidPayloadProvider(): iterable
    {
        $page = ['name' => 'Winter sale', 'kind' => 'landing_page', 'url' => 'winter-sale', 'salesChannelIds' => [TestDefaults::SALES_CHANNEL]];

        yield 'a template without a name' => [['kind' => 'product']];
        yield 'a template whose name is only spaces' => [['name' => '  ', 'kind' => 'product']];
        yield 'a template whose name is longer than 255 characters' => [['name' => str_repeat('a', 256), 'kind' => 'category']];
        yield 'a page whose name is longer than 255 characters' => [[...$page, 'name' => str_repeat('a', 256)]];
        yield 'a kind that is neither a template nor a page' => [['name' => 'Blog post', 'kind' => 'none']];
        yield 'a page without a URL' => [array_diff_key($page, ['url' => true])];
        yield 'a page whose URL is only spaces' => [[...$page, 'url' => ' ']];
        yield 'a page without sales channels' => [array_diff_key($page, ['salesChannelIds' => true])];
        yield 'a page with an empty list of sales channels' => [[...$page, 'salesChannelIds' => []]];
        yield 'a page with a sales channel id that is no id' => [[...$page, 'salesChannelIds' => ['madame-pinsel']]];
        yield 'a template with a URL' => [['name' => 'Product Detail', 'kind' => 'product', 'url' => 'winter-sale']];
        yield 'a template with sales channels' => [['name' => 'Product Detail', 'kind' => 'product', 'salesChannelIds' => [TestDefaults::SALES_CHANNEL]]];
    }

    #[TestDox('accepts a name of 255 characters')]
    public function testNameOfTheMaximumLengthIsAccepted(): void
    {
        $created = $this->create(['name' => str_repeat('a', 255), 'kind' => 'product']);

        static::assertNotNull($this->getLayouts()->get($created['id']));
    }

    #[TestDox('rejects a field the route does not declare')]
    public function testUnknownFieldIsABadRequest(): void
    {
        $this->request(['name' => 'Product Detail', 'kind' => 'product', 'labelIds' => []]);

        static::assertSame(ContentSystemException::UNKNOWN_REQUEST_FIELD, $this->assertNothingCreated(Response::HTTP_BAD_REQUEST)['code']);
    }

    #[TestDox('leaves no layout behind when the landing page of a page names a sales channel that does not exist')]
    public function testFailingLandingPageLeavesNoLayout(): void
    {
        $this->request(['name' => 'Winter sale', 'kind' => 'landing_page', 'url' => 'winter-sale', 'salesChannelIds' => [Uuid::randomHex()]]);

        static::assertSame('FRAMEWORK__INVALID_FOREIGN_KEY_REFERENCE', $this->assertNothingCreated(Response::HTTP_BAD_REQUEST)['code']);
    }

    #[Group('spec:ES-MANAGE-033')]
    #[TestDox('answers a conflict with its own code for the name of a layout, and creates nothing')]
    public function testNameOfALayoutIsAConflict(): void
    {
        $this->create(['name' => 'Product Detail', 'kind' => 'product']);
        $rowCounts = $this->countRows();

        $this->request(['name' => 'product detail', 'kind' => 'category']);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame(
            ContentSystemException::LAYOUT_NAME_NOT_UNIQUE,
            json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['errors'][0]['code'],
        );
        static::assertSame($rowCounts, $this->countRows());
    }

    #[TestDox('requires the privilege to create a layout')]
    public function testRequiresTheCreatePrivilege(): void
    {
        $this->actAs(['content_layout:read']);

        $this->request(['name' => 'Product Detail', 'kind' => 'product']);

        $error = $this->assertNothingCreated(Response::HTTP_FORBIDDEN);
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $error['code']);
        static::assertSame(['content_layout:create'], json_decode($error['detail'], true, 512, \JSON_THROW_ON_ERROR)['missingPrivileges']);
    }

    #[TestDox('requires the privilege to assign a page to its landing page, and creates nothing without it')]
    public function testPageRequiresTheAssignmentPrivilege(): void
    {
        $this->actAs(['content_layout:create']);

        $this->request(['name' => 'Winter sale', 'kind' => 'landing_page', 'url' => 'winter-sale', 'salesChannelIds' => [TestDefaults::SALES_CHANNEL]]);

        $error = $this->assertNothingCreated(Response::HTTP_FORBIDDEN);
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $error['code']);
        static::assertSame(['landing_page_content_layout:create'], json_decode($error['detail'], true, 512, \JSON_THROW_ON_ERROR)['missingPrivileges']);
    }

    /**
     * The creator and deleter roles of the Experience Studio granted `landing_page:create` and `landing_page:delete`,
     * which the generic routes of landing pages check, and so allowed any landing page.
     *
     * @see https://github.com/shopware/shopware/pull/24358#discussion_r4945932398
     */
    #[Group('spec:ES-MANAGE-051')]
    #[TestDox('allows no other landing page through the generic API with the privileges of the creator and deleter roles')]
    public function testTheRolesAllowNoOtherLandingPage(): void
    {
        $imprintId = Uuid::randomHex();
        static::getContainer()->get('landing_page.repository')->create([[
            'id' => $imprintId,
            'name' => 'Imprint',
            'url' => 'imprint',
            'salesChannels' => [['id' => TestDefaults::SALES_CHANNEL]],
        ]], Context::createDefaultContext());
        $this->actAs([...self::PAGE_PRIVILEGES, 'content_layout:delete', 'landing_page:read', 'landing_page_content_layout:delete']);

        $this->getBrowser()->jsonRequest('POST', '/api/landing-page', [
            'name' => 'Black Friday',
            'url' => 'black-friday',
            'active' => true,
            'salesChannels' => [['id' => TestDefaults::SALES_CHANNEL]],
        ]);
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $this->getError(Response::HTTP_FORBIDDEN)['code']);

        $this->getBrowser()->request('DELETE', '/api/landing-page/' . $imprintId);
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $this->getError(Response::HTTP_FORBIDDEN)['code']);
        static::assertNotNull(static::getContainer()->get('landing_page.repository')->search(new Criteria([$imprintId]), Context::createDefaultContext())->getEntities()->first());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function request(array $payload): void
    {
        $this->getBrowser()->jsonRequest('POST', self::URL, $payload);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{id: string, landingPageId: string|null}
     */
    private function create(array $payload): array
    {
        $this->request($payload);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed> the first error of the response
     */
    private function assertNothingCreated(int $status): array
    {
        $error = $this->getError($status);
        static::assertSame($this->rowCounts, $this->countRows());

        return $error;
    }

    private function getLayouts(): ContentLayoutCollection
    {
        /** @var ContentLayoutCollection $layouts */
        $layouts = static::getContainer()->get('content_layout.repository')->search(new Criteria(), Context::createDefaultContext())->getEntities();

        return $layouts;
    }

    /**
     * @return array<string, int> the number of rows of each of {@see self::CREATED_TABLES}
     */
    private function countRows(): array
    {
        $connection = static::getContainer()->get(Connection::class);

        return array_combine(self::CREATED_TABLES, array_map(static fn (string $table): int => (int) $connection->fetchOne('SELECT COUNT(*) FROM `' . $table . '`'), self::CREATED_TABLES));
    }
}
