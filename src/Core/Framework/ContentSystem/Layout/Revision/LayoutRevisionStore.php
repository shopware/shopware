<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Revision;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Reads and writes the revision tables through the connection rather than the DAL: they are no entities, so no
 * layout read joins them and writing them fires no entity event and invalidates no cache. Every tree goes
 * through {@see StoredTreeCodec}, so a revision holds exactly the wire shape the `layout` column holds.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionStoreTest
 */
#[Package('framework')]
readonly class LayoutRevisionStore
{
    /**
     * The newest revision of the layout `layout`, as SQL for a query outside the store: a draft edit and a live edit
     * each store one, while publishing a draft moves the live pointer onto the draft head without storing one. A
     * layout that no write through the revision service touched yet has no revision and dates from its row. The
     * Layout overview filters and sorts all layouts by it in one query, which a call of the store per layout cannot.
     */
    public const LAST_EDITED_AT = 'COALESCE(
        (SELECT MAX(`revision`.`created_at`) FROM `content_layout_revision` `revision` WHERE `revision`.`content_layout_id` = `layout`.`id`),
        `layout`.`updated_at`,
        `layout`.`created_at`
    )';

    /**
     * Whether the layout `layout` has unpublished changes, as SQL for a query outside the store: a draft has changes
     * once its head left the revision it was opened from. A draft opened from the head of a different draft does not
     * count the changes of that draft, see the `status` in `Api/docs/layout-overview.md`. The Layout overview filters
     * and sorts by it, and the copy of a layout tells by it whether the original has unpublished changes.
     */
    public const HAS_UNPUBLISHED_CHANGES = 'EXISTS(
        SELECT 1 FROM `content_layout_draft` `draft`
        WHERE `draft`.`content_layout_id` = `layout`.`id` AND `draft`.`head_revision_id` <> `draft`.`base_revision_id`
    )';

    private const DRAFT_SELECT = <<<'SQL'
        SELECT LOWER(HEX(`draft`.`id`)) AS `id`, `draft`.`name`, LOWER(HEX(`draft`.`base_revision_id`)) AS `base`,
            LOWER(HEX(`draft`.`head_revision_id`)) AS `head`, LOWER(HEX(`draft`.`live_at_open_revision_id`)) AS `live_at_open`, `draft`.`live_epoch_at_open`,
            `draft`.`created_at`, LOWER(HEX(`draft`.`created_by_id`)) AS `created_by_id`, `draft`.`updated_at`
        SQL;

    private const REVISION_SELECT = <<<'SQL'
        SELECT LOWER(HEX(`id`)) AS `id`, LOWER(HEX(`parent_id`)) AS `parent_id`, LOWER(HEX(`created_by_id`)) AS `created_by_id`, `created_at`,
            `published_at`, LOWER(HEX(`published_by_id`)) AS `published_by_id`, `last_live_at`, `live_sequence`
        SQL;

    public function __construct(
        private Connection $connection,
        private StoredTreeCodec $treeCodec,
    ) {
    }

    /**
     * The live revision and whether the `layout` column still holds its tree; `null` when no layout has this id.
     * Revisions are encoded like the column, so the column holds the tree published to it byte for byte, and a
     * different checksum means a write that bypassed publishing. `writtenAt` is when the layout row was last
     * written, so the column's state dates from its last edit rather than from the layout's creation.
     *
     * @return array{revisionId: string|null, current: bool, writtenAt: \DateTimeImmutable, checksum: string}|null
     */
    public function publication(string $layoutId): ?array
    {
        return $this->publications([$layoutId])[strtolower($layoutId)] ?? null;
    }

    /**
     * {@see publication()} of each layout, keyed by its lower-case layout id; an id no layout has is missing.
     *
     * @param list<string> $layoutIds
     *
     * @return array<string, array{revisionId: string|null, current: bool, writtenAt: \DateTimeImmutable, checksum: string}>
     */
    public function publications(array $layoutIds): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT LOWER(HEX(`layout`.`id`)) AS `layout_id`,
                    LOWER(HEX(`live`.`id`)) AS `revision_id`,
                    SHA2(`live`.`layout`, 256) = SHA2(`layout`.`layout`, 256) AS `current`,
                    SHA2(`layout`.`layout`, 256) AS `checksum`,
                    COALESCE(`layout`.`updated_at`, `layout`.`created_at`) AS `written_at`
                FROM `content_layout` `layout`
                LEFT JOIN `content_layout_revision` `live` ON `live`.`live_content_layout_id` = `layout`.`id`
                WHERE `layout`.`id` IN (:ids)
                SQL,
            ['ids' => Uuid::fromHexToBytesList($layoutIds)],
            ['ids' => ArrayParameterType::BINARY],
        );

        $publications = [];

        foreach ($rows as $row) {
            $publications[(string) $row['layout_id']] = [
                'revisionId' => $row['revision_id'] !== null ? (string) $row['revision_id'] : null,
                'current' => (bool) $row['current'],
                'writtenAt' => $this->date((string) $row['written_at']),
                'checksum' => (string) $row['checksum'],
            ];
        }

        return $publications;
    }

    /**
     * The checksum of the `layout` column when it does not hold the tree of `$revisionId` byte for byte, `null`
     * when it does.
     */
    public function divergentLayoutChecksum(string $layoutId, string $revisionId): ?string
    {
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT SHA2(`layout`.`layout`, 256) AS `checksum`,
                    SHA2(`revision`.`layout`, 256) = SHA2(`layout`.`layout`, 256) AS `current`
                FROM `content_layout` `layout`
                INNER JOIN `content_layout_revision` `revision`
                    ON `revision`.`content_layout_id` = `layout`.`id` AND `revision`.`id` = :revisionId
                WHERE `layout`.`id` = :layoutId
                SQL,
            [
                'revisionId' => Uuid::fromHexToBytes($revisionId),
                'layoutId' => Uuid::fromHexToBytes($layoutId),
            ],
        );

        if ($row === false) {
            throw ContentSystemException::contentLayoutRevisionNotFound($layoutId, $revisionId);
        }

        return (bool) $row['current'] ? null : (string) $row['checksum'];
    }

    /**
     * Copies the current `layout` column into a revision. An id that already exists keeps its row: the id is
     * derived from the content, so it already holds this tree.
     */
    public function adoptLayoutColumn(string $layoutId, string $revisionId, ?string $parentId, \DateTimeImmutable $createdAt, ?string $createdBy): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO `content_layout_revision` (`id`, `content_layout_id`, `parent_id`, `layout`, `created_by_id`, `created_at`)
                SELECT :revisionId, `id`, :parentId, `layout`, :createdBy, :createdAt FROM `content_layout` WHERE `id` = :layoutId
                ON DUPLICATE KEY UPDATE `content_layout_revision`.`id` = `content_layout_revision`.`id`
                SQL,
            [
                'revisionId' => Uuid::fromHexToBytes($revisionId),
                'parentId' => $parentId !== null ? Uuid::fromHexToBytes($parentId) : null,
                'createdBy' => $createdBy !== null ? Uuid::fromHexToBytes($createdBy) : null,
                'createdAt' => $createdAt->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'layoutId' => Uuid::fromHexToBytes($layoutId),
            ],
        );
    }

    /**
     * @param list<StoredElement> $tree
     */
    public function insertRevision(string $layoutId, LayoutRevision $revision, array $tree): void
    {
        $this->connection->insert('content_layout_revision', [
            'id' => Uuid::fromHexToBytes($revision->id),
            'content_layout_id' => Uuid::fromHexToBytes($layoutId),
            'parent_id' => $revision->parent !== null ? Uuid::fromHexToBytes($revision->parent) : null,
            'layout' => $this->treeCodec->encodeToJson(new StoredTree($tree)),
            'created_by_id' => $revision->createdBy !== null ? Uuid::fromHexToBytes($revision->createdBy) : null,
            'created_at' => $revision->createdAt->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    /**
     * The only statements that touch the unique live index. Two layouts are not serialized by the row lock, so moves
     * of layouts adjacent in that index can deadlock; the clear addresses the previous live row by primary key and is
     * skipped when there is none, since a clear that matches nothing takes a gap lock every first move then shares.
     * A wrong `$previousRevisionId` leaves two live rows for the unique key to reject.
     */
    public function moveLivePointer(string $layoutId, string $revisionId, ?string $previousRevisionId): void
    {
        if ($previousRevisionId === $revisionId) {
            return;
        }

        if ($previousRevisionId !== null) {
            $this->connection->executeStatement(
                <<<'SQL'
                    UPDATE `content_layout_revision` SET `live_content_layout_id` = NULL
                    WHERE `id` = :revisionId AND `content_layout_id` = :layoutId
                    SQL,
                ['revisionId' => Uuid::fromHexToBytes($previousRevisionId), 'layoutId' => Uuid::fromHexToBytes($layoutId)],
            );
        }

        $this->connection->executeStatement(
            <<<'SQL'
                UPDATE `content_layout_revision` SET `live_content_layout_id` = `content_layout_id`
                WHERE `id` = :revisionId AND `content_layout_id` = :layoutId
                SQL,
            ['revisionId' => Uuid::fromHexToBytes($revisionId), 'layoutId' => Uuid::fromHexToBytes($layoutId)],
        );
    }

    /**
     * Records that `$revisionId` went live, after the live pointer moved onto it: `last_live_at` and `live_sequence`
     * move with every time, so a rollback renews a revision's place in the history, while `published_at` and
     * `published_by_id` keep the first draft publication. The live epoch counts the moves onto a revision that does
     * not descend from the previous live one, other than an adoption, which passes `$forward` as `true`, so a draft
     * can tell that a rollback happened since it was opened.
     */
    public function recordLive(string $layoutId, string $revisionId, \DateTimeImmutable $at, ?string $publishedBy, bool $publication, bool $forward): void
    {
        $previous = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT `live_sequence` AS `sequence`, `live_epoch` AS `epoch` FROM `content_layout_revision`
                WHERE `content_layout_id` = :layoutId AND `live_sequence` IS NOT NULL
                ORDER BY `live_sequence` DESC LIMIT 1
                SQL,
            ['layoutId' => Uuid::fromHexToBytes($layoutId)],
        ) ?: ['sequence' => 0, 'epoch' => 0];

        $this->connection->executeStatement(
            <<<'SQL'
                UPDATE `content_layout_revision`
                SET `published_by_id` = IF(:publication AND `published_at` IS NULL, :publishedBy, `published_by_id`),
                    `published_at` = IF(:publication, COALESCE(`published_at`, :at), `published_at`),
                    `last_live_at` = :at,
                    `live_sequence` = :sequence,
                    `live_epoch` = :epoch
                WHERE `id` = :revisionId AND `content_layout_id` = :layoutId
                SQL,
            [
                'publication' => (int) $publication,
                'at' => $at->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'publishedBy' => $publishedBy !== null ? Uuid::fromHexToBytes($publishedBy) : null,
                'sequence' => (int) $previous['sequence'] + 1,
                'epoch' => (int) $previous['epoch'] + ($forward ? 0 : 1),
                'revisionId' => Uuid::fromHexToBytes($revisionId),
                'layoutId' => Uuid::fromHexToBytes($layoutId),
            ],
        );
    }

    /**
     * The live epoch, see {@see recordLive()}; `0` before the first time a revision went live.
     */
    public function liveEpoch(string $layoutId): int
    {
        return (int) $this->connection->fetchOne(
            <<<'SQL'
                SELECT COALESCE(MAX(`live_epoch`), 0) FROM `content_layout_revision` WHERE `live_content_layout_id` = :layoutId
                SQL,
            ['layoutId' => Uuid::fromHexToBytes($layoutId)],
        );
    }

    public function graph(string $layoutId, string $live): RevisionGraph
    {
        $revisions = [];
        foreach ($this->connection->fetchAllAssociative(
            self::REVISION_SELECT . <<<'SQL'
                 FROM `content_layout_revision` WHERE `content_layout_id` = :layoutId
                SQL,
            ['layoutId' => Uuid::fromHexToBytes($layoutId)],
        ) as $row) {
            $revision = $this->hydrateRevision($row);
            $revisions[$revision->id] = $revision;
        }

        return new RevisionGraph($revisions, $this->drafts($layoutId), $live);
    }

    /**
     * The revisions that have been live, most recently live first.
     *
     * @return list<LayoutRevision>
     */
    public function publishedRevisions(string $layoutId): array
    {
        return array_map(
            $this->hydrateRevision(...),
            $this->connection->fetchAllAssociative(
                self::REVISION_SELECT . <<<'SQL'
                     FROM `content_layout_revision`
                    WHERE `content_layout_id` = :layoutId AND `last_live_at` IS NOT NULL
                    ORDER BY `live_sequence` DESC, `last_live_at` DESC, `id` DESC
                    SQL,
                ['layoutId' => Uuid::fromHexToBytes($layoutId)],
            ),
        );
    }

    /**
     * @return list<StoredElement>|null
     */
    public function tree(string $layoutId, string $revisionId): ?array
    {
        $layout = $this->connection->fetchOne(
            <<<'SQL'
                SELECT `layout` FROM `content_layout_revision` WHERE `id` = :revisionId AND `content_layout_id` = :layoutId
                SQL,
            ['revisionId' => Uuid::fromHexToBytes($revisionId), 'layoutId' => Uuid::fromHexToBytes($layoutId)],
        );

        if ($layout === false) {
            return null;
        }

        return $this->treeCodec->decodeJson((string) $layout)->roots;
    }

    public function layoutExists(string $layoutId): bool
    {
        return $this->connection->fetchOne(
            <<<'SQL'
                SELECT 1 FROM `content_layout` WHERE `id` = :id
                SQL,
            ['id' => Uuid::fromHexToBytes($layoutId)],
        ) !== false;
    }

    /**
     * @return list<LayoutDraft> most recently updated first
     */
    public function drafts(string $layoutId): array
    {
        return array_map($this->hydrateDraft(...), $this->connection->fetchAllAssociative(
            self::DRAFT_SELECT . <<<'SQL'
                 FROM `content_layout_draft` `draft`
                WHERE `draft`.`content_layout_id` = :layoutId
                ORDER BY `draft`.`updated_at` DESC
                SQL,
            ['layoutId' => Uuid::fromHexToBytes($layoutId)],
        ));
    }

    public function draft(string $layoutId, string $draftId): ?LayoutDraft
    {
        $row = $this->connection->fetchAssociative(
            self::DRAFT_SELECT . <<<'SQL'
                 FROM `content_layout_draft` `draft`
                WHERE `draft`.`id` = :draftId AND `draft`.`content_layout_id` = :layoutId
                SQL,
            ['draftId' => Uuid::fromHexToBytes($draftId), 'layoutId' => Uuid::fromHexToBytes($layoutId)],
        );

        return $row === false ? null : $this->hydrateDraft($row);
    }

    /**
     * The draft and the tree of its head in one statement, so a concurrent discard that prunes the head cannot
     * fall between reading the one and the other.
     *
     * @return array{draft: LayoutDraft, layout: list<StoredElement>}|null
     */
    public function draftWithHead(string $layoutId, string $draftId): ?array
    {
        $row = $this->connection->fetchAssociative(
            self::DRAFT_SELECT . <<<'SQL'
                , `head`.`layout` AS `head_layout`
                FROM `content_layout_draft` `draft`
                INNER JOIN `content_layout_revision` `head` ON `head`.`id` = `draft`.`head_revision_id`
                WHERE `draft`.`id` = :draftId AND `draft`.`content_layout_id` = :layoutId
                SQL,
            ['draftId' => Uuid::fromHexToBytes($draftId), 'layoutId' => Uuid::fromHexToBytes($layoutId)],
        );

        if ($row === false) {
            return null;
        }

        return [
            'draft' => $this->hydrateDraft($row),
            'layout' => $this->treeCodec->decodeJson((string) $row['head_layout'])->roots,
        ];
    }

    public function saveDraft(string $layoutId, LayoutDraft $draft): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO `content_layout_draft` (`id`, `content_layout_id`, `name`, `created_by_id`, `base_revision_id`, `head_revision_id`, `live_at_open_revision_id`, `live_epoch_at_open`, `created_at`, `updated_at`)
                VALUES (:id, :layoutId, :name, :createdBy, :base, :head, :liveAtOpen, :liveEpochAtOpen, :createdAt, :updatedAt)
                ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `head_revision_id` = VALUES(`head_revision_id`), `updated_at` = VALUES(`updated_at`)
                SQL,
            [
                'id' => Uuid::fromHexToBytes($draft->id),
                'layoutId' => Uuid::fromHexToBytes($layoutId),
                'name' => $draft->name,
                'createdBy' => $draft->createdBy !== null ? Uuid::fromHexToBytes($draft->createdBy) : null,
                'base' => Uuid::fromHexToBytes($draft->base),
                'head' => Uuid::fromHexToBytes($draft->head),
                'liveAtOpen' => Uuid::fromHexToBytes($draft->liveAtOpen),
                'liveEpochAtOpen' => $draft->liveEpochAtOpen,
                'createdAt' => $draft->createdAt->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'updatedAt' => $draft->updatedAt->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ],
        );
    }

    public function deleteDraft(string $layoutId, string $draftId): void
    {
        $this->connection->executeStatement(
            <<<'SQL'
                DELETE FROM `content_layout_draft` WHERE `id` = :draftId AND `content_layout_id` = :layoutId
                SQL,
            ['draftId' => Uuid::fromHexToBytes($draftId), 'layoutId' => Uuid::fromHexToBytes($layoutId)],
        );
    }

    /**
     * @param list<string> $revisionIds
     */
    public function deleteRevisions(string $layoutId, array $revisionIds): void
    {
        if ($revisionIds === []) {
            return;
        }

        $this->connection->executeStatement(
            <<<'SQL'
                DELETE FROM `content_layout_revision` WHERE `id` IN (:revisionIds) AND `content_layout_id` = :layoutId
                SQL,
            ['revisionIds' => Uuid::fromHexToBytesList($revisionIds), 'layoutId' => Uuid::fromHexToBytes($layoutId)],
            ['revisionIds' => ArrayParameterType::BINARY],
        );
    }

    /**
     * @param array<string, string|null> $parents the new parent, keyed by revision id
     */
    public function reparent(string $layoutId, array $parents): void
    {
        foreach ($parents as $revisionId => $parentId) {
            $this->connection->executeStatement(
                <<<'SQL'
                    UPDATE `content_layout_revision` SET `parent_id` = :parentId WHERE `id` = :revisionId AND `content_layout_id` = :layoutId
                    SQL,
                [
                    'parentId' => $parentId !== null ? Uuid::fromHexToBytes($parentId) : null,
                    'revisionId' => Uuid::fromHexToBytes((string) $revisionId),
                    'layoutId' => Uuid::fromHexToBytes($layoutId),
                ],
            );
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateRevision(array $row): LayoutRevision
    {
        return new LayoutRevision(
            (string) $row['id'],
            $row['parent_id'] !== null ? (string) $row['parent_id'] : null,
            $this->date((string) $row['created_at']),
            $row['created_by_id'] !== null ? (string) $row['created_by_id'] : null,
            $row['published_at'] !== null ? $this->date((string) $row['published_at']) : null,
            $row['published_by_id'] !== null ? (string) $row['published_by_id'] : null,
            $row['last_live_at'] !== null ? $this->date((string) $row['last_live_at']) : null,
            $row['live_sequence'] !== null ? (int) $row['live_sequence'] : null,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateDraft(array $row): LayoutDraft
    {
        return new LayoutDraft(
            (string) $row['id'],
            (string) $row['name'],
            (string) $row['base'],
            (string) $row['head'],
            (string) $row['live_at_open'],
            (int) $row['live_epoch_at_open'],
            $this->date((string) $row['created_at']),
            $row['created_by_id'] !== null ? (string) $row['created_by_id'] : null,
            $this->date((string) $row['updated_at']),
        );
    }

    private function date(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }
}
