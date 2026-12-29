<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\Subscriber;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CheapestPriceContainer;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexingMessage;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\Stock\StockAlteration;
use Shopware\Core\Content\Product\Stock\StockStorage;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Api\Sync\SyncBehavior;
use Shopware\Core\Framework\Api\Sync\SyncOperation;
use Shopware\Core\Framework\Api\Sync\SyncService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\QueueTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Assert\Serialization;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('inventory')]
class CheapestPriceAvailabilitySubscriberTest extends TestCase
{
    use IntegrationTestBehaviour;
    use QueueTestBehaviour;

    private IdsCollection $ids;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();

        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'parent'))
                ->price(20)
                ->variant((new ProductBuilder($this->ids, 'soldOut'))->price(50)->closeout()->stock(0)->build())
                ->variant((new ProductBuilder($this->ids, 'inStock'))->price(100)->closeout()->stock(5)->build())
                ->build(),
        ], Context::createDefaultContext());

        $this->clearQueue();
    }

    #[DataProvider('indexingBehaviorProvider')]
    public function testStockOnlySyncUpdatesTheHiddenVariants(?string $indexingBehavior): void
    {
        $this->sync([
            ['id' => $this->ids->get('soldOut'), 'stock' => 10],
            ['id' => $this->ids->get('inStock'), 'stock' => 0],
        ], new SyncBehavior($indexingBehavior, [], [ProductIndexer::STOCK_UPDATER]));

        $this->runWorker();

        static::assertSame([$this->ids->get('inStock') => true], $this->fetchHiddenVariantIds());
    }

    public static function indexingBehaviorProvider(): \Generator
    {
        yield 'indexed directly' => [null];
        yield 'indexed over the queue' => [EntityIndexerRegistry::USE_INDEXING_QUEUE];
    }

    public function testStockAlterationWithDisabledIndexingUpdatesTheHiddenVariants(): void
    {
        $context = Context::createDefaultContext();
        $context->addState(EntityIndexerRegistry::DISABLE_INDEXING);

        static::getContainer()->get(StockStorage::class)->alter(
            [new StockAlteration(Uuid::randomHex(), $this->ids->get('inStock'), 0, 5)],
            $context
        );
        $this->runWorker();

        static::assertEquals(
            [$this->ids->get('soldOut') => true, $this->ids->get('inStock') => true],
            $this->fetchHiddenVariantIds()
        );
    }

    public function testNewVariantsDoNotQueueASkippedPriceUpdate(): void
    {
        $dispatched = $this->getDispatchedMessageCount(ProductIndexingMessage::class);

        $this->sync([
            ['id' => Uuid::randomHex(), 'parentId' => $this->ids->get('parent'), 'productNumber' => Uuid::randomHex(), 'stock' => 5, 'isCloseout' => true],
        ], new SyncBehavior(null, [ProductIndexer::CHEAPEST_PRICE_UPDATER]));

        static::assertSame($dispatched, $this->getDispatchedMessageCount(ProductIndexingMessage::class));
    }

    /**
     * @param list<array<string, mixed>> $payload
     */
    private function sync(array $payload, SyncBehavior $behavior): void
    {
        static::getContainer()->get(SyncService::class)->sync(
            [new SyncOperation('products', ProductDefinition::ENTITY_NAME, SyncOperation::ACTION_UPSERT, $payload)],
            Context::createDefaultContext(),
            $behavior
        );
    }

    /**
     * @return array<string, true>
     */
    private function fetchHiddenVariantIds(): array
    {
        $blob = static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT cheapest_price_blob FROM product WHERE id = :id',
            ['id' => $this->ids->getBytes('parent')]
        );

        return Serialization::assertUnserializedInstanceOf(CheapestPriceContainer::class, (string) $blob)->getHiddenCloseoutVariantIds();
    }
}
