<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as DriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Statement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductCategoryDenormalizer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ProductCategoryDenormalizer::class)]
class ProductCategoryDenormalizerTest extends TestCase
{
    /**
     * A parent write rewrites the tree of every variant that inherits its categories.
     * Other connections must never see those variants without category rows, or
     * category based product streams drop the variants that are written meanwhile.
     */
    public function testRewritesTheCategoryTreeInOneTransaction(): void
    {
        $parentId = Uuid::randomHex();
        $categoryId = Uuid::randomHex();

        $writes = $this->captureWrites(
            [
                ['product_id' => $parentId, 'paths' => '|' . Uuid::randomHex() . '|', 'ids' => $categoryId],
                ['product_id' => Uuid::randomHex(), 'paths' => '|' . Uuid::randomHex() . '|', 'ids' => $categoryId],
                ['product_id' => Uuid::randomHex(), 'paths' => '|' . Uuid::randomHex() . '|', 'ids' => $categoryId],
            ],
            static fn (ProductCategoryDenormalizer $denormalizer) => $denormalizer->update([$parentId], Context::createDefaultContext()),
            indexingBatchSize: 2
        );

        static::assertNotSame([], $writes);
        static::assertCount(3, $writes, 'Three product updates use two batches, followed by one mapping insert.');
        static::assertNotContains(null, $writes, 'The category tree was written outside of a transaction.');
        static::assertCount(1, array_unique($writes), 'The category tree was written in more than one transaction.');
    }

    public function testReplaysAllCategoryWritesWhenTransactionIsRetried(): void
    {
        $productId = Uuid::randomHex();
        $writes = $this->captureWrites(
            [['product_id' => $productId, 'paths' => '', 'ids' => Uuid::randomHex()]],
            static fn (ProductCategoryDenormalizer $denormalizer) => $denormalizer->update([$productId], Context::createDefaultContext()),
            retryFirstCommit: true,
            storedTree: [['product_id' => $productId, 'category_id' => Uuid::randomHex()]]
        );

        static::assertSame([1, 1, 1, 2, 2, 2], $writes, 'The retry must replay the delete, product update and mapping insert.');
    }

    public function testDiffsAgainstTheTreeReadAfterLockingTheProducts(): void
    {
        $productId = Uuid::randomHex();
        $keptId = Uuid::randomHex();
        $addedId = Uuid::randomHex();
        $staleId = Uuid::randomHex();

        $result = static::createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn([
            ['product_id' => $productId, 'paths' => '', 'ids' => $keptId . '|' . $addedId, 'tree' => null],
        ]);

        /** @var list<array{sql: string, params: array<mixed>}> $statements */
        $statements = [];

        $connection = $this->createMock(Connection::class);
        $connection->method('createQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($connection));
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('executeQuery')->willReturn($result);
        $connection->method('getTransactionNestingLevel')->willReturn(0);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $closure): mixed => $closure($connection));
        $connection->expects($this->once())->method('fetchAllKeyValue')->willReturn([$productId => null]);
        $connection->expects($this->exactly(2))->method('fetchAllAssociative')->willReturnOnConsecutiveCalls(
            [],
            [
                ['product_id' => $productId, 'category_id' => $keptId],
                ['product_id' => $productId, 'category_id' => $staleId],
            ],
        );
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$statements): int {
                $statements[] = ['sql' => $sql, 'params' => $params];

                return 1;
            }
        );

        (new ProductCategoryDenormalizer($connection))->update([$productId], Context::createDefaultContext());

        $deletes = array_values(array_filter($statements, static fn (array $statement): bool => str_starts_with($statement['sql'], 'DELETE')));
        $inserts = array_values(array_filter($statements, static fn (array $statement): bool => str_contains($statement['sql'], 'INTO `product_category_tree`')));

        static::assertCount(1, $deletes);
        static::assertSame([[$productId, $staleId]], self::readRemovedRows($deletes[0]['params']));

        static::assertCount(1, $inserts);
        static::assertContains(Uuid::fromHexToBytes($addedId), $inserts[0]['params']);
        static::assertNotContains(Uuid::fromHexToBytes($keptId), $inserts[0]['params']);
    }

    public function testWritesNothingWhenTheCategoriesReadAfterTheLockMatchTheStoredTree(): void
    {
        $changedId = Uuid::randomHex();
        $unchangedId = Uuid::randomHex();
        $categoryId = Uuid::randomHex();
        $tree = '["' . $categoryId . '"]';

        $result = static::createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturnOnConsecutiveCalls(
            [
                ['product_id' => $changedId, 'paths' => '', 'ids' => Uuid::randomHex(), 'tree' => $tree],
                ['product_id' => $unchangedId, 'paths' => '', 'ids' => $categoryId, 'tree' => $tree],
            ],
            [
                ['product_id' => $changedId, 'paths' => '', 'ids' => $categoryId, 'tree' => $tree],
                ['product_id' => $unchangedId, 'paths' => '', 'ids' => $categoryId, 'tree' => $tree],
            ],
        );

        /** @var list<string> $statements */
        $statements = [];

        $connection = static::createStub(Connection::class);
        $connection->method('createQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($connection));
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('executeQuery')->willReturn($result);
        $connection->method('getTransactionNestingLevel')->willReturn(0);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $closure): mixed => $closure($connection));
        $connection->method('fetchAllKeyValue')->willReturn([$changedId => $tree]);
        $connection->method('fetchAllAssociative')->willReturn([
            ['product_id' => $changedId, 'category_id' => $categoryId],
            ['product_id' => $unchangedId, 'category_id' => $categoryId],
        ]);
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql) use (&$statements): int {
                $statements[] = $sql;

                return 1;
            }
        );

        (new ProductCategoryDenormalizer($connection))->update([$changedId, $unchangedId], Context::createDefaultContext());

        static::assertSame([], $statements, 'Only the locked product is diffed again, and its categories changed back.');
    }

    /**
     * @param array<string, list<string>> $assignedCategories categories of each product after the change
     * @param array<string, list<string>> $storedCategories categories each product has tree rows for
     * @param list<string> $expectedRemovedRows every removed tree row as "product:category"
     */
    #[DataProvider('removedRowsProvider')]
    public function testDeletesOnlyTheRemovedRowsInChunks(array $assignedCategories, array $storedCategories, array $expectedRemovedRows, int $expectedStatements): void
    {
        $hexIds = [];
        foreach ($storedCategories as $product => $categories) {
            foreach ([$product, ...$categories] as $name) {
                $hexIds[$name] ??= Uuid::randomHex();
            }
        }
        $names = array_flip($hexIds);

        $mapping = [];
        $storedRows = [];
        foreach ($storedCategories as $product => $categories) {
            $assigned = array_map(static fn (string $category): string => $hexIds[$category], $assignedCategories[$product]);
            $mapping[] = ['product_id' => $hexIds[$product], 'paths' => '', 'ids' => implode('|', $assigned), 'tree' => null];

            foreach ($categories as $category) {
                $storedRows[] = ['product_id' => $hexIds[$product], 'category_id' => $hexIds[$category]];
            }
        }

        $result = static::createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn($mapping);

        /** @var list<array<mixed>> $deletes */
        $deletes = [];

        $connection = static::createStub(Connection::class);
        $connection->method('createQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($connection));
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('executeQuery')->willReturn($result);
        $connection->method('getTransactionNestingLevel')->willReturn(0);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $closure): mixed => $closure($connection));
        $connection->method('fetchAllKeyValue')->willReturn(array_fill_keys(array_column($mapping, 'product_id'), null));
        $connection->method('fetchAllAssociative')->willReturn($storedRows);
        $connection->method('executeStatement')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$deletes): int {
                if (str_starts_with($sql, 'DELETE')) {
                    $deletes[] = $params;
                }

                return 1;
            }
        );

        (new ProductCategoryDenormalizer($connection))->update(array_column($mapping, 'product_id'), Context::createDefaultContext());

        $removedRows = [];
        foreach ($deletes as $params) {
            foreach (self::readRemovedRows($params) as [$productId, $categoryId]) {
                $removedRows[] = $names[$productId] . ':' . $names[$categoryId];
            }
        }

        static::assertEqualsCanonicalizing($expectedRemovedRows, $removedRows);
        static::assertCount($expectedStatements, $deletes);
    }

    public static function removedRowsProvider(): \Generator
    {
        yield 'categories leaving the same products share one statement' => [
            ['p1' => ['kept'], 'p2' => ['kept']],
            ['p1' => ['kept', 'a', 'b'], 'p2' => ['kept', 'a', 'b']],
            ['p1:a', 'p1:b', 'p2:a', 'p2:b'],
            1,
        ];

        yield 'a category is only removed from the products that lose it' => [
            ['p1' => ['b'], 'p2' => ['a']],
            ['p1' => ['a', 'b'], 'p2' => ['a', 'b']],
            ['p1:a', 'p2:b'],
            1,
        ];

        $products = array_map(static fn (int $number): string => 'p' . $number, range(1, 251));

        yield 'a different category leaving each product shares one statement per 250 rows' => [
            array_fill_keys($products, ['kept']),
            array_combine($products, array_map(static fn (string $product): array => ['kept', $product . '-own'], $products)),
            array_map(static fn (string $product): string => $product . ':' . $product . '-own', $products),
            2,
        ];
    }

    /**
     * @param array<mixed> $params
     *
     * @return list<list<string>>
     */
    private static function readRemovedRows(array $params): array
    {
        return array_chunk(\array_slice($params, 0, -2), 2);
    }

    /**
     * @param list<array{product_id: string, paths: string, ids: string}> $mapping category mapping the read side returns per product
     * @param \Closure(ProductCategoryDenormalizer): void $action
     * @param list<array{product_id: string, category_id: string}> $storedTree tree rows already stored for the products
     * @param positive-int $indexingBatchSize
     *
     * @return list<int|null> for every write, the number of the outermost transaction it ran in, or null outside of one
     */
    private function captureWrites(array $mapping, \Closure $action, bool $retryFirstCommit = false, array $storedTree = [], int $indexingBatchSize = 500): array
    {
        $recorder = new TransactionRecorder($retryFirstCommit);

        $result = static::createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn($mapping);

        $statement = static::createStub(Statement::class);
        $statement->method('executeStatement')->willReturnCallback($recorder->write(...));

        $connection = $this->createMock(Connection::class);
        $connection->method('createQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($connection));
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('executeQuery')->willReturn($result);
        $connection->method('fetchAllAssociative')->willReturn($storedTree);
        $connection->method('fetchAllKeyValue')->willReturn(array_fill_keys(array_column($mapping, 'product_id'), null));
        $connection->method('prepare')->willReturn($statement);
        $connection->method('executeStatement')->willReturnCallback($recorder->write(...));
        $connection->method('getTransactionNestingLevel')->willReturnCallback(static fn (): int => $recorder->depth);

        // the double has to really run the closure, otherwise no write is ever reached and the test passes vacuously
        $connection->expects($this->atLeastOnce())
            ->method('transactional')
            ->willReturnCallback(static fn (\Closure $closure): mixed => $recorder->transactional($closure, $connection));

        $action(new ProductCategoryDenormalizer($connection, $indexingBatchSize));

        return $recorder->writes;
    }
}

/**
 * @internal
 */
class TransactionRecorder
{
    public int $depth = 0;

    /**
     * @var list<int|null>
     */
    public array $writes = [];

    private int $outermost = 0;

    public function __construct(private readonly bool $retryFirstCommit = false)
    {
    }

    public function transactional(\Closure $closure, Connection $connection): mixed
    {
        if ($this->depth === 0) {
            ++$this->outermost;
        }

        ++$this->depth;

        try {
            $result = $closure($connection);

            if ($this->retryFirstCommit && $this->depth === 1 && $this->outermost === 1) {
                throw new DeadlockException(new DriverException('Deadlock on commit'), null);
            }

            return $result;
        } finally {
            --$this->depth;
        }
    }

    public function write(): int
    {
        $this->writes[] = $this->depth > 0 ? $this->outermost : null;

        return 1;
    }
}
