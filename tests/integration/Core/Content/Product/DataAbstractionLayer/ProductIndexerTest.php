<?php

declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPriceUpdater;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductCategoryDenormalizer;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexingMessage;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductStreamUpdater;
use Shopware\Core\Content\Product\DataAbstractionLayer\RatingAverageUpdater;
use Shopware\Core\Content\Product\DataAbstractionLayer\SearchKeywordUpdater;
use Shopware\Core\Content\Product\DataAbstractionLayer\StatesUpdater;
use Shopware\Core\Content\Product\DataAbstractionLayer\VariantListingUpdater;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\Stock\StockStorage;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IteratorFactory;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntitySearchedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\ChildCountUpdater;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\InheritanceUpdater;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\ManyToManyIdFieldUpdater;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\QueueTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageDefinition;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\TraceableMessageBus;

/**
 * @internal
 */
#[Package('framework')]
class ProductIndexerTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;
    use QueueTestBehaviour;

    private const AMOUNT_OF_UUIDS_NEEDED_TO_TRIGGER_MESSAGE_SIZE_RESTRICTION = 7085;
    private const UPDATE_IDS_CHUNK_SIZE_OF_INDEXER = 50;
    private const MAX_AMOUNT_OF_IDS_TO_BE_BELOW_CHUNK_SIZE = 49;
    private const AMOUNT_OF_IDS_JUST_ABOVE_CHUNK_SIZE = 51;

    private ProductIndexer $indexer;

    private Connection&Stub $connectionMock;

    private MessageBusInterface $messageBus;

    protected function setUp(): void
    {
        $this->connectionMock = static::createStub(Connection::class);
        $this->messageBus = self::getContainer()->get('messenger.default_bus');

        $this->indexer = new ProductIndexer(
            self::getContainer()->get(IteratorFactory::class),
            self::getContainer()->get('product.repository'),
            $this->connectionMock,
            self::getContainer()->get(VariantListingUpdater::class),
            self::getContainer()->get(ProductCategoryDenormalizer::class),
            self::getContainer()->get(InheritanceUpdater::class),
            self::getContainer()->get(RatingAverageUpdater::class),
            self::getContainer()->get(SearchKeywordUpdater::class),
            self::getContainer()->get(ChildCountUpdater::class),
            self::getContainer()->get(ManyToManyIdFieldUpdater::class),
            self::getContainer()->get(StockStorage::class),
            self::getContainer()->get('event_dispatcher'),
            self::getContainer()->get(CheapestPriceUpdater::class),
            self::getContainer()->get(ProductStreamUpdater::class),
            $this->messageBus,
            Feature::isActive('v6.8.0.0') ? null : self::getContainer()->get(StatesUpdater::class),
            new NativeClock(),
            self::getContainer()->get(EntityIndexerRegistry::class),
            indexingBatchSize: 50,
        );
    }

    public function testHandleSearchesTheSalesChannelLanguagesOnce(): void
    {
        $ids = new IdsCollection();
        static::getContainer()->get('product_stream.repository')->create([[
            'id' => $ids->get('stream'),
            'name' => 'test',
            'filters' => [['type' => 'equals', 'field' => 'active', 'value' => '1']],
        ]], Context::createDefaultContext());
        static::getContainer()->get('product.repository')->create(
            [(new ProductBuilder($ids, 'product'))->price(10)->build()],
            Context::createDefaultContext()
        );
        static::getContainer()->get('services_resetter')->reset();

        $languageSearches = [];
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            EntitySearchedEvent::class,
            static function (EntitySearchedEvent $event) use (&$languageSearches): void {
                if ($event->getDefinition()->getEntityName() === LanguageDefinition::ENTITY_NAME) {
                    $languageSearches[] = $event->getCriteria()->getFilterFields();
                }
            }
        );

        static::getContainer()->get(ProductIndexer::class)->handle(new ProductIndexingMessage([$ids->get('product')]));

        $salesChannelLanguageSearches = array_filter(
            $languageSearches,
            static fn (array $fields): bool => \in_array('salesChannels.id', $fields, true)
        );
        static::assertCount(1, $salesChannelLanguageSearches);
    }

    public function testUpdateDoesNotReturnTooBigMessage(): void
    {
        $uuids = $this->getUuids(self::AMOUNT_OF_UUIDS_NEEDED_TO_TRIGGER_MESSAGE_SIZE_RESTRICTION);
        $this->prepareGetChildrenIdsMethod(self::AMOUNT_OF_UUIDS_NEEDED_TO_TRIGGER_MESSAGE_SIZE_RESTRICTION);
        $context = Context::createDefaultContext();
        $nestedEvents = $this->prepareEvent($context, $uuids);
        $writtenEvent = new EntityWrittenContainerEvent($context, $nestedEvents, []);
        $writtenEvent->setCloned(true);

        $message = $this->indexer->update($writtenEvent);
        static::assertNotNull($message);
        static::assertContains(ProductIndexer::CHILD_COUNT_UPDATER, $message->getSkip());
        $this->messageBus->dispatch($message);

        static::assertInstanceOf(TraceableMessageBus::class, $this->messageBus);
        $messages = $this->messageBus->getDispatchedMessages();

        $messagesDispatchedInProductIndexer = array_filter($messages, static function (array $message): bool {
            return $message['caller']['name'] === 'ProductIndexer.php';
        });

        $expectedAmountOfMessagesForParentsAndChildren = (int) ceil(self::AMOUNT_OF_UUIDS_NEEDED_TO_TRIGGER_MESSAGE_SIZE_RESTRICTION / self::UPDATE_IDS_CHUNK_SIZE_OF_INDEXER);
        // Round down because one chunk is returned by the method and not sent in the ProductIndexer directly
        $expectedAmountOfMessagesForUpdatedProducts = (int) floor(self::AMOUNT_OF_UUIDS_NEEDED_TO_TRIGGER_MESSAGE_SIZE_RESTRICTION / self::UPDATE_IDS_CHUNK_SIZE_OF_INDEXER);
        $expectedAmountOfMessages = $expectedAmountOfMessagesForParentsAndChildren + $expectedAmountOfMessagesForUpdatedProducts;
        static::assertCount($expectedAmountOfMessages, $messagesDispatchedInProductIndexer);
    }

    public function testUpdateIncludesRelatedProductsInSmallMessage(): void
    {
        $productId = Uuid::randomHex();
        $parentId = Uuid::randomHex();
        $childId = Uuid::randomHex();
        $this->connectionMock->method('fetchFirstColumn')->willReturn([$parentId], [$childId]);
        $context = Context::createDefaultContext();

        $message = $this->indexer->update(new EntityWrittenContainerEvent(
            $context,
            $this->prepareEvent($context, [$productId]),
            []
        ));

        static::assertNotNull($message);
        $data = $message->getData();
        static::assertIsArray($data);
        static::assertEqualsCanonicalizing([$productId, $parentId, $childId], array_values($data));
    }

    #[DataProvider('updateCases')]
    public function testUpdate(
        int $numberOfIds,
        int $expectedCountOfMessagesDispatchedInProductIndexer
    ): void {
        $uuids = $this->getUuids($numberOfIds);
        $this->prepareGetChildrenIdsMethod($numberOfIds);
        $context = Context::createDefaultContext();
        $nestedEvents = $this->prepareEvent($context, $uuids);

        $message = $this->indexer->update(new EntityWrittenContainerEvent($context, $nestedEvents, []));
        static::assertNotNull($message);
        $this->messageBus->dispatch($message);

        $this->runWorker();

        static::assertInstanceOf(TraceableMessageBus::class, $this->messageBus);
        $messages = $this->messageBus->getDispatchedMessages();

        $messagesDispatchedInProductIndexer = array_filter($messages, static function (array $message): bool {
            return $message['caller']['name'] === 'ProductIndexer.php';
        });

        static::assertCount($expectedCountOfMessagesDispatchedInProductIndexer, $messagesDispatchedInProductIndexer);
    }

    public static function updateCases(): \Generator
    {
        yield 'Amount of Uuids so low, that the message bus is only used once for parents and children' => [
            'numberOfIds' => self::MAX_AMOUNT_OF_IDS_TO_BE_BELOW_CHUNK_SIZE,
            'expectedCountOfMessagesDispatchedInProductIndexer' => 1,
        ];
        yield 'Amount of Uuids just so high, that the message bus is used once for to-be-updated products and two times for parents and children' => [
            'numberOfIds' => self::AMOUNT_OF_IDS_JUST_ABOVE_CHUNK_SIZE,
            'expectedCountOfMessagesDispatchedInProductIndexer' => 3,
        ];
    }

    /**
     * @return list<string>
     */
    private function getUuids(int $numberOfIds): array
    {
        $uuids = [];
        for ($i = 0; $i < $numberOfIds; ++$i) {
            $uuids[] = Uuid::randomHex();
        }

        return $uuids;
    }

    private function prepareGetChildrenIdsMethod(int $numberOfUuids): void
    {
        $this->connectionMock->method('fetchFirstColumn')->willReturn($this->getUuids($numberOfUuids));
    }

    /**
     * @param list<string> $uuids
     */
    private function prepareEvent(Context $context, array $uuids): NestedEventCollection
    {
        $results = [];
        foreach ($uuids as $uuid) {
            $results[] = new EntityWriteResult(
                $uuid,
                [],
                ProductDefinition::ENTITY_NAME,
                EntityWriteResult::OPERATION_UPDATE
            );
        }

        return new NestedEventCollection([
            new EntityWrittenEvent(
                ProductDefinition::ENTITY_NAME,
                $results,
                $context
            ),
        ]);
    }
}
