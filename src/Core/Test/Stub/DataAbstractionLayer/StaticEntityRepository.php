<?php declare(strict_types=1);

namespace Shopware\Core\Test\Stub\DataAbstractionLayer;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeletedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Validator\Validation;

/**
 * @final
 *
 * @template TEntityCollection of EntityCollection
 *
 * @extends EntityRepository<TEntityCollection>
 *
 * @phpstan-type ResultTypes EntitySearchResult<TEntityCollection>|AggregationResultCollection|TEntityCollection|IdSearchResult|array<mixed>
 * @phpstan-type SearchCallable (callable(Criteria, Context): ResultTypes)|(callable(Criteria, Context, StaticEntityRepository<TEntityCollection>): ResultTypes)
 */
class StaticEntityRepository extends EntityRepository
{
    public const CREATE = 'create';

    public const UPDATE = 'update';

    public const UPSERT = 'upsert';

    public const DELETE = 'delete';

    /**
     * @var array<array<mixed>>
     */
    public array $upserts = [];

    /**
     * @var array<array<mixed>>
     */
    public array $updates = [];

    /**
     * @var array<array<mixed>>
     */
    public array $creates = [];

    /**
     * Each `delete()` call appends the array of id payloads it was given.
     *
     * @var list<array<array<string, mixed|null>>>
     */
    public array $deletes = [];

    /**
     * Each `search()` and `searchIds()` call appends a clone of the criteria it was given.
     *
     * @var list<Criteria>
     */
    public array $searchedCriteria = [];

    /**
     * @param array<SearchCallable|ResultTypes> $searches
     */
    public function __construct(
        public array $searches,
        private readonly ?EntityDefinition $definition = null
    ) {
        if (!$definition) {
            return;
        }

        try {
            $definition->getFields();
        } catch (\Throwable) {
            $registry = new StaticDefinitionInstanceRegistry(
                [$definition],
                Validation::createValidator(),
                new StaticEntityWriterGateway()
            );
            $definition->compile($registry);
        }
    }

    /**
     * Pins the generic without a call-site annotation when the searches carry no typed
     * collection to infer it from (empty list, id lists for searchIds, callables):
     *
     *     $repository = StaticEntityRepository::of(NewsletterRecipientCollection::class, [[$id]]);
     *
     * @template TCollection of EntityCollection
     *
     * @param class-string<TCollection> $collectionClass used only to bind the template
     * @param array<mixed> $searches
     *
     * @return StaticEntityRepository<TCollection>
     */
    public static function of(string $collectionClass, array $searches = [], ?EntityDefinition $definition = null): self
    {
        /** @var StaticEntityRepository<TCollection> */
        return new self($searches, $definition);
    }

    /**
     * @return EntitySearchResult<TEntityCollection>
     */
    public function search(Criteria $criteria, Context $context): EntitySearchResult
    {
        $this->searchedCriteria[] = clone $criteria;
        $result = \array_shift($this->searches);
        $callable = $result;

        if (\is_callable($callable)) {
            /** @var SearchCallable $callable */
            $result = $callable($criteria, $context, $this);
        }

        if ($result instanceof EntitySearchResult) {
            return $result;
        }

        if (\is_array($result)) {
            $result = new EntityCollection($result);
        }

        if ($result instanceof EntityCollection) {
            /** @var TEntityCollection $result */
            return new EntitySearchResult($this->getDummyEntityName($result), $result->count(), $result, null, $criteria, $context);
        }

        if ($result instanceof AggregationResultCollection) {
            /** @var TEntityCollection $collection */
            $collection = new EntityCollection();

            return new EntitySearchResult($this->getDummyEntityName(), 0, $collection, $result, $criteria, $context);
        }

        throw new \RuntimeException('Invalid mock repository configuration');
    }

    public function searchIds(Criteria $criteria, Context $context): IdSearchResult
    {
        $this->searchedCriteria[] = clone $criteria;
        $result = \array_shift($this->searches);
        $callable = $result;

        if (\is_callable($callable)) {
            /** @var SearchCallable $callable */
            $result = $callable($criteria, $context);
        }

        if (\is_array($result) && ($result[0] ?? null) instanceof Entity) {
            $result = new EntityCollection($result);
        }

        if ($result instanceof EntityCollection) {
            $result = array_values($result->getIds());
        }

        if ($result instanceof IdSearchResult) {
            return $result;
        }

        if (!\is_array($result)) {
            throw new \RuntimeException('Invalid mock repository configuration');
        }

        // flat array of ids
        if (\array_key_exists(0, $result) && \is_string($result[0])) {
            $tmpResult = [];
            foreach ($result as $id) {
                $tmpResult[$id] = ['primaryKey' => $id, 'data' => []];
            }
            $result = $tmpResult;
        }

        /** @phpstan-ignore return.type (Somehow does not get the generic type correct) */
        return new IdSearchResult(\count($result), $result, $criteria, $context);
    }

    public function aggregate(Criteria $criteria, Context $context): AggregationResultCollection
    {
        $this->searchedCriteria[] = clone $criteria;
        $result = \array_shift($this->searches);

        if (\is_callable($result)) {
            /** @var SearchCallable $result */
            $result = $result($criteria, $context, $this);
        }

        if (!$result instanceof AggregationResultCollection) {
            throw new \RuntimeException('Invalid mock repository configuration');
        }

        return $result;
    }

    public function create(array $data, Context $context): EntityWrittenContainerEvent
    {
        $writeResults = $this->getDummyWriteResults($data, EntityWriteResult::OPERATION_INSERT, $context);
        /** @var EntityWrittenEvent $entityWrittenEvent */
        $entityWrittenEvent = $writeResults->first();

        $this->creates[] = $entityWrittenEvent->getPayloads();

        return new EntityWrittenContainerEvent($context, $writeResults, []);
    }

    public function update(array $data, Context $context): EntityWrittenContainerEvent
    {
        $this->updates[] = $data;

        return new EntityWrittenContainerEvent(
            $context,
            $this->getDummyWriteResults($data, EntityWriteResult::OPERATION_UPDATE, $context),
            []
        );
    }

    public function upsert(array $data, Context $context): EntityWrittenContainerEvent
    {
        $writeResults = $this->getDummyWriteResults($data, EntityWriteResult::OPERATION_INSERT, $context);
        /** @var EntityWrittenEvent $entityWrittenEvent */
        $entityWrittenEvent = $writeResults->first();

        $this->upserts[] = $entityWrittenEvent->getPayloads();

        return new EntityWrittenContainerEvent($context, $writeResults, []);
    }

    public function delete(array $ids, Context $context): EntityWrittenContainerEvent
    {
        $this->deletes[] = $ids;

        return new EntityWrittenContainerEvent(
            $context,
            $this->getDummyWriteResults($ids, EntityWriteResult::OPERATION_DELETE, $context),
            []
        );
    }

    public function getDefinition(): EntityDefinition
    {
        if ($this->definition === null) {
            throw new \RuntimeException('No definition set');
        }

        return $this->definition;
    }

    /**
     * @param SearchCallable|ResultTypes ...$searches
     */
    public function addSearch(...$searches): void
    {
        $this->searches = \array_merge($this->searches, $searches);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getPayloads(string $operation): array
    {
        return match ($operation) {
            self::CREATE => $this->flattenPayloads($this->creates),
            self::UPDATE => $this->flattenPayloads($this->updates),
            self::UPSERT => $this->flattenPayloads($this->upserts),
            self::DELETE => $this->flattenPayloads($this->deletes),
            default => throw new \InvalidArgumentException(\sprintf('Unknown write operation "%s"', $operation)),
        };
    }

    /**
     * @param array<array<string, mixed|null>> $data
     */
    private function getDummyWriteResults(array $data, string $operation, Context $context): NestedEventCollection
    {
        $writeResults = [];

        foreach ($data as $payload) {
            $primaryKeys = $this->getDummyPrimaryKeys($payload);
            $payload = array_merge($primaryKeys, $payload);
            $primaryKey = \count($primaryKeys) === 1 ? current($primaryKeys) : $primaryKeys;

            $writeResults[] = new EntityWriteResult(
                ($primaryKey === '' || $primaryKey === []) ? Uuid::randomHex() : $primaryKey,
                $payload,
                $this->getDummyEntityName(),
                $operation
            );
        }

        if ($operation === EntityWriteResult::OPERATION_DELETE) {
            $event = new EntityDeletedEvent($this->getDummyEntityName(), $writeResults, $context);
        } else {
            $event = new EntityWrittenEvent($this->getDummyEntityName(), $writeResults, $context);
        }

        return new NestedEventCollection([$event]);
    }

    /**
     * @param array<array<mixed>> $writePayloads
     *
     * @return list<array<string, mixed>>
     */
    private function flattenPayloads(array $writePayloads): array
    {
        $payloads = [];
        foreach ($writePayloads as $writePayload) {
            foreach ($writePayload as $payload) {
                $payloads[] = $payload;
            }
        }

        /** @var list<array<string, mixed>> $payloads */
        return $payloads;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return mixed[]
     */
    private function getDummyPrimaryKeys(array $payload): array
    {
        if ($this->definition === null) {
            return [];
        }

        $primaryKeys = [];

        /** @var Field $field */
        foreach ($this->definition->getPrimaryKeys() as $field) {
            $primaryKeys[$field->getPropertyName()] = $payload[$field->getPropertyName()] ?? Uuid::randomHex();
        }

        return $primaryKeys;
    }

    /**
     * @param EntityCollection<Entity>|null $entities
     */
    private function getDummyEntityName(?EntityCollection $entities = null): string
    {
        if (!$this->definition) {
            return $entities?->first()?->getApiAlias() ?? 'mock';
        }

        return $this->definition->getEntityName();
    }
}
