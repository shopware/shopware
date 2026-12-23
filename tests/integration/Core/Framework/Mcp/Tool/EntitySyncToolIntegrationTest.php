<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\Api\Sync\SyncService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\EntitySyncTool;
use Shopware\Core\Framework\Mcp\Validation\McpWritePayloadValidator;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Tax\TaxCollection;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('framework')]
class EntitySyncToolIntegrationTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private IdsCollection $ids;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();

        $product = (new ProductBuilder($this->ids, 'p1'))
            ->price(10.00)
            ->stock(5)
            ->categories(['keep', 'remove'])
            ->build();

        static::getContainer()->get('product.repository')->create([$product], Context::createDefaultContext());
    }

    public function testDryRunChangesNothing(): void
    {
        $result = $this->tool()($this->operations());

        static::assertNull($result->error, (string) $result->error?->message);
        static::assertTrue($result->meta['dryRun']);
        static::assertIsArray($result->data);
        static::assertSame($this->expectedResults(), $this->resultsOf($result));

        static::assertNull($this->loadTax($this->ids->get('new-tax')), 'A dry run must not create the tax');
        $product = $this->loadProduct();
        static::assertSame(5, $product['stock'], 'A dry run must not update the product');
        static::assertEqualsCanonicalizing([$this->ids->get('keep'), $this->ids->get('remove')], $product['categoryIds'], 'A dry run must not remove the link');
    }

    public function testRealRunWrites(): void
    {
        $result = $this->tool()($this->operations(), false);

        static::assertNull($result->error, (string) $result->error?->message);
        static::assertFalse($result->meta['dryRun']);
        static::assertSame($this->expectedResults(), $this->resultsOf($result), 'a write reports what a dry run reported');

        static::assertSame('Sync tax', $this->loadTax($this->ids->get('new-tax')));
        $product = $this->loadProduct();
        static::assertSame(42, $product['stock']);
        static::assertSame([$this->ids->get('keep')], $product['categoryIds']);
        static::assertTrue($this->categoryExists($this->ids->get('remove')), 'Removing the link must keep the category');
    }

    public function testFailedOperationWritesNothing(): void
    {
        $operations = json_encode([
            ['entity' => 'tax', 'action' => 'upsert', 'payload' => [['id' => $this->ids->get('new-tax'), 'name' => 'Sync tax', 'taxRate' => 7]]],
            ['key' => 'broken', 'entity' => 'product', 'action' => 'upsert', 'payload' => [['id' => $this->ids->get('p1'), 'stock' => 'many']]],
        ], \JSON_THROW_ON_ERROR);

        $result = $this->tool()($operations, false);

        static::assertSame(McpToolError::VALIDATION_FAILED, $result->error?->code);
        static::assertSame('/stock', $result->error->pointer);
        static::assertSame(0, $result->error->recordIndex, 'the record is counted within its operation');
        static::assertSame('broken', $result->error->details['operation']);
        static::assertNull($this->loadTax($this->ids->get('new-tax')), 'The sync is one transaction');
    }

    public function testDalReportsNestedPrivilegesInADryRun(): void
    {
        $source = new AdminApiSource(null, null);
        $source->setPermissions(['product:update']);
        $context = new Context($source);

        $operations = json_encode([[
            'entity' => 'product',
            'action' => 'upsert',
            'payload' => [['id' => $this->ids->get('p1'), 'categories' => [['id' => $this->ids->get('new-category'), 'name' => 'New']]]],
        ]], \JSON_THROW_ON_ERROR);

        try {
            $this->tool($context)($operations);
            static::fail('The privilege the DAL denies must reach the caller.');
        } catch (MissingPrivilegeException $e) {
            // McpToolResultReferenceHandler maps it like this.
            $error = static::getContainer()->get(McpToolErrorMapper::class)->map($e);
        }

        static::assertSame(McpToolError::MISSING_PRIVILEGE, $error->code);
        static::assertContains('category:create', $error->details['privileges'] ?? []);
        static::assertFalse($this->categoryExists($this->ids->get('new-category')));
    }

    public function testAMixedBatchReportsTheOperationOfEveryRecord(): void
    {
        $dryRun = $this->tool()($this->operations());
        $write = $this->tool()($this->operations(), false);

        static::assertNull($dryRun->error, (string) $dryRun->error?->message);
        static::assertNull($write->error, (string) $write->error?->message);

        $expected = $this->expectedResults();
        static::assertContains(['entity' => 'tax', 'ids' => [$this->ids->get('new-tax')], 'operation' => 'insert'], $expected);
        static::assertContains(['entity' => 'product', 'ids' => [$this->ids->get('p1')], 'operation' => 'update'], $expected);
        static::assertSame($expected, $this->resultsOf($dryRun));
        static::assertSame($expected, $this->resultsOf($write));
        static::assertStringContainsString('inserted', (string) $dryRun->summary);
    }

    public function testAReferenceInsideTheBatchIsResolvedInTheDryRun(): void
    {
        $manufacturerId = Uuid::randomHex();
        $product = (new ProductBuilder($this->ids, 'referencing'))->price(10.00)->stock(1)->build();
        $product['manufacturerId'] = $manufacturerId;
        unset($product['manufacturer']);

        // the product comes first, the manufacturer it points at is only written by the second operation
        $operations = json_encode([
            ['key' => 'product', 'entity' => 'product', 'action' => 'upsert', 'payload' => [$product]],
            ['key' => 'manufacturer', 'entity' => 'product_manufacturer', 'action' => 'upsert', 'payload' => [['id' => $manufacturerId, 'name' => 'In the batch']]],
        ], \JSON_THROW_ON_ERROR);

        $result = $this->tool()($operations);

        static::assertNull($result->error, (string) $result->error?->message);
        static::assertContains(['entity' => 'product_manufacturer', 'ids' => [$manufacturerId], 'operation' => 'insert'], $this->resultsOf($result, ['product_manufacturer']));
        static::assertSame(0, (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM product_manufacturer WHERE id = :id', ['id' => Uuid::fromHexToBytes($manufacturerId)]), 'the dry run is rolled back');

        // a reference to nothing, neither in the batch nor stored, fails the same dry run
        $product['manufacturerId'] = Uuid::randomHex();
        $result = $this->tool()(json_encode([['key' => 'product', 'entity' => 'product', 'action' => 'upsert', 'payload' => [$product]]], \JSON_THROW_ON_ERROR));

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::REFERENCE_NOT_FOUND, $result->error->code, $result->error->message);
    }

    private function operations(): string
    {
        return json_encode([
            ['key' => 'tax', 'entity' => 'tax', 'action' => 'upsert', 'payload' => [['id' => $this->ids->get('new-tax'), 'name' => 'Sync tax', 'taxRate' => 7]]],
            ['key' => 'stock', 'entity' => 'product', 'action' => 'upsert', 'payload' => [['id' => $this->ids->get('p1'), 'stock' => 42]]],
            ['key' => 'unlink', 'entity' => 'product_category', 'action' => 'delete', 'payload' => [['productId' => $this->ids->get('p1'), 'categoryId' => $this->ids->get('remove')]]],
        ], \JSON_THROW_ON_ERROR);
    }

    /**
     * What the two writes of {@see self::operations()} do, per entity and operation.
     *
     * @return list<array{entity: string, ids: list<mixed>, operation: string}>
     */
    private function expectedResults(): array
    {
        return [
            ['entity' => 'tax', 'ids' => [$this->ids->get('new-tax')], 'operation' => 'insert'],
            ['entity' => 'product', 'ids' => [$this->ids->get('p1')], 'operation' => 'update'],
            ['entity' => 'product_category', 'ids' => [['productId' => $this->ids->get('p1'), 'categoryId' => $this->ids->get('remove')]], 'operation' => 'delete'],
        ];
    }

    /**
     * The results of the entities the tests are about: a write also reports the side entities it touched, such as
     * a product translation or the side of a link, each with its own operation.
     *
     * @param list<string> $entities
     *
     * @return list<array{entity: string, ids: list<mixed>, operation: string}>
     */
    private function resultsOf(McpToolResult $result, array $entities = ['tax', 'product', 'product_category']): array
    {
        static::assertIsArray($result->data);
        $results = $result->data['results'];
        static::assertIsArray($results);

        $mine = [];
        foreach ($results as $row) {
            if (!\is_array($row) || !\in_array($row['entity'], $entities, true)) {
                continue;
            }

            // an entity touched twice, like the product of an update that also loses a link, lists its id twice
            $mine[] = [
                'entity' => $row['entity'],
                'ids' => array_values(array_unique((array) $row['ids'], \SORT_REGULAR)),
                'operation' => (string) $row['operation'],
            ];
        }

        usort($mine, static fn (array $a, array $b): int => array_search($a['entity'], $entities, true) <=> array_search($b['entity'], $entities, true));

        return $mine;
    }

    private function tool(?Context $context = null): EntitySyncTool
    {
        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($context ?? Context::createDefaultContext());

        return new EntitySyncTool(
            static::getContainer()->get(SyncService::class),
            static::getContainer()->get(DefinitionInstanceRegistry::class),
            $contextProvider,
            static::getContainer()->get(Connection::class),
            static::getContainer()->get(McpWritePayloadValidator::class),
            static::getContainer()->get(McpToolErrorMapper::class),
        );
    }

    private function loadTax(string $id): ?string
    {
        /** @var EntityRepository<TaxCollection> $repository */
        $repository = static::getContainer()->get('tax.repository');

        return $repository->search(new Criteria([$id]), Context::createDefaultContext())->getEntities()->get($id)?->getName();
    }

    /**
     * @return array{stock: int, categoryIds: list<string>}
     */
    private function loadProduct(): array
    {
        /** @var EntityRepository<ProductCollection> $repository */
        $repository = static::getContainer()->get('product.repository');
        $criteria = (new Criteria([$this->ids->get('p1')]))->addAssociation('categories');

        $product = $repository->search($criteria, Context::createDefaultContext())->getEntities()->first();
        static::assertNotNull($product);

        return [
            'stock' => $product->getStock(),
            'categoryIds' => array_values($product->getCategories()?->getIds() ?? []),
        ];
    }

    private function categoryExists(string $id): bool
    {
        return (bool) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT 1 FROM category WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($id)],
        );
    }
}
