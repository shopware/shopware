<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Shopware\Core\Content\Media\Event\UnusedMediaSearchEvent;
use Shopware\Core\Content\Media\Event\UnusedMediaSearchStartEvent;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\RepositoryIterator;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\IgnoreInUnusedMediaSearch;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\CountAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\CountResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @final
 */
#[Package('discovery')]
class UnusedMediaPurger
{
    private const VALID_ASSOCIATIONS = [
        ManyToManyAssociationField::class,
        OneToManyAssociationField::class,
        OneToOneAssociationField::class,
    ];

    /**
     * @internal
     *
     * @param EntityRepository<MediaCollection> $mediaRepo
     */
    public function __construct(
        private readonly EntityRepository $mediaRepo,
        private readonly Connection $connection,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @internal This method is used only by the media:delete-unused command and is subject to change
     *
     * @return \Generator<list<MediaEntity>>
     */
    public function getNotUsedMedia(?int $limit = 50, ?int $offset = null, ?int $gracePeriodDays = null, ?string $folderEntity = null): \Generator
    {
        $limit ??= 50;
        $gracePeriodDays ??= 0;

        $context = Context::createDefaultContext();

        $criteria = $this->createCandidateCriteria($folderEntity);
        $criteria->addSorting(new FieldSorting('media.createdAt', FieldSorting::ASCENDING));
        $criteria->setLimit($limit);

        // if we provided an offset, then just grab that batch based on the limit
        if ($offset !== null) {
            $criteria->setOffset($offset);

            $ids = $this->mediaRepo->searchIds($criteria, $context)->getIds();
            $ids = $this->filterOutUsedMedia($ids, $context);
            $ids = $this->filterOutNewMedia($ids, $gracePeriodDays, $context);
            $ids = $this->dispatchEvent($ids, $context);

            return yield $this->searchMedia($ids, $context);
        }

        // otherwise, we need to iterate over the entire result set in batches
        $iterator = new RepositoryIterator($this->mediaRepo, $context, $criteria);
        while (($ids = $iterator->fetchIds()) !== null) {
            /** @phpstan-ignore argument.type (we can't narrow down argument type to list<string> in while loop) */
            $ids = $this->filterOutUsedMedia($ids, $context);
            $ids = $this->filterOutNewMedia($ids, $gracePeriodDays, $context);
            $unusedIds = $this->dispatchEvent($ids, $context);

            if ($unusedIds === []) {
                continue;
            }

            yield $this->searchMedia($unusedIds, $context);
        }
    }

    public function deleteNotUsedMedia(
        ?int $limit = 50,
        ?int $offset = null,
        ?int $gracePeriodDays = null,
        ?string $folderEntity = null,
    ): int {
        $limit ??= 50;
        $gracePeriodDays ??= 0;

        $context = Context::createDefaultContext();

        $totalMedia = $this->getTotal(new Criteria(), $context);

        $candidateCriteria = $this->createCandidateCriteria($folderEntity);
        $totalCandidates = $folderEntity === null
            ? $totalMedia
            : $this->getTotal($candidateCriteria, $context);

        $this->eventDispatcher->dispatch(new UnusedMediaSearchStartEvent($totalMedia, $totalCandidates));

        $totalDeleted = 0;
        foreach ($this->getUnusedMediaIds($context, $limit, $offset, $candidateCriteria) as $idBatch) {
            $idBatch = $this->filterOutNewMedia($idBatch, $gracePeriodDays, $context);

            if ($idBatch !== []) {
                $this->mediaRepo->delete(
                    array_map(static fn ($id): array => ['id' => $id], $idBatch),
                    $context
                );

                $totalDeleted += \count($idBatch);
            }
        }

        return $totalDeleted;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<MediaEntity>
     */
    public function searchMedia(array $ids, Context $context): array
    {
        if ($ids === []) {
            return [];
        }

        $media = $this->mediaRepo->search(new Criteria($ids), $context)->getEntities()->getElements();

        return array_values($media);
    }

    private function getTotal(Criteria $criteria, Context $context): int
    {
        $criteria = clone $criteria;
        $criteria->addAggregation(new CountAggregation('media-count', 'id'));

        $aggregation = $this->mediaRepo->aggregate($criteria, $context)->get('media-count');

        return $aggregation instanceof CountResult ? $aggregation->getCount() : 0;
    }

    /**
     * @param list<string> $mediaIds
     *
     * @return list<string>
     */
    private function filterOutNewMedia(array $mediaIds, int $gracePeriodDays, Context $context): array
    {
        if ($gracePeriodDays === 0 || $mediaIds === []) {
            return $mediaIds;
        }

        $gracePeriodStart = $this->clock->now()
            ->sub(new \DateInterval(\sprintf('P%dD', $gracePeriodDays)))
            ->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        $criteria = new Criteria($mediaIds);
        // a media without a file has no upload date, so its creation date counts
        $criteria->addFilter(new OrFilter([
            new RangeFilter('uploadedAt', ['lt' => $gracePeriodStart]),
            new AndFilter([
                new EqualsFilter('uploadedAt', null),
                new RangeFilter('createdAt', ['lt' => $gracePeriodStart]),
            ]),
        ]));

        return $this->mediaRepo->searchIds($criteria, $context)->getIds();
    }

    /**
     * @return \Generator<int, list<string>>
     */
    private function getUnusedMediaIds(Context $context, int $limit, ?int $offset, Criteria $candidateCriteria): \Generator
    {
        $criteria = clone $candidateCriteria;
        $criteria->addSorting(new FieldSorting('id', FieldSorting::ASCENDING));
        $criteria->setLimit($limit);

        // if we provided an offset, then just grab that batch based on the limit
        if ($offset !== null) {
            $criteria->setOffset($offset);

            $ids = $this->mediaRepo->searchIds($criteria, $context)->getIds();

            return yield $this->dispatchEvent($this->filterOutUsedMedia($ids, $context), $context);
        }

        // Use last ID instead of offset for cursor-based pagination, which allows deletion of records between batches
        $lastId = null;
        while ($lastId !== false) {
            $iterationCriteria = clone $criteria;
            if ($lastId !== null) {
                $iterationCriteria->addFilter(new RangeFilter('id', ['gt' => Uuid::fromHexToBytes($lastId)]));
            }

            $ids = $this->mediaRepo->searchIds($iterationCriteria, $context)->getIds();
            if ($ids === []) {
                break;
            }

            $lastId = end($ids);
            $unusedIds = $this->dispatchEvent($this->filterOutUsedMedia($ids, $context), $context);

            yield $unusedIds;
        }
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function dispatchEvent(array $ids, Context $context): array
    {
        $event = new UnusedMediaSearchEvent(array_values($ids), $context);
        $this->eventDispatcher->dispatch($event);

        return $event->getUnusedIds();
    }

    /**
     * Here we attempt to exclude entity associations that are extending the behaviour of the media entity rather than
     * referencing media. For example, `MediaThumbnailDefinition` adds thumbnail support, whereas `ProductMediaDefinition`
     * adds support for images to products.
     */
    private function isInsideTopLevelDomain(string $domain, EntityDefinition $definition): bool
    {
        if ($definition->getParentDefinition() === null) {
            return false;
        }

        if ($definition->getParentDefinition()->getEntityName() === $domain) {
            return true;
        }

        return $this->isInsideTopLevelDomain($domain, $definition->getParentDefinition());
    }

    private function createCandidateCriteria(?string $folderEntity = null): Criteria
    {
        $criteria = new Criteria();

        if ($folderEntity === null) {
            return $criteria;
        }

        $rootMediaFolderId = $this->connection->fetchOne(
            <<<'SQL'
            SELECT HEX(media_folder.id) FROM media_default_folder
            INNER JOIN media_folder ON (media_default_folder.id = media_folder.default_folder_id)
            WHERE entity = :entity
            SQL,
            ['entity' => $folderEntity]
        );

        if (!$rootMediaFolderId) {
            throw MediaException::defaultMediaFolderWithEntityNotFound($folderEntity);
        }

        /** @var array<string, array{id: string, parent_id: string}> $folders */
        $folders = $this->connection->fetchAllAssociativeIndexed(
            'SELECT HEX(id), HEX(id) as id, HEX(parent_id) as parent_id, name FROM media_folder WHERE id != :id',
            ['id' => $rootMediaFolderId],
        );

        $ids = [$rootMediaFolderId, ...$this->getChildFolderIds($rootMediaFolderId, $folders)];

        $criteria->addFilter(new EqualsAnyFilter('media.mediaFolderId', $ids));

        return $criteria;
    }

    /**
     * @param list<string> $mediaIds
     *
     * @return list<string>
     */
    private function filterOutUsedMedia(array $mediaIds, Context $context): array
    {
        foreach ($this->getUsageFilters() as $filter) {
            if ($mediaIds === []) {
                break;
            }

            $criteria = new Criteria($mediaIds);
            $criteria->addFilter($filter);

            $mediaIds = $this->mediaRepo->searchIds($criteria, $context)->getIds();
        }

        return $mediaIds;
    }

    /**
     * @return \Generator<EqualsFilter>
     */
    private function getUsageFilters(): \Generator
    {
        foreach ($this->mediaRepo->getDefinition()->getFields() as $field) {
            if (!$field instanceof AssociationField) {
                continue;
            }

            if (!\in_array($field::class, self::VALID_ASSOCIATIONS, true)) {
                continue;
            }

            if ($field->is(IgnoreInUnusedMediaSearch::class)) {
                continue;
            }

            $definition = $field->getReferenceDefinition();

            if ($field instanceof ManyToManyAssociationField) {
                $definition = $field->getToManyReferenceDefinition();
            }

            if ($this->isInsideTopLevelDomain(MediaDefinition::ENTITY_NAME, $definition)) {
                continue;
            }

            $fkey = $definition->getFields()->getByStorageName($field->getReferenceField());

            if ($fkey === null) {
                continue;
            }

            yield new EqualsFilter(\sprintf('media.%s.%s', $field->getPropertyName(), $fkey->getPropertyName()), null);
        }
    }

    /**
     * @param array<string, array{id: string, parent_id: string}> $folders
     *
     * @return array<string>
     */
    private function getChildFolderIds(string $parentId, array $folders): array
    {
        $ids = [];

        foreach ($folders as $folder) {
            if ($folder['parent_id'] === $parentId) {
                $ids = [...$ids, $folder['id'], ...$this->getChildFolderIds($folder['id'], $folders)];
            }
        }

        return $ids;
    }
}
