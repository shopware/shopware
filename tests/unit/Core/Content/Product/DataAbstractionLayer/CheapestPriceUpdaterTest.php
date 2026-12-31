<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shopware\Core\Content\Product\DataAbstractionLayer\AbstractCheapestPriceQuantitySelector;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CheapestPriceContainer;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPriceUpdater;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Content\Product\Events\ProductIndexerEvent;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Assert\Serialization;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CheapestPriceUpdater::class)]
class CheapestPriceUpdaterTest extends TestCase
{
    private const PRICE_JSON = '{"cb7d2554b0ce847cd82f3ac9bd1c0dfca":{"net":16.806722689076,"gross":20,"linked":true,"currencyId":"b7d2554b0ce847cd82f3ac9bd1c0dfca"}}';

    private Connection&Stub $connection;

    private QueryBuilder&Stub $queryBuilder;

    private AbstractCheapestPriceQuantitySelector&Stub $quantitySelector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->queryBuilder = static::createStub(QueryBuilder::class);
        $this->queryBuilder->method('setParameter')->willReturnSelf();
        $this->queryBuilder->method('select')->willReturnSelf();
        $this->queryBuilder->method('from')->willReturnSelf();
        $this->queryBuilder->method('innerJoin')->willReturnSelf();
        $this->queryBuilder->method('leftJoin')->willReturnSelf();
        $this->queryBuilder->method('andWhere')->willReturnSelf();

        $this->quantitySelector = static::createStub(AbstractCheapestPriceQuantitySelector::class);
        $this->quantitySelector->method('add')->willReturnSelf();

        $this->connection = static::createStub(Connection::class);
        $this->connection->method('createQueryBuilder')->willReturn($this->queryBuilder);
    }

    public function testUpdateUsesConfiguredEntityBatchSize(): void
    {
        $rows = [];
        $price = json_encode([
            Defaults::CURRENCY => ['currencyId' => Defaults::CURRENCY, 'gross' => 10, 'net' => 10, 'linked' => true],
        ], \JSON_THROW_ON_ERROR);
        $ids = [Uuid::randomHex(), Uuid::randomHex(), Uuid::randomHex()];
        foreach ($ids as $id) {
            $rows[] = $this->createPriceRow($id, $id, 'default', $price);
        }
        $writtenPrices = $this->captureWrittenCheapestPrices();
        $updater = $this->createMockedUpdater($rows, [], indexingBatchSize: 2);

        $updater->update($ids, Context::createDefaultContext());

        static::assertCount(2, $writtenPrices, 'Three product containers must be written in two batches.');
    }

    public function testDispatchesProductIndexerEvent(): void
    {
        $parentId = Uuid::randomHex();
        $variantId = Uuid::randomHex();

        $mockedData = [
            $this->createPriceRow($parentId, $variantId),
            $this->createPriceRow(
                $parentId,
                $parentId,
                null,
                '{"cb7d2554b0ce847cd82f3ac9bd1c0dfca":{"net":16.806722689076,"gross":20,"linked":true,"listPrice":{"net":84.033613445378,"gross":100,"linked":true,"listPrice":null,"currencyId":"b7d2554b0ce847cd82f3ac9bd1c0dfca","extensions":[],"percentage":null,"regulationPrice":null},"currencyId":"b7d2554b0ce847cd82f3ac9bd1c0dfca","percentage":{"net":80,"gross":80},"regulationPrice":null}}'
            ),
        ];

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $updater = $this->createMockedUpdater($mockedData, [], $dispatcher);

        $parentIds = [Uuid::randomHex()];
        $context = Context::createDefaultContext();

        $dispatcher->expects($this->once())
            ->method('dispatch')
            ->with(static::callback(static function (ProductIndexerEvent $event) use ($context, $variantId): bool {
                return $event->getIds() === [$variantId]
                    && $event->getContext() === $context
                    && $event->getSkip() === ['product.seo-url', ProductIndexer::INHERITANCE_UPDATER];
            }));

        $updater->update($parentIds, $context);
    }

    /**
     * The fetched sales channel visibility only surfaces as the container serialized into the
     * batched `cheapest_price_blob` UPDATE, so the test captures that written value (see "Asserting
     * writes when there is no other seam" in coding-guidelines/core/unit-tests.md).
     *
     * @param list<string> $salesChannelIds
     */
    #[TestDox('The written cheapest-price container carries the variant sales channel ids')]
    #[DataProvider('salesChannelVisibilityProvider')]
    public function testUpdateWritesSalesChannelIdsIntoCheapestPriceContainer(array $salesChannelIds): void
    {
        $parentId = Uuid::randomHex();
        $variantId = Uuid::randomHex();

        $mockedData = [
            // currencyId is required: the full update() run builds the price accessor from it
            $this->createPriceRow($parentId, $variantId, 'default', '{"cb7d2554b0ce847cd82f3ac9bd1c0dfca":{"net":16.806722689076,"gross":20,"linked":true,"currencyId":"b7d2554b0ce847cd82f3ac9bd1c0dfca"}}'),
        ];

        $mockedVisibility = array_map(
            static fn (string $salesChannelId): array => ['product_id' => $variantId, 'sales_channel_id' => $salesChannelId],
            $salesChannelIds
        );

        $updater = $this->createMockedUpdater($mockedData, $mockedVisibility);

        $this->connection->method('transactional')->willReturnCallback(
            fn (\Closure $closure): mixed => $closure($this->connection)
        );

        $writtenPrices = [];
        $this->connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$writtenPrices): int {
                // the payload of a single-row batch is the THEN value following the CASE key
                if (str_contains($sql, '`cheapest_price_blob` = CASE')) {
                    $writtenPrices[] = (string) $params[1];
                }

                return 1;
            }
        );

        $updater->update([$parentId], Context::createDefaultContext());

        static::assertCount(1, $writtenPrices);
        $container = Serialization::assertUnserializedInstanceOf(CheapestPriceContainer::class, $writtenPrices[0]);

        $rulePrices = $container->getPricesForVariant($variantId);
        static::assertArrayHasKey('default', $rulePrices);
        static::assertArrayNotHasKey('sales_channel_ids', $rulePrices['default']);
        static::assertSame(
            ['parent' => [], 'variants' => $salesChannelIds === [] ? [] : [$variantId => $salesChannelIds]],
            $container->getVars()['salesChannelIds']
        );
    }

    #[TestDox('The sales channel ids of the parent are written once, not into every price entry')]
    public function testUpdateWritesInheritedSalesChannelIdsOncePerProduct(): void
    {
        $parentId = Uuid::randomHex();
        $variantIds = [Uuid::randomHex(), Uuid::randomHex()];
        $salesChannelIds = [Uuid::randomHex(), Uuid::randomHex()];
        $priceJson = '{"cb7d2554b0ce847cd82f3ac9bd1c0dfca":{"net":16.806722689076,"gross":20,"linked":true,"currencyId":"b7d2554b0ce847cd82f3ac9bd1c0dfca"}}';

        $mockedData = [];
        foreach ($variantIds as $variantId) {
            $mockedData[] = $this->createPriceRow($parentId, $variantId, Uuid::randomHex(), $priceJson);
            $mockedData[] = $this->createPriceRow($parentId, $variantId, Uuid::randomHex(), $priceJson);
        }

        $mockedVisibility = array_map(
            static fn (string $salesChannelId): array => ['product_id' => $parentId, 'sales_channel_id' => $salesChannelId],
            $salesChannelIds
        );

        $updater = $this->createMockedUpdater($mockedData, $mockedVisibility);
        $capturedPrices = $this->captureWrittenCheapestPrices();

        $updater->update([$parentId], Context::createDefaultContext());

        $writtenPrices = $capturedPrices->getArrayCopy();
        static::assertCount(1, $writtenPrices);
        foreach ($salesChannelIds as $salesChannelId) {
            static::assertSame(1, substr_count($writtenPrices[0], $salesChannelId));
        }

        $container = Serialization::assertUnserializedInstanceOf(CheapestPriceContainer::class, $writtenPrices[0]);
        foreach ($variantIds as $variantId) {
            foreach ($container->getPricesForVariant($variantId) as $price) {
                static::assertIsArray($price);
                static::assertArrayNotHasKey('sales_channel_ids', $price);
            }
        }

        static::assertSame(['parent' => $salesChannelIds, 'variants' => []], $container->getVars()['salesChannelIds']);
    }

    #[TestDox('A variant with own visibility keeps its own sales channel ids')]
    public function testUpdateWritesOwnSalesChannelIdsOfVariant(): void
    {
        $parentId = Uuid::randomHex();
        $inheritingVariantId = Uuid::randomHex();
        $ownVariantId = Uuid::randomHex();
        $parentSalesChannelId = Uuid::randomHex();
        $variantSalesChannelId = Uuid::randomHex();
        $priceJson = '{"cb7d2554b0ce847cd82f3ac9bd1c0dfca":{"net":16.806722689076,"gross":20,"linked":true,"currencyId":"b7d2554b0ce847cd82f3ac9bd1c0dfca"}}';

        $updater = $this->createMockedUpdater(
            [
                $this->createPriceRow($parentId, $inheritingVariantId, Uuid::randomHex(), $priceJson),
                $this->createPriceRow($parentId, $ownVariantId, Uuid::randomHex(), $priceJson),
            ],
            [
                ['product_id' => $parentId, 'sales_channel_id' => $parentSalesChannelId],
                ['product_id' => $ownVariantId, 'sales_channel_id' => $variantSalesChannelId],
            ]
        );
        $capturedPrices = $this->captureWrittenCheapestPrices();

        $updater->update([$parentId], Context::createDefaultContext());

        $writtenPrices = $capturedPrices->getArrayCopy();
        static::assertCount(1, $writtenPrices);
        $container = Serialization::assertUnserializedInstanceOf(CheapestPriceContainer::class, $writtenPrices[0]);

        static::assertSame(
            ['parent' => [$parentSalesChannelId], 'variants' => [$ownVariantId => [$variantSalesChannelId]]],
            $container->getVars()['salesChannelIds']
        );
    }

    #[TestDox('The hidden closeout variants are stored next to the prices of all variants')]
    public function testUpdateStoresHiddenCloseoutVariantIds(): void
    {
        $parentId = Uuid::randomHex();
        $hiddenVariantId = Uuid::randomHex();
        $availableVariantId = Uuid::randomHex();

        $updater = $this->createMockedUpdater([], [], null, [
            $this->createDefaultRow($parentId, $parentId, self::PRICE_JSON, 2),
            $this->createDefaultRow($parentId, $hiddenVariantId, null, 0),
            $this->createDefaultRow($parentId, $availableVariantId, null, 0),
        ]);
        $this->mockHiddenCloseoutVariants([$hiddenVariantId => $parentId], [$hiddenVariantId => $parentId]);
        $capturedPrices = $this->captureWrittenCheapestPrices();

        $updater->update([$parentId], Context::createDefaultContext());

        $writtenPrices = $capturedPrices->getArrayCopy();
        static::assertCount(1, $writtenPrices);
        $container = Serialization::assertUnserializedInstanceOf(CheapestPriceContainer::class, $writtenPrices[0]);

        static::assertSame([$hiddenVariantId => true], $container->getVars()['hiddenCloseoutVariantIds']);
        static::assertSame([$hiddenVariantId, $availableVariantId], $container->getVariantIds());
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     * @param array<string, true> $expected
     */
    #[TestDox('The container is written again when the hidden closeout variants changed during the update')]
    #[DataProvider('changedHiddenCloseoutVariantsProvider')]
    public function testUpdateRepeatsWhenHiddenCloseoutVariantsChangeMeanwhile(string $parentId, string $variantId, array $before, array $after, array $expected): void
    {
        $rows = [
            $this->createDefaultRow($parentId, $parentId, self::PRICE_JSON, 1),
            $this->createDefaultRow($parentId, $variantId, null, 0),
        ];

        $prices = static::createStub(Result::class);
        $prices->method('fetchAllAssociative')->willReturn([]);
        $defaults = static::createStub(Result::class);
        $defaults->method('fetchAllAssociative')->willReturn($rows);
        $this->queryBuilder->method('executeQuery')->willReturnOnConsecutiveCalls($prices, $defaults, $prices, $defaults);
        $this->connection->method('fetchAllAssociative')->willReturn([]);
        $this->mockHiddenCloseoutVariants($before, $after, $after, $after);
        $capturedPrices = $this->captureWrittenCheapestPrices();

        $updater = new CheapestPriceUpdater($this->connection, $this->quantitySelector, static::createStub(EventDispatcherInterface::class));
        $updater->update([$parentId], Context::createDefaultContext());

        $writtenPrices = $capturedPrices->getArrayCopy();
        static::assertCount(2, $writtenPrices);
        $container = Serialization::assertUnserializedInstanceOf(CheapestPriceContainer::class, $writtenPrices[1]);
        static::assertSame($expected, $container->getHiddenCloseoutVariantIds());
    }

    public static function changedHiddenCloseoutVariantsProvider(): \Generator
    {
        $parentId = Uuid::randomHex();
        $variantId = Uuid::randomHex();

        yield 'variant is back in stock' => [$parentId, $variantId, [$variantId => $parentId], [], []];
        yield 'variant sold out' => [$parentId, $variantId, [], [$variantId => $parentId], [$variantId => true]];
    }

    #[TestDox('A container whose stored hash is unchanged is not written again')]
    public function testUnchangedContainerIsNotWrittenAgain(): void
    {
        $parentId = Uuid::randomHex();
        $priceRows = [
            $this->createPriceRow($parentId, Uuid::randomHex(), 'default', '{"cb7d2554b0ce847cd82f3ac9bd1c0dfca":{"net":16.806722689076,"gross":20,"linked":true,"currencyId":"b7d2554b0ce847cd82f3ac9bd1c0dfca"}}'),
        ];

        $prices = static::createStub(Result::class);
        $prices->method('fetchAllAssociative')->willReturn($priceRows);
        $parents = static::createStub(Result::class);
        $parents->method('fetchAllAssociative')->willReturn([]);
        $this->queryBuilder->method('executeQuery')->willReturnOnConsecutiveCalls($prices, $parents, $prices, $parents);

        $this->connection->method('fetchAllAssociative')->willReturn([]);
        $storedHashes = [];
        $this->connection->method('fetchAllKeyValue')->willReturnCallback(
            static function (string $sql) use (&$storedHashes): array {
                return str_contains($sql, 'SHA2(cheapest_price_blob, 256)') ? $storedHashes : [];
            }
        );
        $capturedPrices = $this->captureWrittenCheapestPrices();

        $updater = new CheapestPriceUpdater($this->connection, $this->quantitySelector, static::createStub(EventDispatcherInterface::class));

        $updater->update([$parentId], Context::createDefaultContext());
        static::assertCount(1, $capturedPrices);

        $storedHashes = [Uuid::fromHexToBytes($parentId) => Hasher::hash($capturedPrices->offsetGet(0), 'sha256')];
        $updater->update([$parentId], Context::createDefaultContext());

        static::assertCount(1, $capturedPrices);
    }

    public static function salesChannelVisibilityProvider(): \Generator
    {
        yield 'variant visible in two sales channels' => [[Uuid::randomHex(), Uuid::randomHex()]];
        yield 'variant without visibility rows' => [[]];
    }

    #[TestDox('Nothing is written when the stored price container and accessor are up to date')]
    #[DataProvider('productShapeProvider')]
    public function testUpdateSkipsUnchangedCheapestPriceAndAccessor(bool $withoutVariants): void
    {
        $parentId = Uuid::randomHex();
        $variantId = $withoutVariants ? $parentId : Uuid::randomHex();
        $rows = [$this->createPriceRow($parentId, $variantId, 'default', self::PRICE_JSON)];

        $firstRun = $this->runUpdateAgainstStoredState($parentId, $rows, [], [], [], static::createStub(EventDispatcherInterface::class));
        $storedPrice = $this->writtenValues($firstRun, 'cheapest_price_blob')[0];
        $storedAccessor = $this->writtenValues($firstRun, 'cheapest_price_accessor')[0];

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->never())->method('dispatch');

        $secondRun = $this->runUpdateAgainstStoredState(
            $parentId,
            $rows,
            [Uuid::fromHexToBytes($parentId) => Hasher::hash($storedPrice, 'sha256')],
            $withoutVariants ? [Uuid::fromHexToBytes($parentId) => $storedAccessor] : [],
            $withoutVariants ? [] : [['parentId' => $parentId, 'id' => Uuid::fromHexToBytes($variantId), 'accessor' => $storedAccessor, 'hasCheapestPrice' => false]],
            $dispatcher
        );

        static::assertSame([], $secondRun);
    }

    #[TestDox('A drifted accessor is repaired although the price container is unchanged')]
    public function testUpdateRepairsDriftedAccessorOfUnchangedContainer(): void
    {
        $parentId = Uuid::randomHex();
        $variantId = Uuid::randomHex();
        $rows = [$this->createPriceRow($parentId, $variantId, 'default', self::PRICE_JSON)];

        $firstRun = $this->runUpdateAgainstStoredState($parentId, $rows, [], [], [], static::createStub(EventDispatcherInterface::class));
        $storedPrice = $this->writtenValues($firstRun, 'cheapest_price_blob')[0];
        $expectedAccessor = $this->writtenValues($firstRun, 'cheapest_price_accessor')[0];

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->once())
            ->method('dispatch')
            ->with(static::callback(static fn (ProductIndexerEvent $event): bool => $event->getIds() === [$variantId]));

        $secondRun = $this->runUpdateAgainstStoredState(
            $parentId,
            $rows,
            [Uuid::fromHexToBytes($parentId) => Hasher::hash($storedPrice, 'sha256')],
            [],
            [['parentId' => $parentId, 'id' => Uuid::fromHexToBytes($variantId), 'accessor' => '{}', 'hasCheapestPrice' => false]],
            $dispatcher
        );

        static::assertSame([], $this->writtenValues($secondRun, 'cheapest_price_blob'));
        static::assertSame([$expectedAccessor], $this->writtenValues($secondRun, 'cheapest_price_accessor'));
    }

    public static function productShapeProvider(): \Generator
    {
        yield 'variant of a parent' => [false];
        yield 'product without variants' => [true];
    }

    /**
     * @param array<int, array<string, mixed>> $priceRows
     * @param array<string, string> $storedPriceHashes
     * @param array<string, string> $storedParentAccessors
     * @param list<array{parentId: string, id: string, accessor: string, hasCheapestPrice: bool}> $storedVariantAccessors
     *
     * @return list<array{sql: string, params: array<mixed>}>
     */
    private function runUpdateAgainstStoredState(
        string $parentId,
        array $priceRows,
        array $storedPriceHashes,
        array $storedParentAccessors,
        array $storedVariantAccessors,
        EventDispatcherInterface $dispatcher,
    ): array {
        $queryBuilder = static::createStub(QueryBuilder::class);
        $queryBuilder->method('setParameter')->willReturnSelf();
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('innerJoin')->willReturnSelf();
        $queryBuilder->method('leftJoin')->willReturnSelf();
        $queryBuilder->method('andWhere')->willReturnSelf();

        $prices = static::createStub(Result::class);
        $prices->method('fetchAllAssociative')->willReturn($priceRows);
        $defaults = static::createStub(Result::class);
        $defaults->method('fetchAllAssociative')->willReturn([]);
        $queryBuilder->method('executeQuery')->willReturnOnConsecutiveCalls($prices, $defaults);

        $quantitySelector = static::createStub(AbstractCheapestPriceQuantitySelector::class);
        $quantitySelector->method('add')->willReturnSelf();

        /** @var \ArrayObject<int, array{sql: string, params: array<mixed>}> $statements */
        $statements = new \ArrayObject();

        $connection = static::createStub(Connection::class);
        $connection->method('createQueryBuilder')->willReturn($queryBuilder);
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static fn (string $sql): array => str_contains($sql, 'cheapest_price_accessor') ? $storedVariantAccessors : []
        );
        $connection->method('fetchAllKeyValue')->willReturnCallback(
            static fn (string $sql): array => str_contains($sql, 'cheapest_price_accessor') ? $storedParentAccessors : $storedPriceHashes
        );
        $connection->method('transactional')->willReturnCallback(
            static fn (\Closure $closure): mixed => $closure($connection)
        );
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use ($statements): int {
                $statements->append(['sql' => $sql, 'params' => $params]);

                return 1;
            }
        );

        (new CheapestPriceUpdater($connection, $quantitySelector, $dispatcher))->update([$parentId], Context::createDefaultContext());

        return array_values($statements->getArrayCopy());
    }

    /**
     * @param list<array{sql: string, params: array<mixed>}> $statements
     *
     * @return list<string>
     */
    private function writtenValues(array $statements, string $column): array
    {
        $values = [];
        foreach ($statements as $statement) {
            if (str_contains($statement['sql'], '`' . $column . '` = CASE')) {
                $values[] = (string) $statement['params'][1];
            }
        }

        return $values;
    }

    /**
     * @param array<string, string> ...$results
     */
    private function mockHiddenCloseoutVariants(array ...$results): void
    {
        $this->connection->method('fetchAllKeyValue')->willReturnCallback(
            static function (string $sql) use (&$results): array {
                return str_contains($sql, 'is_closeout') ? array_shift($results) ?? [] : [];
            }
        );
    }

    /**
     * @return \ArrayObject<int, string>
     */
    private function captureWrittenCheapestPrices(): \ArrayObject
    {
        $writtenPrices = new \ArrayObject();
        $this->connection->method('transactional')->willReturnCallback(
            fn (\Closure $closure): mixed => $closure($this->connection)
        );
        $this->connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use ($writtenPrices): int {
                // the payload of a single-row batch is the THEN value following the CASE key
                if (str_contains($sql, '`cheapest_price_blob` = CASE')) {
                    $writtenPrices->append((string) $params[1]);
                }

                return 1;
            }
        );

        return $writtenPrices;
    }

    /**
     * @param array<int, array<string, mixed>> $dataResults
     * @param array<int, array<string, mixed>> $visibilityResults
     * @param array<int, array<string, mixed>> $defaultResults
     * @param positive-int $indexingBatchSize
     */
    private function createMockedUpdater(array $dataResults, array $visibilityResults, ?EventDispatcherInterface $dispatcher = null, array $defaultResults = [], int $indexingBatchSize = 500): CheapestPriceUpdater
    {
        $result1 = static::createStub(Result::class);
        $result1->method('fetchAllAssociative')->willReturn($dataResults);

        $result2 = static::createStub(Result::class);
        $result2->method('fetchAllAssociative')->willReturn($defaultResults);

        $this->queryBuilder->method('executeQuery')->willReturnOnConsecutiveCalls($result1, $result2);

        $this->connection->method('fetchAllAssociative')
            ->willReturnCallback(
                // the accessor pre-load query has its own row shape; only the visibility query gets rows
                static fn (string $sql): array => str_contains($sql, 'cheapest_price_accessor') ? [] : $visibilityResults
            );

        return new CheapestPriceUpdater(
            $this->connection,
            $this->quantitySelector,
            $dispatcher ?? static::createStub(EventDispatcherInterface::class),
            $indexingBatchSize
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function createPriceRow(string $parentId, string $variantId, ?string $ruleId = null, ?string $priceJson = null): array
    {
        return [
            'parent_id' => $parentId,
            'variant_id' => $variantId,
            'rule_id' => $ruleId,
            'is_ranged' => 0,
            'price' => $priceJson ?? '{}',
            'min_purchase' => 1,
            'unit_id' => null,
            'purchase_unit' => null,
            'reference_unit' => null,
            'child_count' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function createDefaultRow(string $parentId, string $variantId, ?string $priceJson, int $childCount): array
    {
        return [
            'parent_id' => $parentId,
            'variant_id' => $variantId,
            'rule_id' => null,
            'is_ranged' => 0,
            'price' => $priceJson,
            'min_purchase' => 1,
            'unit_id' => null,
            'purchase_unit' => null,
            'reference_unit' => null,
            'child_count' => $childCount,
        ];
    }
}
