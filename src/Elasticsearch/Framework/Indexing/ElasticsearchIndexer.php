<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Framework\Indexing;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use OpenSearch\Client;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IteratorFactory;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Elasticsearch\ElasticsearchException;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Shopware\Elasticsearch\Framework\ElasticsearchRegistry;
use Shopware\Elasticsearch\Framework\Indexing\Event\ElasticsearchIndexingFinishedEvent;
use Shopware\Elasticsearch\Framework\Indexing\Event\ElasticsearchIndexIteratorEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @internal
 *
 * @final
 */
#[Package('framework')]
#[AsMessageHandler]
class ElasticsearchIndexer
{
    /**
     * @internal
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly ElasticsearchHelper $helper,
        private readonly ElasticsearchRegistry $registry,
        private readonly IndexCreator $indexCreator,
        private readonly IteratorFactory $iteratorFactory,
        private readonly Client $client,
        private readonly LoggerInterface $logger,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly int $indexingBatchSize,
        private readonly ClockInterface $clock,
        private readonly bool $refreshAfterBulk = false,
    ) {
    }

    public function __invoke(ElasticsearchIndexingMessage $message): void
    {
        if (!$this->helper->allowIndexing()) {
            return;
        }

        $this->handleIndexingMessage($message);
    }

    /**
     * @param array<string> $entities
     */
    public function iterate(?IndexerOffset $offset = null, array $entities = []): ?ElasticsearchIndexingMessage
    {
        if (!$this->helper->allowIndexing()) {
            return null;
        }

        if ($offset === null) {
            $offset = $this->init($entities, withIndexTask: true);
        }

        return $this->createIndexingMessage($offset);
    }

    /**
     * @param array<string> $entities
     *
     * @return \Generator<int, ElasticsearchIndexingMessage>
     */
    public function iterateMessages(array $entities = []): \Generator
    {
        $message = $this->iterate(null, $entities);

        while ($message !== null) {
            // Look ahead one batch so only the final message triggers indexing completion.
            $nextMessage = $this->iterate($message->getOffset(), $entities);

            if ($nextMessage === null) {
                $message->markAsLastMessage();
            }

            yield $message;

            $message = $nextMessage;
        }
    }

    /**
     * @param array<string> $ids
     */
    public function updateIds(EntityDefinition $definition, array $ids): void
    {
        if (!$this->helper->allowIndexing()) {
            return;
        }

        if (!$this->registry->has($definition->getEntityName())) {
            return;
        }

        $message = $this->generateMessage($definition, $ids);
        $alias = $message->getData()->getIndex();
        $documents = $this->createDocuments($message);

        $result = $this->bulk($alias, $documents, requireAlias: true);

        if ($this->isAliasMissing($result)) {
            $this->init();

            $result = $this->bulk($alias, $documents, requireAlias: true);
        }

        $this->handleBulkResult($message, $result);
    }

    /**
     * Creates empty indices and aliases without populating documents.
     */
    public function createIndices(): void
    {
        if (!$this->helper->allowIndexing()) {
            return;
        }

        $this->createIndex(\DateTime::createFromImmutable($this->clock->now()));
    }

    /**
     * @param array<string> $ids
     */
    private function generateMessage(EntityDefinition $definition, array $ids): ElasticsearchIndexingMessage
    {
        $context = Context::createDefaultContext();

        $alias = $this->helper->getIndexName($definition);

        $indexing = new IndexingDto($ids, $alias, $definition->getEntityName());

        return new ElasticsearchIndexingMessage($indexing, null, $context);
    }

    private function createIndexingMessage(IndexerOffset $offset): ?ElasticsearchIndexingMessage
    {
        if ($offset->getDefinition() === null) {
            return null;
        }

        $definition = $this->registry->get($offset->getDefinition());

        if (!$definition) {
            throw ElasticsearchException::definitionNotFound($offset->getDefinition());
        }

        $entity = $definition->getEntityDefinition()->getEntityName();

        $iterator = $this->iteratorFactory->createIterator($definition->getEntityDefinition(), $offset->getLastId(), $this->indexingBatchSize);

        $event = new ElasticsearchIndexIteratorEvent($definition, $iterator);
        $this->eventDispatcher->dispatch($event);

        $ids = $event->iterator->fetch();

        if ($ids === []) {
            if (!$offset->hasNextDefinition()) {
                return null;
            }
            // increment definition offset
            $offset->selectNextDefinition();

            // reset last id to start iterator at the beginning
            $offset->setLastId(null);

            return $this->createIndexingMessage($offset);
        }

        $alias = $this->helper->getIndexName($definition->getEntityDefinition());

        $index = $alias . '_' . $offset->getTimestamp();

        // increment last id with iterator offset
        $offset->setLastId($iterator->getOffset());

        // return indexing message for current offset
        return new ElasticsearchIndexingMessage(new IndexingDto(array_values($ids), $index, $entity), $offset, Context::createDefaultContext());
    }

    /**
     * @param array<string> $entities
     */
    private function init(array $entities = [], bool $withIndexTask = false): IndexerOffset
    {
        $entitiesToHandle = $this->handleEntities($entities);

        if ($entities === []) {
            $this->connection->executeStatement('DELETE FROM elasticsearch_index_task');
        } else {
            $this->connection->executeStatement(
                'DELETE FROM elasticsearch_index_task WHERE `entity` IN (:entities)',
                ['entities' => $entitiesToHandle],
                ['entities' => ArrayParameterType::STRING]
            );
        }

        $timestamp = \DateTime::createFromImmutable($this->clock->now());

        $this->createIndex($timestamp, $entitiesToHandle, $withIndexTask);

        return new IndexerOffset(
            $entitiesToHandle,
            $timestamp->getTimestamp()
        );
    }

    /**
     * @param array<mixed> $result
     *
     * @return list<array{index: string, id: string, type: string, reason: string}>
     */
    private function parseErrors(array $result): array
    {
        $errors = [];
        foreach ($result['items'] as $item) {
            $item = $item['index'] ?? $item['delete'];

            if (\in_array($item['status'], [200, 201], true)) {
                continue;
            }

            $errors[] = [
                'index' => $item['_index'],
                'id' => $item['_id'],
                'type' => $item['error']['type'] ?? ($item['_type'] ?? 'n/a'),
                'reason' => $item['error']['reason'] ?? $item['result'],
            ];

            $this->logger->error($item['error']['reason'] ?? $item['result']);
        }

        return $errors;
    }

    /**
     * @param list<string>|null $entities
     */
    private function createIndex(\DateTime $timestamp, ?array $entities = null, bool $withIndexTask = false): void
    {
        $context = Context::createDefaultContext();

        foreach ($this->registry->getDefinitions() as $definition) {
            if ($entities !== null && !\in_array($definition->getEntityDefinition()->getEntityName(), $entities, true)) {
                continue;
            }

            $alias = $this->helper->getIndexName($definition->getEntityDefinition());

            $index = $alias . '_' . $timestamp->getTimestamp();

            $this->indexCreator->createIndex($definition, $index, $alias, $context);

            $iterator = $definition->getIterator();
            if (!$iterator) {
                $iterator = $this->iteratorFactory->createIterator($definition->getEntityDefinition());
            }

            $event = new ElasticsearchIndexIteratorEvent($definition, $iterator);
            $this->eventDispatcher->dispatch($event);

            $iterator = $event->iterator;

            if ($withIndexTask) {
                $total = $iterator->fetchCount();

                $this->connection->insert('elasticsearch_index_task', [
                    'id' => Uuid::randomBytes(),
                    '`entity`' => $definition->getEntityDefinition()->getEntityName(),
                    '`index`' => $index,
                    '`alias`' => $alias,
                    '`doc_count`' => $total,
                    '`total_count`' => $total,
                ]);
            }
        }
    }

    private function handleIndexingMessage(ElasticsearchIndexingMessage $message): void
    {
        $index = $message->getData()->getIndex();

        if (!$this->client->indices()->exists(['index' => $index])) {
            return;
        }

        $this->handleBulkResult($message, $this->bulk($index, $this->createDocuments($message)), updateIndexTask: true);
    }

    /**
     * @return list<array<mixed>>
     */
    private function createDocuments(ElasticsearchIndexingMessage $message): array
    {
        $task = $message->getData();

        $ids = $task->getIds();

        $entity = $task->getEntity();

        $definition = $this->registry->get($entity);

        $context = $message->getContext();

        if (!$definition) {
            throw ElasticsearchException::definitionNotFound($entity);
        }

        $data = $definition->fetch(Uuid::fromHexToBytesList($ids), $context);

        $toRemove = array_filter($ids, static fn (string $id): bool => !isset($data[$id]));

        $documents = [];

        foreach ($data as $id => $document) {
            $documents[] = ['index' => ['_id' => $id]];
            $documents[] = $document;
        }

        foreach ($toRemove as $id) {
            $documents[] = ['delete' => ['_id' => $id]];
        }

        if ($documents === []) {
            throw ElasticsearchException::emptyIndexingRequest();
        }

        return $documents;
    }

    /**
     * @param list<array<mixed>> $documents
     *
     * @return array<mixed>
     */
    private function bulk(string $index, array $documents, bool $requireAlias = false): array
    {
        $arguments = [
            'index' => $index,
            'body' => $documents,
        ];

        if ($this->refreshAfterBulk) {
            $arguments['refresh'] = true;
        }

        if ($requireAlias) {
            $arguments['require_alias'] = true;
        }

        return $this->client->bulk($arguments);
    }

    /**
     * @param array<mixed> $result
     */
    private function isAliasMissing(array $result): bool
    {
        if (!isset($result['errors']) || !$result['errors']) {
            return false;
        }

        foreach ($result['items'] as $item) {
            $item = $item['index'] ?? $item['delete'];

            if (($item['error']['type'] ?? null) === 'index_not_found_exception') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $result
     */
    private function handleBulkResult(ElasticsearchIndexingMessage $message, array $result, bool $updateIndexTask = false): void
    {
        if (isset($result['errors']) && $result['errors']) {
            $errors = $this->parseErrors($result);
            $this->helper->logAndThrowException(ElasticsearchException::indexingError($errors));

            return;
        }

        if ($updateIndexTask) {
            $task = $message->getData();

            $this->connection->executeStatement('UPDATE elasticsearch_index_task SET `doc_count` = `doc_count` - :idCount WHERE `index` = :index', [
                'idCount' => \count($task->getIds()),
                'index' => $task->getIndex(),
            ]);
        }

        if ($message->isLastMessage()) {
            $event = new ElasticsearchIndexingFinishedEvent();
            $this->eventDispatcher->dispatch($event);
        }
    }

    /**
     * @param array<string> $entities
     *
     * @return list<string>
     */
    private function handleEntities(array $entities = []): array
    {
        $registeredEntities = \is_array($this->registry->getDefinitionNames())
            ? $this->registry->getDefinitionNames()
            : iterator_to_array($this->registry->getDefinitionNames());

        if ($entities === []) {
            return array_values($registeredEntities);
        }

        $validEntities = array_intersect($entities, $registeredEntities);
        $unregisteredEntities = array_diff($entities, $registeredEntities);

        if ($unregisteredEntities !== []) {
            $unregisteredEntityList = implode(', ', $unregisteredEntities);

            $exception = ElasticsearchException::definitionNotFound($unregisteredEntityList);

            $this->helper->logAndThrowException($exception);
        }

        return array_values($validEntities);
    }
}
