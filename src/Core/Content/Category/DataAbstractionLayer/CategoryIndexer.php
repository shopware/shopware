<?php declare(strict_types=1);

namespace Shopware\Core\Content\Category\DataAbstractionLayer;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Category\Aggregate\CategoryTranslation\CategoryTranslationDefinition;
use Shopware\Core\Content\Category\CategoryCollection;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Category\Event\CategoryIndexerEvent;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexingMessage;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IterableQuery;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IteratorFactory;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\ChildCountUpdater;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexer;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexingMessage;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\TreeUpdater;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Package('discovery')]
class CategoryIndexer extends EntityIndexer
{
    final public const CHILD_COUNT_UPDATER = 'category.child-count';
    final public const TREE_UPDATER = 'category.tree';
    final public const BREADCRUMB_UPDATER = 'category.breadcrumb';
    private const UPDATE_IDS_CHUNK_SIZE = 50;
    private const PRODUCT_UPDATERS_AFTER_MOVE = [
        ProductIndexer::CATEGORY_DENORMALIZER_UPDATER,
        ProductIndexer::STREAM_UPDATER,
        ProductIndexer::MANY_TO_MANY_ID_FIELD_UPDATER,
    ];

    /**
     * @internal
     *
     * @param EntityRepository<CategoryCollection> $repository
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly IteratorFactory $iteratorFactory,
        private readonly EntityRepository $repository,
        private readonly ChildCountUpdater $childCountUpdater,
        private readonly TreeUpdater $treeUpdater,
        private readonly CategoryBreadcrumbUpdater $breadcrumbUpdater,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly MessageBusInterface $messageBus,
        private readonly EntityIndexer $productIndexer,
        private readonly ?EntityIndexerRegistry $indexerRegistry = null,
    ) {
    }

    public function getName(): string
    {
        return 'category.indexer';
    }

    public function getTotal(): int
    {
        return $this->getIterator(null)->fetchCount();
    }

    public function iterate(?array $offset): ?EntityIndexingMessage
    {
        $iterator = $this->getIterator($offset);

        $ids = $iterator->fetch();

        if ($ids === []) {
            return null;
        }

        return new CategoryIndexingMessage(
            data: array_values($ids),
            offset: $iterator->getOffset()
        );
    }

    public function update(EntityWrittenContainerEvent $event): ?EntityIndexingMessage
    {
        $categoryEvent = $event->getEventByEntityName(CategoryDefinition::ENTITY_NAME);

        if (!$categoryEvent) {
            return null;
        }

        $ids = $categoryEvent->getIds();
        $parentIds = [];
        $idsWithChangedParentIds = [];
        $runAllUpdaters = false;
        $parentIdChanged = false;
        $activeStateChanged = false;

        foreach ($categoryEvent->getWriteResults() as $result) {
            $operation = $result->getOperation();
            $payload = $result->getPayload();

            if ($operation === EntityWriteResult::OPERATION_INSERT || $operation === EntityWriteResult::OPERATION_DELETE) {
                $runAllUpdaters = true;
            }

            if (!$result->getExistence()) {
                continue;
            }
            $state = $result->getExistence()->getState();

            $parentChildCountAffected = $operation === EntityWriteResult::OPERATION_INSERT
                || $operation === EntityWriteResult::OPERATION_DELETE
                || \array_key_exists('parentId', $payload);

            if (isset($state['parent_id']) && $parentChildCountAffected) {
                $parentIds[] = Uuid::fromBytesToHex($state['parent_id']);
            }

            if (\array_key_exists('parentId', $payload)) {
                $parentIdChanged = true;
                if ($payload['parentId'] !== null) {
                    $parentIds[] = $payload['parentId'];
                }
                $idsWithChangedParentIds[] = $payload['id'];
            }

            if (\array_key_exists('active', $payload) && $payload['active'] === true) {
                $activeStateChanged = true;
            }
        }

        if ($ids === []) {
            return null;
        }

        $nameChanged = $runAllUpdaters || $this->hasNameChanged($event->getEventByEntityName(CategoryTranslationDefinition::ENTITY_NAME));

        if ($idsWithChangedParentIds !== []) {
            $this->treeUpdater->batchUpdate(
                $idsWithChangedParentIds,
                CategoryDefinition::ENTITY_NAME,
                $event->getContext(),
                true
            );

            $this->dispatchProductIndexing($idsWithChangedParentIds, $event->getContext());
        }

        if (!$runAllUpdaters && !$parentIdChanged && !$nameChanged && !$activeStateChanged) {
            // we would skip all updaters, so we can return early without dispatching messages for children
            return null;
        }

        $children = $this->fetchChildren($ids, $event->getContext()->getVersionId());

        // Parents are added only for child-count recomputation; they are flagged so
        // the recursive tree update skips them instead of walking every sibling.
        $childCountOnlyIds = array_values(array_unique($parentIds));
        $ids = array_unique(array_merge($ids, $children, $parentIds));

        $chunks = \array_chunk($ids, self::UPDATE_IDS_CHUNK_SIZE);
        $idsForReturnedMessage = array_shift($chunks);

        $updatersSkips = $this->getSkipUpdaters($runAllUpdaters, $parentIdChanged, $nameChanged);
        $options = [];
        if ($chunks !== [] && $event->getContext()->hasExtension(EntityIndexerRegistry::EXTENSION_INDEXER_ONLY)) {
            $options = ($this->indexerRegistry?->getIndexer($this->getName()) ?? $this)->getOptions();
        }

        foreach ($chunks as $chunk) {
            $childrenIndexingMessage = new CategoryIndexingMessage($chunk, null, $event->getContext());
            $childrenIndexingMessage->setIndexer($this->getName());
            $childrenIndexingMessage->addSkip(...$updatersSkips);
            $childrenIndexingMessage->setChildCountOnlyIds($childCountOnlyIds);

            EntityIndexerRegistry::applyIndexingRestrictions($childrenIndexingMessage, $options, $event->getContext());
            $this->messageBus->dispatch($childrenIndexingMessage);
        }

        $message = new CategoryIndexingMessage($idsForReturnedMessage, null, $event->getContext());
        $message->addSkip(...$updatersSkips);
        $message->setChildCountOnlyIds($childCountOnlyIds);

        return $message;
    }

    public function handle(EntityIndexingMessage $message): void
    {
        $ids = $message->getData();
        if (!\is_array($ids)) {
            return;
        }

        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return;
        }

        $context = $message->getContext();

        RetryableTransaction::retryable($this->connection, function () use ($message, $ids, $context): void {
            if ($message->allow(self::CHILD_COUNT_UPDATER)) {
                // listen to parent id changes
                $this->childCountUpdater->update(CategoryDefinition::ENTITY_NAME, $ids, $context);
            }

            if ($message->allow(self::TREE_UPDATER)) {
                $treeIds = $message instanceof CategoryIndexingMessage
                    ? array_values(array_diff($ids, $message->getChildCountOnlyIds()))
                    : $ids;

                if ($treeIds !== []) {
                    $this->treeUpdater->batchUpdate(
                        $treeIds,
                        CategoryDefinition::ENTITY_NAME,
                        $context,
                        !$message->isFullIndexing
                    );
                }
            }

            if ($message->allow(self::BREADCRUMB_UPDATER)) {
                // listen to name changes
                $this->breadcrumbUpdater->update($ids, $context);
            }
        });

        $this->eventDispatcher->dispatch(new CategoryIndexerEvent($ids, $context, $message->getSkip(), $message->isFullIndexing));
    }

    public function getOptions(): array
    {
        return [
            self::CHILD_COUNT_UPDATER,
            self::TREE_UPDATER,
            self::BREADCRUMB_UPDATER,
        ];
    }

    public function getDecorated(): EntityIndexer
    {
        throw new DecorationPatternException(static::class);
    }

    /**
     * @param array<string> $categoryIds
     *
     * @return array<string>
     */
    private function fetchChildren(array $categoryIds, string $versionId): array
    {
        $sql = <<<'SQL'
WITH RECURSIVE category_tree AS (
    SELECT id, 0 AS depth
    FROM category
    WHERE id IN (:categoryIds)
      AND version_id = :version

    UNION ALL

    SELECT c.id, ct.depth + 1
    FROM category c
    INNER JOIN category_tree ct ON c.parent_id = ct.id
    WHERE c.version_id = :version
)
SELECT DISTINCT LOWER(HEX(id))
FROM category_tree
WHERE depth > 0
SQL;

        return $this->connection->fetchFirstColumn($sql, [
            'version' => Uuid::fromHexToBytes($versionId),
            'categoryIds' => Uuid::fromHexToBytesList($categoryIds),
        ], [
            'categoryIds' => ArrayParameterType::BINARY,
        ]);
    }

    /**
     * Products denormalize the path of their categories, so a moved category invalidates
     * the category tree of every product assigned to it or to one of its descendants.
     *
     * @param array<string> $movedCategoryIds
     */
    private function dispatchProductIndexing(array $movedCategoryIds, Context $context): void
    {
        if ($context->getVersionId() !== Defaults::LIVE_VERSION) {
            return;
        }

        $options = $this->productIndexer->getOptions();
        $skips = array_values(array_diff($options, self::PRODUCT_UPDATERS_AFTER_MOVE));

        foreach (\array_chunk($this->fetchProductIds($movedCategoryIds), self::UPDATE_IDS_CHUNK_SIZE) as $chunk) {
            $message = new ProductIndexingMessage($chunk, null, $context);
            $message->setIndexer('product.indexer');
            EntityIndexerRegistry::applyIndexingRestrictions($message, $options, $context);
            $message->addSkip(...$skips);

            $this->messageBus->dispatch($message);
        }
    }

    /**
     * The denormalized tree of a product lists every ancestor of its categories, so it already
     * resolves the descendants of the given categories and the variants inheriting an assignment.
     *
     * @param array<string> $categoryIds
     *
     * @return array<string>
     */
    private function fetchProductIds(array $categoryIds): array
    {
        $sql = <<<'SQL'
SELECT DISTINCT LOWER(HEX(product_id))
FROM product_category_tree
WHERE category_id IN (:categoryIds)
  AND category_version_id = :version
  AND product_version_id = :version
SQL;

        return $this->connection->fetchFirstColumn($sql, [
            'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'categoryIds' => Uuid::fromHexToBytesList($categoryIds),
        ], [
            'categoryIds' => ArrayParameterType::BINARY,
        ]);
    }

    /**
     * @param array{offset: int|null}|null $offset
     */
    private function getIterator(?array $offset): IterableQuery
    {
        return $this->iteratorFactory->createIterator($this->repository->getDefinition(), $offset);
    }

    /**
     * Checks if name changed in category_translation write results.
     */
    private function hasNameChanged(?EntityWrittenEvent $translationEvent): bool
    {
        if ($translationEvent === null) {
            return false;
        }

        return $translationEvent->getResults()->withPayloadProperties('name')->count() > 0;
    }

    /**
     * @return list<string>
     */
    private function getSkipUpdaters(bool $runAllUpdaters, bool $parentIdChanged, bool $nameChanged): array
    {
        if ($runAllUpdaters) {
            return [];
        }

        $skipUpdaters = [];
        if (!$parentIdChanged) {
            $skipUpdaters[] = self::CHILD_COUNT_UPDATER;
            $skipUpdaters[] = self::TREE_UPDATER;
        }
        // Breadcrumb depends on both name (label) and parentId (path in tree)
        if (!$nameChanged && !$parentIdChanged) {
            $skipUpdaters[] = self::BREADCRUMB_UPDATER;
        }

        return $skipUpdaters;
    }
}
