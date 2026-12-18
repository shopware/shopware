<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Adapter\Entity\ContentLayoutAssignableIndex;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableWriteTransaction;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Changes which products or categories a template of the Layout overview of the Experience Studio is assigned to, all
 * or nothing in one transaction.
 *
 * The Overview assigns for all sales channels: it changes only the assignment rows without a sales channel. A product
 * or category assigned to a different template for all sales channels changes to this template. A row for a single
 * sales channel stays, so the product or category keeps its template in that sales channel. An id of a product or
 * category that does not exist, for example one that a different user deleted in the meantime, is skipped.
 *
 * The rows are written through the DAL, so the caches of the products and categories are invalidated.
 *
 * A template can be assigned to the entities of each assignment definition of the
 * {@see ContentLayoutAssignableIndex}, except a page: shoppers open a page through its landing pages.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview\LayoutAssignerTest
 */
#[Package('framework')]
readonly class LayoutAssigner
{
    public function __construct(
        private Connection $connection,
        private DefinitionInstanceRegistry $registry,
        private ContentLayoutAssignableIndex $assignableIndex,
    ) {
    }

    /**
     * @param list<string> $assignIds the products or categories that get the template for all sales channels
     * @param list<string> $unassignIds the products or categories whose assignment to the template for all sales
     *                                  channels ends
     */
    public function changeAssignments(string $layoutId, array $assignIds, array $unassignIds, Context $context): void
    {
        $rootSource = $this->connection->fetchOne(
            'SELECT `root_source` FROM `content_layout` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($layoutId)],
        );

        if ($rootSource === false) {
            throw ContentSystemException::contentLayoutNotFound($layoutId);
        }

        $definition = LayoutOverviewKind::tryFrom((string) $rootSource)?->isTemplate() === true
            ? $this->assignableIndex->getDefinition((string) $rootSource)
            : null;
        $idProperty = $definition?->getContentLayoutEntityIdField();
        $idField = $idProperty === null ? null : $definition?->getFields()->get($idProperty);

        if ($definition === null || $idProperty === null || !$idField instanceof StorageAware) {
            throw ContentSystemException::layoutNotAssignable($layoutId, (string) $rootSource);
        }

        $entityName = $definition->getEntityName();
        $idColumn = $idField->getStorageName();
        $targetTable = $definition->getContentLayoutEntityType();

        $this->checkAnyPrivilege($entityName, $assignIds !== [], $unassignIds !== [], $context);

        $repository = $this->registry->getRepository($entityName);

        // The decision between create, update and delete is made on locked rows: a second request for the same
        // products or categories waits for the commit and then reads the rows this one wrote.
        RetryableWriteTransaction::retryable($this->connection, function () use ($repository, $layoutId, $entityName, $idColumn, $idProperty, $targetTable, $assignIds, $unassignIds, $context): void {
            $assignIds = $this->lockExisting($targetTable, $assignIds, $unassignIds);
            $rows = $this->fetchRowsForAllSalesChannels($entityName, $idColumn, [...$assignIds, ...$unassignIds]);

            $creates = [];
            $updates = [];
            foreach ($assignIds as $id) {
                $current = $rows[$id] ?? [];

                if (\in_array($layoutId, $current, true)) {
                    continue;
                }

                if ($current === []) {
                    $creates[] = ['id' => Uuid::randomHex(), $idProperty => $id, 'salesChannelId' => null, 'contentLayoutId' => $layoutId];

                    continue;
                }

                $updates[] = ['id' => (string) array_key_first($current), 'contentLayoutId' => $layoutId];
            }

            $deletes = [];
            foreach ($unassignIds as $id) {
                foreach ($rows[$id] ?? [] as $rowId => $rowLayoutId) {
                    if ($rowLayoutId === $layoutId) {
                        $deletes[] = ['id' => $rowId];
                    }
                }
            }

            $this->checkPrivileges($entityName, $creates !== [], $updates !== [], $deletes !== [], $context);

            if ($deletes !== []) {
                $repository->delete($deletes, $context);
            }

            if ($creates !== []) {
                $repository->create($creates, $context);
            }

            if ($updates !== []) {
                $repository->update($updates, $context);
            }
        });
    }

    /**
     * Locks the products or categories of both lists, in the live version of a versioned entity, so no other request
     * changes their assignment before this transaction ends.
     *
     * @param list<string> $assignIds
     * @param list<string> $unassignIds
     *
     * @return list<string> the ids of `$assignIds` that exist in the live version, in the given order
     */
    private function lockExisting(string $table, array $assignIds, array $unassignIds): array
    {
        $ids = array_values(array_unique([...$assignIds, ...$unassignIds]));

        if ($ids === []) {
            return [];
        }

        $isVersionAware = $this->registry->getByEntityName($table)->isVersionAware();
        $existing = $this->connection->fetchFirstColumn(
            \sprintf(
                'SELECT LOWER(HEX(`id`)) FROM `%s` WHERE `id` IN (:ids)%s ORDER BY `id` FOR UPDATE',
                $table,
                $isVersionAware ? ' AND `version_id` = :version' : '',
            ),
            ['ids' => Uuid::fromHexToBytesList($ids), ...($isVersionAware ? ['version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)] : [])],
            ['ids' => ArrayParameterType::BINARY],
        );

        return array_values(array_intersect($assignIds, $existing));
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, array<string, string>> the layout id of each row for all sales channels, keyed by the
     *                                              assigned id and then by the row id
     */
    private function fetchRowsForAllSalesChannels(string $entityName, string $idColumn, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $result = $this->connection->fetchAllAssociative(
            \sprintf(
                'SELECT LOWER(HEX(`id`)) AS `id`, LOWER(HEX(`%1$s`)) AS `assigned_id`, LOWER(HEX(`content_layout_id`)) AS `layout_id`
                FROM `%2$s` WHERE `%1$s` IN (:ids) AND `sales_channel_id` IS NULL',
                $idColumn,
                $entityName,
            ),
            ['ids' => Uuid::fromHexToBytesList(array_values(array_unique($ids)))],
            ['ids' => ArrayParameterType::BINARY],
        );

        $rows = [];
        foreach ($result as $row) {
            $rows[(string) $row['assigned_id']][(string) $row['id']] = (string) $row['layout_id'];
        }

        return $rows;
    }

    /**
     * Rejects a caller who has none of the privileges the change can need, before {@see lockExisting()} locks a
     * product or category: an id to assign needs `create` or `update` of the assignment entity, an id to unassign needs
     * `delete`. Which of them the change needs is known only on the locked rows, so {@see checkPrivileges()} checks it
     * there; this check keeps a caller who can change no assignment, such as a user who can only view the Overview,
     * from holding the locks of live products or categories until that check rejects it.
     */
    private function checkAnyPrivilege(string $entityName, bool $assigns, bool $unassigns, Context $context): void
    {
        $candidates = [
            ...($assigns ? [$entityName . ':create', $entityName . ':update'] : []),
            ...($unassigns ? [$entityName . ':delete'] : []),
        ];

        if ($candidates !== [] && array_filter($candidates, static fn (string $privilege): bool => $context->isAllowed($privilege)) === []) {
            throw ContentSystemException::missingPrivileges($candidates);
        }
    }

    /**
     * The DAL checks the same privileges, but only one write at a time, after the first rows are written.
     */
    private function checkPrivileges(string $entityName, bool $creates, bool $updates, bool $deletes, Context $context): void
    {
        $required = array_keys(array_filter([
            $entityName . ':create' => $creates,
            $entityName . ':update' => $updates,
            $entityName . ':delete' => $deletes,
        ]));
        $missing = array_values(array_filter($required, static fn (string $privilege): bool => !$context->isAllowed($privilege)));

        if ($missing !== []) {
            throw ContentSystemException::missingPrivileges($missing);
        }
    }
}
