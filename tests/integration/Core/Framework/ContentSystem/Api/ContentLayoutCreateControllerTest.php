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

    private const URL = '/api/_action/content-system/layout/create';

    private const PAGE_PRIVILEGES = ['content_layout:create', 'landing_page:create', 'landing_page_sales_channel:create', 'landing_page_content_layout:create'];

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
        static::assertSame(0, $this->countRows('landing_page'));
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
    #[TestDox('creates a page with an inactive landing page that has its name, URL and sales channel and shows the page')]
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
        $this->request(['name' => 'Product Detail', 'kind' => 'product', 'tagIds' => []]);

        static::assertSame(ContentSystemException::UNKNOWN_REQUEST_FIELD, $this->assertNothingCreated(Response::HTTP_BAD_REQUEST)['code']);
    }

    #[TestDox('leaves no layout behind when the landing page of a page names a sales channel that does not exist')]
    public function testFailingLandingPageLeavesNoLayout(): void
    {
        $this->request(['name' => 'Winter sale', 'kind' => 'landing_page', 'url' => 'winter-sale', 'salesChannelIds' => [Uuid::randomHex()]]);

        static::assertSame('FRAMEWORK__INVALID_FOREIGN_KEY_REFERENCE', $this->assertNothingCreated(Response::HTTP_BAD_REQUEST)['code']);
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

    #[TestDox('requires the privileges to create a landing page and its assignment for a page, and creates nothing without them')]
    public function testPageRequiresTheLandingPagePrivileges(): void
    {
        $this->actAs(['content_layout:create']);

        $this->request(['name' => 'Winter sale', 'kind' => 'landing_page', 'url' => 'winter-sale', 'salesChannelIds' => [TestDefaults::SALES_CHANNEL]]);

        $error = $this->assertNothingCreated(Response::HTTP_FORBIDDEN);
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $error['code']);
        static::assertSame(['landing_page:create', 'landing_page_sales_channel:create', 'landing_page_content_layout:create'], json_decode($error['detail'], true, 512, \JSON_THROW_ON_ERROR)['missingPrivileges']);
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
        $response = $this->getBrowser()->getResponse();

        static::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame(0, $this->countRows('content_layout'));
        static::assertSame(0, $this->countRows('landing_page'));
        static::assertSame(0, $this->countRows('landing_page_content_layout'));

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['errors'][0];
    }

    private function getLayouts(): ContentLayoutCollection
    {
        /** @var ContentLayoutCollection $layouts */
        $layouts = static::getContainer()->get('content_layout.repository')->search(new Criteria(), Context::createDefaultContext())->getEntities();

        return $layouts;
    }

    private function countRows(string $table): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM `' . $table . '`');
    }
}
