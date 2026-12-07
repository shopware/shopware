<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Revision;

use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\ContentSystem\ContentSection;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutDefinition;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutAdmission;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutRowLock;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationInterface;

/**
 * Drafts of a content layout are named pointers into its revision graph. A draft edit appends a revision to a
 * draft; publishing it, a live mutation and {@see write()} write the `layout` column through the DAL, which runs the
 * full write gate including resolvability, and move the live pointer onto the written tree. Every write of an
 * existing layout runs under the {@see LayoutRowLock} and first reconciles the live pointer with the `layout` column,
 * see {@see reconcile()}; concurrent writers of one layout therefore serialize and the stale one fails its
 * `expectedHeadRevisionId` check. A row of {@see write()} that creates a layout takes no row lock, because no row
 * exists yet.
 * Reading drafts and the published history take neither, since reconciling never changes a draft or a stored tree,
 * so a reader never waits for a writer. Every write of an existing layout but opening a draft compacts the history, see
 * {@see RevisionGraph::compaction()}. The rules: `docs/principles/revision-graph.md`.
 *
 * @internal
 *
 * @final
 */
#[Package('framework')]
readonly class LayoutRevisionService
{
    /**
     * The only scope that writes the `layout` column besides the system scope; it keeps the caller's ACL checks.
     */
    public const WRITE_SCOPE = 'content-system-layout-write';

    private const DEFAULT_DRAFT_NAME = 'Draft';

    private const PUBLISHED_REVISIONS_KEPT = 20;

    /**
     * @param EntityRepository<ContentLayoutCollection> $contentLayoutRepository
     */
    public function __construct(
        private LayoutRowLock $rowLock,
        private LayoutRevisionStore $store,
        private LayoutAdmission $admission,
        private StoredTreeCodec $treeCodec,
        private EntityRepository $contentLayoutRepository,
        private ClockInterface $clock,
        private CacheInvalidator $cacheInvalidator,
    ) {
    }

    /**
     * @return list<LayoutDraft>
     */
    public function listDrafts(string $layoutId): array
    {
        if (!$this->store->layoutExists($layoutId)) {
            throw ContentSystemException::contentLayoutNotFound($layoutId);
        }

        return $this->store->drafts($layoutId);
    }

    /**
     * @return array{draft: LayoutDraft, layout: list<StoredElement>}
     */
    public function getDraft(string $layoutId, string $draftId): array
    {
        $draft = $this->store->draftWithHead($layoutId, $draftId);

        if ($draft !== null) {
            return $draft;
        }

        if (!$this->store->layoutExists($layoutId)) {
            throw ContentSystemException::contentLayoutNotFound($layoutId);
        }

        throw ContentSystemException::contentLayoutDraftNotFound($layoutId, $draftId);
    }

    /**
     * The revisions a draft can be opened from to roll back, see {@see LayoutRevisionStore::publishedRevisions()},
     * with `live` naming the revision the `layout` column holds, see {@see liveRevisionId()}. A system-scope write
     * appears only after the next write through this service adopts it, and until then no entry is live.
     *
     * @return list<array{revision: LayoutRevision, live: bool}>
     */
    public function publishedRevisions(string $layoutId): array
    {
        $live = $this->liveRevisionId($layoutId);

        return array_map(
            static fn (LayoutRevision $revision): array => ['revision' => $revision, 'live' => $revision->id === $live],
            $this->store->publishedRevisions($layoutId),
        );
    }

    /**
     * The id of the revision the `layout` column holds, without taking the lock: the live pointer, or for a column
     * a system-scope write changed, the id {@see reconcile()} adopts it under. It is the `expectedHeadRevisionId` a
     * {@see write()} of the layout expects.
     */
    public function liveRevisionId(string $layoutId): string
    {
        $publication = $this->store->publication($layoutId) ?? throw ContentSystemException::contentLayoutNotFound($layoutId);

        return $this->publishedRevisionId($layoutId, $publication);
    }

    /**
     * {@see liveRevisionId()} of each layout in one read, keyed by layout id; an id no layout has is missing.
     *
     * @param list<string> $layoutIds
     *
     * @return array<string, string>
     */
    public function liveRevisionIds(array $layoutIds): array
    {
        $liveRevisionIds = [];

        foreach ($this->store->publications($layoutIds) as $layoutId => $publication) {
            $liveRevisionIds[$layoutId] = $this->publishedRevisionId($layoutId, $publication);
        }

        return $liveRevisionIds;
    }

    /**
     * Writes the `layout` column of each row as its new live revision, a child of the live revision the row names
     * in `expectedHeadRevisionId`; a row naming `null` creates the layout from `fields`. Every existing layout
     * is locked before anything is read, a creating row takes no row lock, and all rows commit together, so one
     * stale token, one missing layout or one tree the write gate refuses writes nothing. The pointer of a DAL
     * constraint violation names the row it rejects.
     *
     * @param list<array{id: string, expectedHeadRevisionId: string|null, layout: StoredTree, fields: array<string, mixed>}> $rows
     *
     * @return array<string, string> the new live revision id, keyed by layout id
     */
    public function write(array $rows, Context $context): array
    {
        $written = $this->rowLock->runAll(array_column($rows, 'id'), function (array $existing) use ($rows, $context): array {
            $written = [];

            foreach ($rows as $index => $row) {
                try {
                    $written[$row['id']] = isset($existing[$row['id']])
                        ? $this->replaceLive($row['id'], $row['expectedHeadRevisionId'], $row['layout']->roots, $row['fields'], $context)
                        : $this->create($row['id'], $row['expectedHeadRevisionId'], $row['layout']->roots, $row['fields'], $context);
                } catch (WriteException $exception) {
                    throw $this->pointedAtRow($exception, $index);
                }
            }

            return $written;
        });

        $this->invalidate(array_keys($written));

        return $written;
    }

    /**
     * Writes the tree `$derive` makes from the live tree as the new live revision, like {@see write()}. The live
     * revision is checked before `$derive` runs. `$systemScope` writes without the caller's ACL checks, for an
     * operation that checked its own privilege. Answers the tree the column now holds, after the write boundary.
     *
     * @param \Closure(list<StoredElement>): StoredTree $derive
     *
     * @return array{revisionId: string, layout: list<StoredElement>}
     */
    public function edit(string $layoutId, string $expectedHeadRevisionId, \Closure $derive, bool $systemScope, Context $context): array
    {
        $edited = $this->locked($layoutId, function (string $live) use ($layoutId, $expectedHeadRevisionId, $derive, $systemScope, $context): array {
            if ($expectedHeadRevisionId !== $live) {
                throw ContentSystemException::layoutVersionConflict($layoutId);
            }

            $tree = $derive($this->tree($layoutId, $live))->roots;
            $written = $this->writeLive($layoutId, $live, $live, $tree, [], $systemScope ? Context::SYSTEM_SCOPE : self::WRITE_SCOPE, $context, parentHoldsTree: false, publication: false, forward: true);

            return ['revisionId' => $written, 'layout' => $this->tree($layoutId, $written)];
        });

        $this->invalidate([$layoutId]);

        return $edited;
    }

    public function createDraft(string $layoutId, Context $context, ?string $name = null, ?string $fromRevisionId = null): LayoutDraft
    {
        return $this->locked($layoutId, function (string $live) use ($layoutId, $context, $name, $fromRevisionId): LayoutDraft {
            $base = $fromRevisionId ?? $live;

            if ($this->store->graph($layoutId, $live)->revision($base) === null) {
                throw ContentSystemException::contentLayoutRevisionNotFound($layoutId, $base);
            }

            $now = $this->now();
            $draft = new LayoutDraft(Uuid::randomHex(), $name ?? self::DEFAULT_DRAFT_NAME, $base, $base, $live, $this->store->liveEpoch($layoutId), $now, $this->userId($context), $now);

            $this->store->saveDraft($layoutId, $draft);

            return $draft;
        });
    }

    /**
     * Appends the tree `$derive` makes from the draft head, admitted like a layout write without its resolvability
     * step. The head is checked before `$derive` runs, so a derivation never works on a head its caller has not seen.
     *
     * @param \Closure(list<StoredElement>): StoredTree $derive
     *
     * @return array{revision: LayoutRevision, draft: LayoutDraft, layout: list<StoredElement>}
     */
    public function appendRevision(string $layoutId, string $draftId, string $expectedHeadRevisionId, \Closure $derive, Context $context): array
    {
        return $this->locked($layoutId, function (string $live) use ($layoutId, $draftId, $expectedHeadRevisionId, $derive, $context): array {
            $appended = $this->append($layoutId, $draftId, $expectedHeadRevisionId, fn (array $head): array => $this->admit($derive($head)), $context);
            $this->compact($layoutId, $live);

            return $appended;
        });
    }

    /**
     * Publishes the head the caller last saw and removes the draft. Publishing never replaces a live state its
     * caller has not seen: if the live revision changed since the draft was opened, it may only have moved forward,
     * and the draft must contain it. Ancestry cannot see a rollback, which moves live back to a revision newer drafts
     * contain, so a draft opened before any rollback conflicts, see {@see LayoutRevisionStore::recordLive()}. The DAL
     * update and the pointer move share one transaction, so a tree the write gate refuses leaves the draft and the
     * live pointer where they were.
     */
    public function publish(string $layoutId, string $draftId, string $expectedHeadRevisionId, Context $context): void
    {
        $this->locked($layoutId, function (string $live) use ($layoutId, $draftId, $expectedHeadRevisionId, $context): void {
            $draft = $this->draft($layoutId, $draftId);

            if ($draft->head !== $expectedHeadRevisionId) {
                throw ContentSystemException::layoutVersionConflict($layoutId);
            }

            $graph = $this->store->graph($layoutId, $live);

            if ($draft->liveEpochAtOpen !== $this->store->liveEpoch($layoutId)
                || ($draft->liveAtOpen !== $live && !$this->movedForwardInto($graph, $live, $draft))) {
                throw ContentSystemException::layoutPublishConflict($layoutId, $draftId, $live);
            }

            $this->store->deleteDraft($layoutId, $draftId);
            $this->writeLive($layoutId, $live, $draft->head, $this->tree($layoutId, $draft->head), [], self::WRITE_SCOPE, $context, parentHoldsTree: true, publication: true, forward: $graph->isAncestorOrSelf($live, $draft->head));
        });

        $this->invalidate([$layoutId]);
    }

    /**
     * Discards the draft only at the head the caller last saw, so a discard never deletes an edit its caller has not
     * seen.
     */
    public function discardDraft(string $layoutId, string $draftId, string $expectedHeadRevisionId): void
    {
        $this->locked($layoutId, function (string $live) use ($layoutId, $draftId, $expectedHeadRevisionId): void {
            if ($this->draft($layoutId, $draftId)->head !== $expectedHeadRevisionId) {
                throw ContentSystemException::layoutVersionConflict($layoutId);
            }

            $this->store->deleteDraft($layoutId, $draftId);
            $this->compact($layoutId, $live);
        });
    }

    /**
     * Writes `$tree` to the `layout` column and makes the revision it stores live. The pointer moves before the DAL
     * write, onto the revision that write will store, since a deadlock on the unique live index is retried only until
     * that write has run its callbacks.
     *
     * @param list<StoredElement> $tree
     * @param array<string, mixed> $fields
     */
    private function writeLive(string $layoutId, string $live, string $parentId, array $tree, array $fields, string $scope, Context $context, bool $parentHoldsTree, bool $publication, bool $forward): string
    {
        $predicted = $this->storePredictedRevision($layoutId, $parentId, $parentHoldsTree, $tree, $context) ?? $live;

        if ($predicted !== $live) {
            $this->store->moveLivePointer($layoutId, $predicted, $live);
        }

        $context->scope($scope, fn (Context $scoped): EntityWrittenContainerEvent => $this->contentLayoutRepository->update(
            [[...$fields, 'id' => $layoutId, ContentLayoutDefinition::LAYOUT_FIELD => $tree]],
            $scoped,
        ));

        $written = $this->writtenRevision($layoutId, $predicted, $context);

        if ($written !== $predicted) {
            $this->store->moveLivePointer($layoutId, $written, $predicted);
        }

        $this->store->recordLive($layoutId, $written, $this->now(), $this->userId($context), $publication, $forward);
        $this->compact($layoutId, $written);

        return $written;
    }

    /**
     * Stores the revision the DAL write of `$tree` will store, a child of `$parentId`, unless `$parentId` already
     * holds that tree, and answers its id. The write runs the write boundary again, and its output depends on the
     * registries at write time: a type default added since a draft was edited lands in the column but not in the head.
     * Marking the head live would leave the column looking like a system-scope write, which the next write adopts and
     * every other open draft then conflicts with. A tree the boundary rejects has no prediction, `$parentId` when it
     * holds the tree and `null` otherwise, and is left to the DAL write, which rejects it as a layout write.
     *
     * @param list<StoredElement> $tree
     */
    private function storePredictedRevision(string $layoutId, string $parentId, bool $parentHoldsTree, array $tree, Context $context): ?string
    {
        try {
            $written = $this->admission->normalize(new StoredTree($tree), ContentLayoutDefinition::LAYOUT_FIELD, null, '')->roots;
        } catch (WriteConstraintViolationException) {
            return $parentHoldsTree ? $parentId : null;
        }

        if ($parentHoldsTree && $this->treeCodec->encodeToJson(new StoredTree($written)) === $this->treeCodec->encodeToJson(new StoredTree($tree))) {
            return $parentId;
        }

        $revision = new LayoutRevision(Uuid::randomHex(), $parentId, $this->now(), $this->userId($context));
        $this->store->insertRevision($layoutId, $revision, $written);

        return $revision->id;
    }

    /**
     * @param list<StoredElement> $tree
     * @param array<string, mixed> $fields
     */
    private function replaceLive(string $layoutId, ?string $expectedHeadRevisionId, array $tree, array $fields, Context $context): string
    {
        $live = $this->reconcile($layoutId);

        if ($expectedHeadRevisionId !== $live) {
            throw ContentSystemException::layoutVersionConflict($layoutId);
        }

        return $this->writeLive($layoutId, $live, $live, $tree, $fields, self::WRITE_SCOPE, $context, parentHoldsTree: false, publication: false, forward: true);
    }

    /**
     * @param list<StoredElement> $tree
     * @param array<string, mixed> $fields
     */
    private function create(string $layoutId, ?string $expectedHeadRevisionId, array $tree, array $fields, Context $context): string
    {
        if ($expectedHeadRevisionId !== null) {
            throw ContentSystemException::contentLayoutNotFound($layoutId);
        }

        $context->scope(self::WRITE_SCOPE, fn (Context $scoped): EntityWrittenContainerEvent => $this->contentLayoutRepository->create(
            [[...$fields, 'id' => $layoutId, ContentLayoutDefinition::LAYOUT_FIELD => $tree]],
            $scoped,
        ));

        $publication = $this->store->publication($layoutId) ?? throw ContentSystemException::contentLayoutNotFound($layoutId);

        return $this->adoptColumn($layoutId, $publication['checksum'], null, $this->now(), $this->userId($context));
    }

    /**
     * Adopts the column when it still differs from the predicted revision; the pointer then moves after the DAL
     * write, where a deadlock is no longer retried.
     */
    private function writtenRevision(string $layoutId, string $head, Context $context): string
    {
        $checksum = $this->store->divergentLayoutChecksum($layoutId, $head);

        if ($checksum === null) {
            return $head;
        }

        $revisionId = $this->columnRevisionId($layoutId, $checksum);
        $this->store->adoptLayoutColumn($layoutId, $revisionId, $head, $this->now(), $this->userId($context));

        return $revisionId;
    }

    /**
     * @param array{revisionId: string|null, current: bool, writtenAt: \DateTimeImmutable, checksum: string} $publication
     */
    private function publishedRevisionId(string $layoutId, array $publication): string
    {
        if ($publication['revisionId'] !== null && $publication['current']) {
            return $publication['revisionId'];
        }

        return $this->columnRevisionId($layoutId, $publication['checksum']);
    }

    private function columnRevisionId(string $layoutId, string $checksum): string
    {
        return Uuid::fromStringToHex('content-layout-revision:' . $layoutId . ':' . $checksum);
    }

    /**
     * Each row is a DAL write of its own, so every rejection the DAL raises belongs to that row: it points at `/0`,
     * or, like an immutable field change, carries no write path and a property path without a leading slash. This
     * moves the pointers of the rejection onto the row `$index` of the request. Only a
     * {@see WriteConstraintViolationException} carries a pointer; a row's fields are its name, version and root
     * source, which raise no other path-carrying write exception.
     */
    private function pointedAtRow(WriteException $exception, int $index): WriteException
    {
        $pointed = new WriteException();

        foreach ($exception->getExceptions() as $inner) {
            $pointed->add($inner instanceof WriteConstraintViolationException ? $this->withRowPath($inner, $index) : $inner);
        }

        return $pointed;
    }

    private function withRowPath(WriteConstraintViolationException $exception, int $index): WriteConstraintViolationException
    {
        $violations = $exception->getViolations();

        foreach ($violations as $offset => $violation) {
            $violations->set($offset, $this->withLeadingSlash($violation));
        }

        $exception->setPath($this->rowPath($exception->getPath(), $index));

        return $exception;
    }

    private function withLeadingSlash(ConstraintViolationInterface $violation): ConstraintViolationInterface
    {
        $propertyPath = $violation->getPropertyPath();

        if ($propertyPath === '' || str_starts_with($propertyPath, '/')) {
            return $violation;
        }

        return new ConstraintViolation(
            $violation->getMessage(),
            $violation->getMessageTemplate(),
            $violation->getParameters(),
            $violation->getRoot(),
            '/' . $propertyPath,
            $violation->getInvalidValue(),
            $violation->getPlural(),
            $violation->getCode(),
            $violation->getConstraint(),
            $violation->getCause(),
        );
    }

    private function rowPath(string $path, int $index): string
    {
        if ($path === '') {
            return '/' . $index;
        }

        if ($path !== '/0' && !str_starts_with($path, '/0/')) {
            return $path;
        }

        return '/' . $index . substr($path, 2);
    }

    private function compact(string $layoutId, string $live): void
    {
        $compaction = $this->store->graph($layoutId, $live)->compaction(self::PUBLISHED_REVISIONS_KEPT);

        $this->store->reparent($layoutId, $compaction['reparent']);
        $this->store->deleteRevisions($layoutId, $compaction['delete']);
    }

    private function movedForwardInto(RevisionGraph $graph, string $live, LayoutDraft $draft): bool
    {
        return $graph->isAncestorOrSelf($draft->liveAtOpen, $live) && $graph->isAncestorOrSelf($live, $draft->head);
    }

    /**
     * @param \Closure(list<StoredElement>): list<StoredElement> $admitted
     *
     * @return array{revision: LayoutRevision, draft: LayoutDraft, layout: list<StoredElement>}
     */
    private function append(string $layoutId, string $draftId, string $expectedHeadRevisionId, \Closure $admitted, Context $context): array
    {
        $draft = $this->draft($layoutId, $draftId);

        if ($draft->head !== $expectedHeadRevisionId) {
            throw ContentSystemException::layoutVersionConflict($layoutId);
        }

        $tree = $admitted($this->tree($layoutId, $draft->head));

        $now = $this->now();
        $revision = new LayoutRevision(Uuid::randomHex(), $draft->head, $now, $this->userId($context));
        $draft = $draft->withHead($revision->id, $now);

        $this->store->insertRevision($layoutId, $revision, $tree);
        $this->store->saveDraft($layoutId, $draft);

        return ['revision' => $revision, 'draft' => $draft, 'layout' => $tree];
    }

    /**
     * @return list<StoredElement>
     */
    private function admit(StoredTree $tree): array
    {
        $field = $this->contentLayoutRepository->getDefinition()->getField(ContentLayoutDefinition::LAYOUT_FIELD);
        \assert($field !== null);

        return $this->admission->admit($tree, ContentLayoutDefinition::LAYOUT_FIELD, $field->is(Required::class));
    }

    /**
     * @template T
     *
     * @param \Closure(string): T $operation receives the id of the live revision
     *
     * @return T
     */
    private function locked(string $layoutId, \Closure $operation): mixed
    {
        return $this->rowLock->run($layoutId, fn (): mixed => $operation($this->reconcile($layoutId)));
    }

    /**
     * The `layout` field is write-protected to this service's scope and the system scope, so a system-scope write
     * (a clone, a migration, an extension) or raw SQL still bypasses the revision graph. A column that no longer holds
     * the live revision's tree becomes the live revision, so a new draft starts from the live state and publishing a
     * draft opened before that write fails instead of reverting it.
     * The revision id is derived from the content, so the column's state is one revision however often it is read.
     * A first adoption dates from the row's last write; a later one from now, because a raw SQL write leaves
     * `updated_at` at the previous publish and would date the adopted state before the revision it replaced.
     */
    private function reconcile(string $layoutId): string
    {
        $publication = $this->store->publication($layoutId) ?? throw ContentSystemException::contentLayoutNotFound($layoutId);

        if ($publication['revisionId'] !== null && $publication['current']) {
            return $publication['revisionId'];
        }

        return $this->adoptColumn($layoutId, $publication['checksum'], $publication['revisionId'], $publication['revisionId'] === null ? $publication['writtenAt'] : $this->now(), null);
    }

    private function adoptColumn(string $layoutId, string $checksum, ?string $live, \DateTimeImmutable $createdAt, ?string $createdBy): string
    {
        $revisionId = $this->columnRevisionId($layoutId, $checksum);

        $this->store->adoptLayoutColumn($layoutId, $revisionId, $live, $createdAt, $createdBy);
        $this->store->moveLivePointer($layoutId, $revisionId, $live);
        $this->store->recordLive($layoutId, $revisionId, $createdAt, null, false, true);

        return $revisionId;
    }

    /**
     * The DAL write invalidated each layout's cache tag inside the lock transaction, so a storefront request before
     * the commit could cache the old tree again.
     *
     * @param list<string> $layoutIds
     */
    private function invalidate(array $layoutIds): void
    {
        $this->cacheInvalidator->invalidate(array_map(static fn (string $layoutId): string => ContentSection::MAIN->buildLayoutTag($layoutId), $layoutIds));
    }

    private function draft(string $layoutId, string $draftId): LayoutDraft
    {
        return $this->store->draft($layoutId, $draftId) ?? throw ContentSystemException::contentLayoutDraftNotFound($layoutId, $draftId);
    }

    /**
     * @return list<StoredElement>
     */
    private function tree(string $layoutId, string $revisionId): array
    {
        return $this->store->tree($layoutId, $revisionId) ?? throw ContentSystemException::contentLayoutRevisionNotFound($layoutId, $revisionId);
    }

    private function userId(Context $context): ?string
    {
        $source = $context->getSource();

        return $source instanceof AdminApiSource ? $source->getUserId() : null;
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
    }
}
