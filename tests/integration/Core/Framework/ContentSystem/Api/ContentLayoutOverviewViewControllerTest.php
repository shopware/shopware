<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Api;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestBrowser;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewFixtures;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class ContentLayoutOverviewViewControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    private const URL = '/api/_action/content-system/layout/overview-view';

    private const OFFLINE_PAGES = [
        'baseView' => 'all',
        'filter' => ['kinds' => ['landing_page'], 'statuses' => [], 'recent' => false, 'unused' => true],
        'sort' => ['field' => 'name', 'direction' => 'asc'],
        'columns' => ['status', 'lastEdit', 'usage', 'kind', 'created'],
    ];

    private const ALL_ITEMS = [
        'baseView' => 'all',
        'filter' => ['kinds' => [], 'statuses' => [], 'recent' => false, 'unused' => false],
        'sort' => null,
        'columns' => null,
    ];

    private TestBrowser $anna;

    private TestBrowser $ben;

    protected function setUp(): void
    {
        // Two users who are no administrators: Anna can change layouts, so she shares views, and Ben can only read
        // them. Their privileges differ also because the test user gets its e-mail address from them.
        $this->anna = $this->createBrowserOfAUser(['content_layout:read', 'content_layout:update']);
        $this->ben = $this->createBrowserOfAUser(['content_layout:read', 'product:read']);
    }

    #[Group('spec:ES-OVERVIEW-018')]
    #[TestDox('saves a personal view with its filters, sort order and columns for a user who can only read layouts, and no other user gets it')]
    public function testSavesAPersonalViewThatOtherUsersDoNotGet(): void
    {
        $created = $this->send($this->ben, 'POST', self::URL, ['name' => 'Offline pages', 'state' => self::OFFLINE_PAGES]);

        static::assertTrue(Uuid::isValid($created['id']));
        static::assertSame('Offline pages', $created['name']);
        static::assertFalse($created['shared']);
        static::assertTrue($created['isOwner']);
        static::assertSame(LayoutOverviewFixtures::withSortedKeys(self::OFFLINE_PAGES), LayoutOverviewFixtures::withSortedKeys($created['state']));
        static::assertIsString($created['createdAt']);
        static::assertNull($created['updatedAt']);

        static::assertSame(['views' => [$created]], $this->send($this->ben, 'GET', self::URL));
        static::assertSame(['views' => []], $this->send($this->anna, 'GET', self::URL));
    }

    #[Group('spec:ES-OVERVIEW-047')]
    #[TestDox('saves a personal view for a user who can only read layouts, and refuses to share it')]
    public function testAUserWhoCanOnlyReadLayoutsSavesOnlyPersonalViews(): void
    {
        $error = $this->sendRejected($this->ben, 'POST', self::URL, Response::HTTP_FORBIDDEN, ['name' => 'My pages', 'shared' => true, 'state' => self::OFFLINE_PAGES]);

        static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_SHARE_NOT_ALLOWED, $error['code']);
        static::assertSame(0, $this->countViews());

        $created = $this->send($this->ben, 'POST', self::URL, ['name' => 'My pages', 'state' => self::OFFLINE_PAGES]);
        $error = $this->sendRejected($this->ben, 'PATCH', self::URL . '/' . $created['id'], Response::HTTP_FORBIDDEN, ['shared' => true]);

        static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_SHARE_NOT_ALLOWED, $error['code']);
        static::assertSame(['views' => [$created]], $this->send($this->ben, 'GET', self::URL));
        static::assertSame(['views' => []], $this->send($this->anna, 'GET', self::URL));
    }

    #[TestDox('saves a view that keeps the sort order and the columns the Overview starts with')]
    public function testSavesAViewWithoutSortOrderAndColumns(): void
    {
        $created = $this->send($this->anna, 'POST', self::URL, ['name' => 'Everything', 'state' => self::ALL_ITEMS]);

        static::assertSame(LayoutOverviewFixtures::withSortedKeys(self::ALL_ITEMS), LayoutOverviewFixtures::withSortedKeys($created['state']));
        static::assertSame(LayoutOverviewFixtures::withSortedKeys(self::ALL_ITEMS), LayoutOverviewFixtures::withSortedKeys($this->send($this->anna, 'GET', self::URL)['views'][0]['state']));
    }

    #[TestDox('keeps a filter the server does not know as sent')]
    public function testKeepsAFilterTheServerDoesNotKnow(): void
    {
        $state = self::ALL_ITEMS;
        $state['filter']['labels'] = ['0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b'];

        static::assertSame(LayoutOverviewFixtures::withSortedKeys($state), LayoutOverviewFixtures::withSortedKeys($this->send($this->anna, 'POST', self::URL, ['name' => 'Legal', 'state' => $state])['state']));
    }

    #[Group('spec:ES-OVERVIEW-019')]
    #[TestDox('lists a shared view for another user, who can neither rename, share nor delete it, while its creator can')]
    public function testOnlyTheCreatorOfASharedViewChangesIt(): void
    {
        $created = $this->send($this->anna, 'POST', self::URL, ['name' => 'Autumn campaign', 'shared' => true, 'state' => self::OFFLINE_PAGES]);
        $url = self::URL . '/' . $created['id'];

        static::assertSame(['views' => [[...$created, 'isOwner' => false]]], $this->send($this->ben, 'GET', self::URL));

        static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_NOT_OWNED, $this->sendRejected($this->ben, 'PATCH', $url, Response::HTTP_FORBIDDEN, ['name' => 'Mine now'])['code']);
        static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_NOT_OWNED, $this->sendRejected($this->ben, 'PATCH', $url, Response::HTTP_FORBIDDEN, ['shared' => false])['code']);
        static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_NOT_OWNED, $this->sendRejected($this->ben, 'PATCH', $url, Response::HTTP_FORBIDDEN, ['state' => self::ALL_ITEMS])['code']);
        static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_NOT_OWNED, $this->sendRejected($this->ben, 'DELETE', $url, Response::HTTP_FORBIDDEN)['code']);
        static::assertSame(['views' => [$created]], $this->send($this->anna, 'GET', self::URL));

        $renamed = $this->send($this->anna, 'PATCH', $url, ['name' => 'Autumn 2026']);
        static::assertSame('Autumn 2026', $renamed['name']);
        static::assertTrue($renamed['shared']);
        static::assertSame(LayoutOverviewFixtures::withSortedKeys(self::OFFLINE_PAGES), LayoutOverviewFixtures::withSortedKeys($renamed['state']));
        static::assertIsString($renamed['updatedAt']);

        static::assertFalse($this->send($this->anna, 'PATCH', $url, ['shared' => false])['shared']);
        static::assertSame(['views' => []], $this->send($this->ben, 'GET', self::URL));

        $this->anna->jsonRequest('DELETE', $url);
        static::assertSame(Response::HTTP_NO_CONTENT, $this->anna->getResponse()->getStatusCode(), (string) $this->anna->getResponse()->getContent());
        static::assertSame(['views' => []], $this->send($this->anna, 'GET', self::URL));
    }

    #[TestDox('does not tell another user that a personal view exists')]
    public function testThePersonalViewOfAnotherUserIsNotFound(): void
    {
        $created = $this->send($this->anna, 'POST', self::URL, ['name' => 'Offline pages', 'state' => self::OFFLINE_PAGES]);
        $url = self::URL . '/' . $created['id'];

        static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_NOT_FOUND, $this->sendRejected($this->ben, 'PATCH', $url, Response::HTTP_NOT_FOUND, ['shared' => true])['code']);
        static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_NOT_FOUND, $this->sendRejected($this->ben, 'DELETE', $url, Response::HTTP_NOT_FOUND)['code']);
        static::assertSame(['views' => [$created]], $this->send($this->anna, 'GET', self::URL));
    }

    #[TestDox('does not find a view that does not exist')]
    public function testAViewThatDoesNotExistIsNotFound(): void
    {
        $url = self::URL . '/' . Uuid::randomHex();

        static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_NOT_FOUND, $this->sendRejected($this->anna, 'PATCH', $url, Response::HTTP_NOT_FOUND, ['name' => 'Offline pages'])['code']);
        static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_NOT_FOUND, $this->sendRejected($this->anna, 'DELETE', $url, Response::HTTP_NOT_FOUND)['code']);
    }

    #[TestDox('replaces the state of a view of its creator')]
    public function testTheCreatorReplacesTheStateOfAView(): void
    {
        $created = $this->send($this->anna, 'POST', self::URL, ['name' => 'Offline pages', 'state' => self::OFFLINE_PAGES]);

        $updated = $this->send($this->anna, 'PATCH', self::URL . '/' . $created['id'], ['state' => self::ALL_ITEMS]);

        static::assertSame('Offline pages', $updated['name']);
        static::assertSame(LayoutOverviewFixtures::withSortedKeys(self::ALL_ITEMS), LayoutOverviewFixtures::withSortedKeys($updated['state']));
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidPayloadProvider')]
    #[TestDox('rejects $_dataName and saves nothing')]
    public function testInvalidPayloadIsABadRequest(array $payload): void
    {
        $this->sendRejected($this->anna, 'POST', self::URL, Response::HTTP_BAD_REQUEST, $payload);

        static::assertSame(0, $this->countViews());
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidUpdateProvider')]
    #[TestDox('rejects an update with $_dataName and changes nothing')]
    public function testInvalidUpdateIsABadRequest(array $payload): void
    {
        $created = $this->send($this->anna, 'POST', self::URL, ['name' => 'Offline pages', 'state' => self::OFFLINE_PAGES]);

        $this->sendRejected($this->anna, 'PATCH', self::URL . '/' . $created['id'], Response::HTTP_BAD_REQUEST, $payload);

        static::assertSame(['views' => [$created]], $this->send($this->anna, 'GET', self::URL));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidUpdateProvider(): iterable
    {
        yield 'a name of only spaces' => [['name' => '   ']];
        yield 'a name longer than 255 characters' => [['name' => str_repeat('a', 256)]];
        yield 'a name of 255 characters between spaces' => [['name' => ' ' . str_repeat('a', 255) . ' ']];
        yield 'a state without filters' => [['state' => array_diff_key(self::OFFLINE_PAGES, ['filter' => true])]];
        yield 'a valid name and a state that is a list' => [['name' => 'Autumn campaign', 'state' => ['all']]];
        yield 'a field the route does not declare' => [['name' => 'Autumn campaign', 'createdById' => '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b']];
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidPayloadProvider(): iterable
    {
        $state = self::OFFLINE_PAGES;

        yield 'a view without a name' => [['state' => $state]];
        yield 'a name of only spaces' => [['name' => '   ', 'state' => $state]];
        yield 'a name longer than 255 characters' => [['name' => str_repeat('a', 256), 'state' => $state]];
        yield 'a name of 255 characters between spaces' => [['name' => ' ' . str_repeat('a', 255) . ' ', 'state' => $state]];
        yield 'a view without a state' => [['name' => 'Offline pages']];
        yield 'a state that is a list' => [['name' => 'Offline pages', 'state' => ['all']]];
        yield 'a state without the view it starts from' => [['name' => 'Offline pages', 'state' => array_diff_key($state, ['baseView' => true])]];
        yield 'a state with an empty view to start from' => [['name' => 'Offline pages', 'state' => [...$state, 'baseView' => '']]];
        yield 'a state without filters' => [['name' => 'Offline pages', 'state' => array_diff_key($state, ['filter' => true])]];
        yield 'a filter without the kinds' => [['name' => 'Offline pages', 'state' => [...$state, 'filter' => array_diff_key($state['filter'], ['kinds' => true])]]];
        yield 'kinds that are no list' => [['name' => 'Offline pages', 'state' => [...$state, 'filter' => [...$state['filter'], 'kinds' => 'landing_page']]]];
        yield 'a status that is no text' => [['name' => 'Offline pages', 'state' => [...$state, 'filter' => [...$state['filter'], 'statuses' => [1]]]]];
        yield 'a filter for unused items that is neither on nor off' => [['name' => 'Offline pages', 'state' => [...$state, 'filter' => [...$state['filter'], 'unused' => '1']]]];
        yield 'a state without a sort order' => [['name' => 'Offline pages', 'state' => array_diff_key($state, ['sort' => true])]];
        yield 'a sort order without a direction' => [['name' => 'Offline pages', 'state' => [...$state, 'sort' => ['field' => 'name']]]];
        yield 'a sort direction that is neither asc nor desc' => [['name' => 'Offline pages', 'state' => [...$state, 'sort' => ['field' => 'name', 'direction' => 'ASC']]]];
        yield 'a state without columns' => [['name' => 'Offline pages', 'state' => array_diff_key($state, ['columns' => true])]];
        yield 'columns that are no list' => [['name' => 'Offline pages', 'state' => [...$state, 'columns' => 'status,created']]];
        yield 'a state with a field the route does not declare' => [['name' => 'Offline pages', 'state' => [...$state, 'displayMode' => 'grid']]];
        yield 'a shared flag that is neither true nor false' => [['name' => 'Offline pages', 'shared' => 'yes', 'state' => $state]];
    }

    #[TestDox('accepts a name of 255 characters')]
    public function testNameOfTheMaximumLengthIsAccepted(): void
    {
        $name = str_repeat('a', 255);

        static::assertSame($name, $this->send($this->anna, 'POST', self::URL, ['name' => $name, 'state' => self::ALL_ITEMS])['name']);
    }

    #[TestDox('rejects a field the route does not declare')]
    public function testUnknownFieldIsABadRequest(): void
    {
        $error = $this->sendRejected($this->anna, 'POST', self::URL, Response::HTTP_BAD_REQUEST, ['name' => 'Offline pages', 'state' => self::OFFLINE_PAGES, 'createdById' => Uuid::randomHex()]);

        static::assertSame(ContentSystemException::UNKNOWN_REQUEST_FIELD, $error['code']);
        static::assertSame(0, $this->countViews());
    }

    #[TestDox('requires the privilege to read layouts on every route')]
    public function testRequiresTheReadPrivilege(): void
    {
        $created = $this->send($this->anna, 'POST', self::URL, ['name' => 'Autumn campaign', 'shared' => true, 'state' => self::OFFLINE_PAGES]);
        $url = self::URL . '/' . $created['id'];
        $stranger = $this->createBrowserOfAUser(['product:read']);

        foreach ([['GET', self::URL, []], ['POST', self::URL, ['name' => 'Mine', 'state' => self::ALL_ITEMS]], ['PATCH', $url, ['name' => 'Mine']], ['DELETE', $url, []]] as [$method, $route, $payload]) {
            $error = $this->sendRejected($stranger, $method, $route, Response::HTTP_FORBIDDEN, $payload);

            static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $error['code'], $method);
        }

        static::assertSame(1, $this->countViews());
    }

    #[TestDox('lists only the shared views for an integration, which can save no view')]
    public function testAnIntegrationReadsSharedViewsAndSavesNone(): void
    {
        $created = $this->send($this->anna, 'POST', self::URL, ['name' => 'Autumn campaign', 'shared' => true, 'state' => self::OFFLINE_PAGES]);
        $this->send($this->anna, 'POST', self::URL, ['name' => 'Offline pages', 'state' => self::OFFLINE_PAGES]);
        $integration = $this->getBrowserAuthenticatedWithIntegration();

        static::assertSame(['views' => [[...$created, 'isOwner' => false]]], $this->send($integration, 'GET', self::URL));

        $error = $this->sendRejected($integration, 'POST', self::URL, Response::HTTP_FORBIDDEN, ['name' => 'Mine', 'state' => self::ALL_ITEMS]);

        static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_REQUIRES_USER, $error['code']);
        static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_NOT_OWNED, $this->sendRejected($integration, 'DELETE', self::URL . '/' . $created['id'], Response::HTTP_FORBIDDEN)['code']);
        static::assertSame(2, $this->countViews());
    }

    /**
     * A browser authenticated as a new user who is no administrator and holds exactly $privileges, so each of its
     * requests runs through the route ACL.
     *
     * @param list<string> $privileges
     */
    private function createBrowserOfAUser(array $privileges): TestBrowser
    {
        $this->resetBrowser();

        return $this->getBrowser(true, [], $privileges);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function send(TestBrowser $browser, string $method, string $url, array $payload = []): array
    {
        $browser->jsonRequest($method, $url, $payload);
        $response = $browser->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed> the first error of the response
     */
    private function sendRejected(TestBrowser $browser, string $method, string $url, int $status, array $payload = []): array
    {
        $browser->jsonRequest($method, $url, $payload);
        $response = $browser->getResponse();

        static::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['errors'][0];
    }

    private function countViews(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM `content_layout_overview_view`');
    }
}
