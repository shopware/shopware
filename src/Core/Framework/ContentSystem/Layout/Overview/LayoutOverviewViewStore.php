<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableWriteTransaction;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Stores the saved views of the Layout overview of the Experience Studio. A saved view has a name and the state of
 * the Overview it restores: the filters, the sort order and the columns. It is personal, so only the user who created
 * it reads it, or shared, so every user reads it. Only the user who created a view changes or deletes it.
 *
 * Only a user who may share a view makes one shared, by a create or by an update; the caller decides who may, and
 * passes it as `$mayShare`. Every other user saves personal views. An update that keeps a shared view shared, or makes
 * it personal, needs no permission to share, so its owner still renames it, changes it and stops sharing it after they
 * lost that permission.
 *
 * The table is no entity on purpose: the generic entity routes know no owner, so they would list the personal views
 * of every user and let every user change them. Each statement that changes a view names the owner in its condition.
 *
 * The state is stored with the values the client sent. The store does not know the filters, sort fields and columns
 * of the Overview, so a new filter needs no change here. The keys of its objects can come back in a different order:
 * a JSON column of MySQL stores them in an order of its own.
 *
 * A user saves at most {@see self::MAX_VIEWS_PER_USER} views, personal and shared ones together. The list is not
 * paged, and it has the own views of the user and the shared views of all users, so the limit bounds only the own
 * part of it. The shared part grows with each user who may share, and only those users add to it.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewViewStoreTest
 *
 * @phpstan-type OverviewView array{id: string, name: string, shared: bool, isOwner: bool, state: array<string, mixed>, createdAt: string, updatedAt: string|null}
 */
#[Package('framework')]
readonly class LayoutOverviewViewStore
{
    public const MAX_VIEWS_PER_USER = 50;

    private const TABLE = 'content_layout_overview_view';

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The views the user reads: the own ones and the shared ones, by name. A caller that is no user reads only the
     * shared ones.
     *
     * @return list<OverviewView>
     */
    public function list(?string $userId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(`id`)) AS `id`, `name`, `shared`, `state`, LOWER(HEX(`created_by_id`)) AS `created_by_id`, `created_at`, `updated_at`
                FROM `' . self::TABLE . '`
                WHERE `shared` = 1 OR `created_by_id` = :userId
                ORDER BY `name`, `id`',
            ['userId' => $userId === null ? null : Uuid::fromHexToBytes($userId)],
        );

        return array_map(fn (array $row): array => $this->hydrate($row, $userId), $rows);
    }

    /**
     * @param array<string, mixed> $state
     * @param bool $mayShare the user may save a shared view
     *
     * @throws ContentSystemException when the view is shared and the user may not share it, or when the user saved
     *                                {@see self::MAX_VIEWS_PER_USER} views already
     *
     * @return OverviewView
     */
    public function create(string $name, bool $shared, array $state, string $userId, bool $mayShare = false): array
    {
        if ($shared && !$mayShare) {
            throw ContentSystemException::layoutOverviewViewShareNotAllowed();
        }

        $viewId = Uuid::randomHex();
        $userIdBytes = Uuid::fromHexToBytes($userId);

        RetryableWriteTransaction::retryable($this->connection, function () use ($viewId, $name, $shared, $state, $userIdBytes): void {
            // The lock on the user makes a second request of the same user wait, so both cannot save the last view.
            $this->connection->fetchOne('SELECT 1 FROM `user` WHERE `id` = :userId FOR UPDATE', ['userId' => $userIdBytes]);
            $count = (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM `' . self::TABLE . '` WHERE `created_by_id` = :userId',
                ['userId' => $userIdBytes],
            );

            if ($count >= self::MAX_VIEWS_PER_USER) {
                throw ContentSystemException::layoutOverviewViewLimitReached(self::MAX_VIEWS_PER_USER);
            }

            $this->connection->insert(self::TABLE, [
                'id' => Uuid::fromHexToBytes($viewId),
                'name' => $name,
                'shared' => (int) $shared,
                'state' => json_encode($state, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION),
                'created_by_id' => $userIdBytes,
                'created_at' => $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ]);
        });

        return $this->get($viewId, $userId);
    }

    /**
     * Changes what is not `null` of a view the user created.
     *
     * @param array<string, mixed>|null $state
     * @param bool $mayShare the user may make a personal view shared
     *
     * @throws ContentSystemException when the user did not create the view, or when the update makes a personal view
     *                                shared and the user may not share it
     *
     * @return OverviewView
     */
    public function update(string $viewId, ?string $userId, ?string $name, ?bool $shared, ?array $state, bool $mayShare = false): array
    {
        $owned = $this->get($viewId, $userId);

        if (!$owned['isOwner'] || $userId === null) {
            throw ContentSystemException::layoutOverviewViewNotOwned($viewId);
        }

        if ($shared === true && !$owned['shared'] && !$mayShare) {
            throw ContentSystemException::layoutOverviewViewShareNotAllowed();
        }

        $changes = array_filter([
            'name' => $name,
            'shared' => $shared === null ? null : (int) $shared,
            'state' => $state === null ? null : json_encode($state, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION),
        ], static fn (string|int|null $value): bool => $value !== null);

        if ($changes === []) {
            return $owned;
        }

        $this->connection->update(
            self::TABLE,
            [...$changes, 'updated_at' => $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT)],
            ['id' => Uuid::fromHexToBytes($viewId), 'created_by_id' => Uuid::fromHexToBytes($userId)],
        );

        return $this->get($viewId, $userId);
    }

    /**
     * @throws ContentSystemException when the user did not create the view
     */
    public function delete(string $viewId, ?string $userId): void
    {
        if (!$this->get($viewId, $userId)['isOwner'] || $userId === null) {
            throw ContentSystemException::layoutOverviewViewNotOwned($viewId);
        }

        $this->connection->delete(self::TABLE, ['id' => Uuid::fromHexToBytes($viewId), 'created_by_id' => Uuid::fromHexToBytes($userId)]);
    }

    /**
     * A view the user reads. The personal view of another user is not found, like a view that does not exist.
     *
     * @return OverviewView
     */
    private function get(string $viewId, ?string $userId): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT LOWER(HEX(`id`)) AS `id`, `name`, `shared`, `state`, LOWER(HEX(`created_by_id`)) AS `created_by_id`, `created_at`, `updated_at`
                FROM `' . self::TABLE . '`
                WHERE `id` = :id AND (`shared` = 1 OR `created_by_id` = :userId)',
            ['id' => Uuid::fromHexToBytes($viewId), 'userId' => $userId === null ? null : Uuid::fromHexToBytes($userId)],
        );

        if ($row === false) {
            throw ContentSystemException::layoutOverviewViewNotFound($viewId);
        }

        return $this->hydrate($row, $userId);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return OverviewView
     */
    private function hydrate(array $row, ?string $userId): array
    {
        /** @var array<string, mixed> $state */
        $state = json_decode((string) $row['state'], true, 512, \JSON_THROW_ON_ERROR);

        return [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'shared' => (bool) $row['shared'],
            'isOwner' => $userId !== null && $row['created_by_id'] === $userId,
            'state' => $state,
            'createdAt' => LayoutOverviewValues::formatDate((string) $row['created_at']),
            'updatedAt' => $row['updated_at'] === null ? null : LayoutOverviewValues::formatDate((string) $row['updated_at']),
        ];
    }
}
