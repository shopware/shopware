<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewViewStore;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class LayoutOverviewViewStoreTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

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

    private LayoutOverviewViewStore $store;

    private Connection $connection;

    private string $annaId;

    private string $benId;

    protected function setUp(): void
    {
        $this->store = static::getContainer()->get(LayoutOverviewViewStore::class);
        $this->connection = static::getContainer()->get(Connection::class);
        $fixtures = new LayoutOverviewFixtures(static::getContainer());
        $this->annaId = $fixtures->createUser('anna');
        $this->benId = $fixtures->createUser('ben');
    }

    #[Group('spec:ES-OVERVIEW-018')]
    #[TestDox('stores the filters, the sort order and the columns of a personal view, and only its user reads it')]
    public function testAPersonalViewStoresItsStateForItsUserOnly(): void
    {
        $created = $this->store->create('Offline pages', shared: false, state: self::OFFLINE_PAGES, userId: $this->annaId);

        static::assertSame('Offline pages', $created['name']);
        static::assertFalse($created['shared']);
        static::assertTrue($created['isOwner']);
        static::assertSame(LayoutOverviewFixtures::withSortedKeys(self::OFFLINE_PAGES), LayoutOverviewFixtures::withSortedKeys($created['state']));
        static::assertNull($created['updatedAt']);

        static::assertSame([$created], $this->store->list($this->annaId));
        static::assertSame([], $this->store->list($this->benId));
        static::assertSame([], $this->store->list(null));
    }

    #[TestDox('keeps the sort order and the columns of a view that has none as null')]
    public function testAViewWithoutSortOrderAndColumnsKeepsNull(): void
    {
        $created = $this->store->create('Everything', shared: false, state: self::ALL_ITEMS, userId: $this->annaId);

        static::assertSame(LayoutOverviewFixtures::withSortedKeys(self::ALL_ITEMS), LayoutOverviewFixtures::withSortedKeys($this->store->list($this->annaId)[0]['state']));
        static::assertSame(LayoutOverviewFixtures::withSortedKeys(self::ALL_ITEMS), LayoutOverviewFixtures::withSortedKeys($created['state']));
    }

    #[TestDox('keeps a filter the store does not know')]
    public function testAnUnknownFilterIsStoredAsSent(): void
    {
        $state = self::ALL_ITEMS;
        $state['filter']['labels'] = ['0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b'];

        $created = $this->store->create('Legal', shared: false, state: $state, userId: $this->annaId);

        static::assertSame(LayoutOverviewFixtures::withSortedKeys($state), LayoutOverviewFixtures::withSortedKeys($created['state']));
    }

    #[Group('spec:ES-OVERVIEW-019')]
    #[TestDox('lists a shared view for every user and names only its creator as the owner')]
    public function testASharedViewIsListedForEveryUser(): void
    {
        $created = $this->store->create('Autumn campaign', shared: true, state: self::OFFLINE_PAGES, userId: $this->annaId, mayShare: true);

        static::assertSame([$created], $this->store->list($this->annaId));
        static::assertSame([[...$created, 'isOwner' => false]], $this->store->list($this->benId));
        static::assertSame([[...$created, 'isOwner' => false]], $this->store->list(null));
    }

    #[TestDox('lists the own and the shared views by name')]
    public function testViewsAreListedByName(): void
    {
        $this->store->create('Offline pages', shared: false, state: self::OFFLINE_PAGES, userId: $this->benId);
        $this->store->create('Autumn campaign', shared: true, state: self::OFFLINE_PAGES, userId: $this->annaId, mayShare: true);
        $this->store->create('Legal', shared: false, state: self::OFFLINE_PAGES, userId: $this->annaId);

        static::assertSame(['Autumn campaign', 'Offline pages'], array_column($this->store->list($this->benId), 'name'));
    }

    #[Group('spec:ES-OVERVIEW-019')]
    #[TestDox('lets the user who created a view rename and share it, and change its state')]
    public function testTheCreatorChangesAView(): void
    {
        $viewId = $this->store->create('Offline pages', shared: false, state: self::OFFLINE_PAGES, userId: $this->annaId)['id'];

        $renamed = $this->store->update($viewId, $this->annaId, name: 'Autumn campaign', shared: null, state: null);

        static::assertSame('Autumn campaign', $renamed['name']);
        static::assertFalse($renamed['shared']);
        static::assertSame(LayoutOverviewFixtures::withSortedKeys(self::OFFLINE_PAGES), LayoutOverviewFixtures::withSortedKeys($renamed['state']));
        static::assertNotNull($renamed['updatedAt']);

        $shared = $this->store->update($viewId, $this->annaId, name: null, shared: true, state: self::ALL_ITEMS, mayShare: true);

        static::assertSame('Autumn campaign', $shared['name']);
        static::assertTrue($shared['shared']);
        static::assertSame(LayoutOverviewFixtures::withSortedKeys(self::ALL_ITEMS), LayoutOverviewFixtures::withSortedKeys($shared['state']));
        static::assertSame(['Autumn campaign'], array_column($this->store->list($this->benId), 'name'));

        $this->store->update($viewId, $this->annaId, name: null, shared: false, state: null);

        static::assertSame([], $this->store->list($this->benId));
    }

    #[Group('spec:ES-OVERVIEW-047')]
    #[TestDox('saves a personal view for a user who may not share, and shares none of their views')]
    public function testAUserWhoMayNotShareSavesOnlyPersonalViews(): void
    {
        try {
            $this->store->create('My pages', shared: true, state: self::OFFLINE_PAGES, userId: $this->benId);
            static::fail('A user who may not share saved a shared view.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_SHARE_NOT_ALLOWED, $exception->getErrorCode());
        }

        static::assertSame([], $this->store->list($this->benId));

        $created = $this->store->create('My pages', shared: false, state: self::OFFLINE_PAGES, userId: $this->benId);

        try {
            $this->store->update($created['id'], $this->benId, name: null, shared: true, state: null);
            static::fail('A user who may not share made a personal view shared.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_SHARE_NOT_ALLOWED, $exception->getErrorCode());
        }

        static::assertSame([$created], $this->store->list($this->benId));
        static::assertSame([], $this->store->list($this->annaId));
    }

    #[TestDox('lets the owner of a shared view rename it, keep it shared and make it personal after they may no longer share')]
    public function testTheOwnerOfASharedViewChangesItWithoutThePermissionToShare(): void
    {
        $viewId = $this->store->create('Autumn campaign', shared: true, state: self::OFFLINE_PAGES, userId: $this->annaId, mayShare: true)['id'];

        static::assertSame('Autumn 2026', $this->store->update($viewId, $this->annaId, name: 'Autumn 2026', shared: null, state: null)['name']);
        static::assertTrue($this->store->update($viewId, $this->annaId, name: null, shared: true, state: self::ALL_ITEMS)['shared']);
        static::assertFalse($this->store->update($viewId, $this->annaId, name: null, shared: false, state: null)['shared']);

        $this->expectExceptionObject(ContentSystemException::layoutOverviewViewShareNotAllowed());

        $this->store->update($viewId, $this->annaId, name: null, shared: true, state: null);
    }

    #[TestDox('changes nothing of a view when no value is given')]
    public function testAnUpdateWithoutValuesChangesNothing(): void
    {
        $created = $this->store->create('Offline pages', shared: false, state: self::OFFLINE_PAGES, userId: $this->annaId);

        static::assertSame($created, $this->store->update($created['id'], $this->annaId, name: null, shared: null, state: null));
    }

    #[Group('spec:ES-OVERVIEW-019')]
    #[TestDox('does not let another user rename, share or change a shared view')]
    public function testAnotherUserCannotChangeASharedView(): void
    {
        $created = $this->store->create('Autumn campaign', shared: true, state: self::OFFLINE_PAGES, userId: $this->annaId, mayShare: true);

        try {
            $this->store->update($created['id'], $this->benId, name: 'Mine now', shared: false, state: self::ALL_ITEMS);
            static::fail('The view was changed by a user who did not create it.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_NOT_OWNED, $exception->getErrorCode());
        }

        static::assertSame([$created], $this->store->list($this->annaId));
    }

    #[Group('spec:ES-OVERVIEW-019')]
    #[TestDox('does not let another user delete a shared view')]
    public function testAnotherUserCannotDeleteASharedView(): void
    {
        $created = $this->store->create('Autumn campaign', shared: true, state: self::OFFLINE_PAGES, userId: $this->annaId, mayShare: true);

        try {
            $this->store->delete($created['id'], $this->benId);
            static::fail('The view was deleted by a user who did not create it.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_NOT_OWNED, $exception->getErrorCode());
        }

        static::assertSame([$created], $this->store->list($this->annaId));
    }

    #[TestDox('does not let a caller that is no user change or delete a shared view')]
    public function testACallerWithoutAUserCannotChangeASharedView(): void
    {
        $created = $this->store->create('Autumn campaign', shared: true, state: self::OFFLINE_PAGES, userId: $this->annaId, mayShare: true);

        try {
            $this->store->delete($created['id'], null);
            static::fail('The view was deleted by a caller that is no user.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_NOT_OWNED, $exception->getErrorCode());
        }

        $this->expectExceptionObject(ContentSystemException::layoutOverviewViewNotOwned($created['id']));

        $this->store->update($created['id'], null, name: 'Mine now', shared: null, state: null);
    }

    #[TestDox('does not find the personal view of another user for a change')]
    public function testThePersonalViewOfAnotherUserIsNotFoundForAChange(): void
    {
        $created = $this->store->create('Offline pages', shared: false, state: self::OFFLINE_PAGES, userId: $this->annaId);

        try {
            $this->store->update($created['id'], $this->benId, name: 'Mine now', shared: true, state: null);
            static::fail('The personal view of another user was changed.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_NOT_FOUND, $exception->getErrorCode());
        }

        try {
            $this->store->delete($created['id'], $this->benId);
            static::fail('The personal view of another user was deleted.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_NOT_FOUND, $exception->getErrorCode());
        }

        static::assertSame([$created], $this->store->list($this->annaId));
    }

    #[Group('spec:ES-OVERVIEW-019')]
    #[TestDox('lets the user who created a view delete it')]
    public function testTheCreatorDeletesAView(): void
    {
        $created = $this->store->create('Autumn campaign', shared: true, state: self::OFFLINE_PAGES, userId: $this->annaId, mayShare: true);

        $this->store->delete($created['id'], $this->annaId);

        static::assertSame([], $this->store->list($this->annaId));
        static::assertSame([], $this->store->list($this->benId));
    }

    #[TestDox('does not find a view that does not exist')]
    public function testAViewThatDoesNotExistIsNotFound(): void
    {
        $viewId = Uuid::randomHex();

        $this->expectExceptionObject(ContentSystemException::layoutOverviewViewNotFound($viewId));

        $this->store->delete($viewId, $this->annaId);
    }

    #[TestDox('saves at most the limit of views for a user, personal and shared ones together, and again after a delete')]
    public function testAUserSavesAtMostTheLimitOfViews(): void
    {
        $this->insertViews($this->annaId, LayoutOverviewViewStore::MAX_VIEWS_PER_USER - 2);
        $this->store->create('Autumn campaign', shared: true, state: self::OFFLINE_PAGES, userId: $this->annaId, mayShare: true);
        $last = $this->store->create('Offline pages', shared: false, state: self::OFFLINE_PAGES, userId: $this->annaId);

        try {
            $this->store->create('Winter campaign', shared: false, state: self::OFFLINE_PAGES, userId: $this->annaId);
            static::fail('The view above the limit was saved.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_OVERVIEW_VIEW_LIMIT_REACHED, $exception->getErrorCode());
        }

        static::assertCount(LayoutOverviewViewStore::MAX_VIEWS_PER_USER, $this->store->list($this->annaId));
        static::assertSame('Mountain pages', $this->store->create('Mountain pages', shared: false, state: self::ALL_ITEMS, userId: $this->benId)['name']);

        $this->store->delete($last['id'], $this->annaId);

        static::assertSame('Winter campaign', $this->store->create('Winter campaign', shared: false, state: self::OFFLINE_PAGES, userId: $this->annaId)['name']);
    }

    #[TestDox('deletes the views of a user with the user')]
    public function testViewsAreDeletedWithTheirUser(): void
    {
        $this->store->create('Autumn campaign', shared: true, state: self::OFFLINE_PAGES, userId: $this->annaId, mayShare: true);
        $this->store->create('Offline pages', shared: false, state: self::OFFLINE_PAGES, userId: $this->annaId);

        $this->connection->delete('user', ['id' => Uuid::fromHexToBytes($this->annaId)]);

        static::assertSame([], $this->store->list($this->benId));
        static::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `content_layout_overview_view`'));
    }

    private function insertViews(string $userId, int $count): void
    {
        for ($number = 1; $number <= $count; ++$number) {
            $this->connection->insert('content_layout_overview_view', [
                'id' => Uuid::randomBytes(),
                'name' => 'View ' . $number,
                'shared' => 0,
                'state' => json_encode(self::ALL_ITEMS, \JSON_THROW_ON_ERROR),
                'created_by_id' => Uuid::fromHexToBytes($userId),
                'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ]);
        }
    }
}
