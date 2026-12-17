<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\EntityUpsertTool;
use Shopware\Core\Framework\Mcp\Validation\McpWritePayloadValidator;
use Shopware\Core\Framework\Mcp\Write\McpRecordExistence;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class EntityUpsertToolIntegrationTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private EntityUpsertTool $tool;

    private Connection $connection;

    protected function setUp(): void
    {
        $registry = static::getContainer()->get(DefinitionInstanceRegistry::class);
        $this->connection = static::getContainer()->get(Connection::class);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn(Context::createDefaultContext());

        $this->tool = new EntityUpsertTool($registry, $contextProvider, $this->connection, static::getContainer()->get(McpWritePayloadValidator::class), static::getContainer()->get(McpRecordExistence::class), static::getContainer()->get('event_dispatcher'));
    }

    public function testDryRunAndRealUpsertReportInsertForANewRecordAndUpdateForAnExistingOne(): void
    {
        $existingId = Uuid::randomHex();
        $newId = Uuid::randomHex();
        $this->createTax($existingId, 'existing', 7.0);

        $payload = json_encode([
            ['id' => $existingId, 'name' => 'existing renamed', 'taxRate' => 7.0],
            ['id' => $newId, 'name' => 'new', 'taxRate' => 19.0],
        ], \JSON_THROW_ON_ERROR);

        $dryRun = ($this->tool)('tax', $payload, true);

        static::assertFalse($dryRun->isError());
        static::assertEquals(['insert' => [$newId], 'update' => [$existingId]], $this->idsByOperation($dryRun->data, 'tax'));
        static::assertSame('existing', $this->taxName($existingId), 'the dry run must not persist the rename');
        static::assertNull($this->taxName($newId), 'the dry run must not persist the new record');

        $written = ($this->tool)('tax', $payload, false);

        static::assertFalse($written->isError());
        static::assertEquals(['insert' => [$newId], 'update' => [$existingId]], $this->idsByOperation($written->data, 'tax'));
        static::assertSame('existing renamed', $this->taxName($existingId));
        static::assertSame('new', $this->taxName($newId));
    }

    public function testModeCreateFailsForAnExistingRecordAndWritesNothing(): void
    {
        $existingId = Uuid::randomHex();
        $newId = Uuid::randomHex();
        $this->createTax($existingId, 'existing', 7.0);

        $payload = json_encode([
            ['id' => $newId, 'name' => 'new', 'taxRate' => 19.0],
            ['id' => $existingId, 'name' => 'overwritten', 'taxRate' => 7.0],
        ], \JSON_THROW_ON_ERROR);

        foreach ([true, false] as $dryRun) {
            $result = ($this->tool)('tax', $payload, $dryRun, 'create');

            static::assertTrue($result->isError());
            $this->assertModeMismatch($result, 'create', 'tax', \sprintf('the tax %s at record 1', $existingId), '/1', ['id' => $existingId]);
        }

        static::assertSame('existing', $this->taxName($existingId));
        static::assertNull($this->taxName($newId), 'a failed mode must write no record of the call');
    }

    public function testModeUpdateFailsForAMissingRecordAndWritesNothing(): void
    {
        $existingId = Uuid::randomHex();
        $missingId = Uuid::randomHex();
        $this->createTax($existingId, 'existing', 7.0);

        $payload = json_encode([
            ['id' => $existingId, 'name' => 'renamed', 'taxRate' => 7.0],
            ['id' => $missingId, 'name' => 'missing', 'taxRate' => 19.0],
        ], \JSON_THROW_ON_ERROR);

        foreach ([true, false] as $dryRun) {
            $result = ($this->tool)('tax', $payload, $dryRun, 'update');

            static::assertTrue($result->isError());
            $this->assertModeMismatch($result, 'update', 'tax', \sprintf('the tax %s at record 1', $missingId), '/1', ['id' => $missingId]);
        }

        static::assertSame('existing', $this->taxName($existingId));
        static::assertNull($this->taxName($missingId));
    }

    public function testModeCreateAndModeUpdateSucceedWhenTheStoredDataMatches(): void
    {
        $existingId = Uuid::randomHex();
        $newId = Uuid::randomHex();
        $this->createTax($existingId, 'existing', 7.0);

        $created = ($this->tool)('tax', json_encode(['id' => $newId, 'name' => 'new', 'taxRate' => 19.0], \JSON_THROW_ON_ERROR), false, 'create');
        static::assertFalse($created->isError());
        static::assertSame(['insert' => [$newId]], $this->idsByOperation($created->data, 'tax'));

        $updated = ($this->tool)('tax', json_encode(['id' => $existingId, 'name' => 'renamed', 'taxRate' => 7.0], \JSON_THROW_ON_ERROR), false, 'update');
        static::assertFalse($updated->isError());
        static::assertSame(['update' => [$existingId]], $this->idsByOperation($updated->data, 'tax'));
        static::assertSame('renamed', $this->taxName($existingId));
    }

    public function testModeCreateOfAnExistingLinkOfAMappingEntitySucceedsAndReportsItAsUpdate(): void
    {
        $categoryId = Uuid::randomHex();
        $tagId = Uuid::randomHex();
        $context = Context::createDefaultContext();
        static::getContainer()->get('category.repository')->create([['id' => $categoryId, 'name' => 'MCP category']], $context);
        static::getContainer()->get('tag.repository')->create([['id' => $tagId, 'name' => 'MCP tag']], $context);

        $payload = json_encode(['categoryId' => $categoryId, 'tagId' => $tagId], \JSON_THROW_ON_ERROR);

        $created = ($this->tool)('category_tag', $payload, false, 'create');
        static::assertFalse($created->isError());
        static::assertEquals(['insert' => [['categoryId' => $categoryId, 'tagId' => $tagId]]], $this->idsByOperation($created->data, 'category_tag'));

        // The DAL always builds an insert for a link and writes it with ON DUPLICATE KEY UPDATE.
        foreach ([true, false] as $dryRun) {
            $repeated = ($this->tool)('category_tag', $payload, $dryRun, 'create');

            static::assertFalse($repeated->isError(), $repeated->error->message ?? '');
            static::assertEquals(['update' => [['categoryId' => $categoryId, 'tagId' => $tagId]]], $this->idsByOperation($repeated->data, 'category_tag'));
        }
    }

    public function testModeUpdateFailsForAnExistingLinkOfAMappingEntity(): void
    {
        $categoryId = Uuid::randomHex();
        $tagId = Uuid::randomHex();
        $context = Context::createDefaultContext();
        static::getContainer()->get('category.repository')->create([['id' => $categoryId, 'name' => 'MCP category', 'tags' => [['id' => $tagId, 'name' => 'MCP tag']]]], $context);

        $payload = json_encode(['categoryId' => $categoryId, 'tagId' => $tagId], \JSON_THROW_ON_ERROR);

        foreach ([true, false] as $dryRun) {
            $result = ($this->tool)('category_tag', $payload, $dryRun, 'update');

            static::assertTrue($result->isError());
            static::assertNotNull($result->error);
            static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
            static::assertSame(
                \sprintf('Nothing was written, mode "update" cannot write the category_tag with categoryId %s and tagId %s at record 0: a link of a mapping entity cannot be updated. Use mode "create" or "upsert" to add it, or shopware-entity-delete to remove it.', $categoryId, $tagId),
                $result->error->message,
            );
            static::assertSame(
                ['errorCode' => 'FRAMEWORK__WRITE_TYPE_INTEND_ERROR', 'entity' => 'category_tag', 'path' => '/0', 'primaryKey' => ['categoryId' => $categoryId, 'tagId' => $tagId]],
                $result->error->details,
            );
        }
    }

    public function testModeUpdateMatchesATranslationByItsPrimaryKey(): void
    {
        $productId = Uuid::randomHex();
        $this->createProduct($productId);

        $payload = json_encode(['productId' => $productId, 'languageId' => Defaults::LANGUAGE_SYSTEM, 'name' => 'renamed'], \JSON_THROW_ON_ERROR);

        $dryRun = ($this->tool)('product_translation', $payload, true, 'update');
        static::assertFalse($dryRun->isError());
        static::assertSame('MCP product', $this->productName($productId), 'the dry run must not persist the rename');

        $written = ($this->tool)('product_translation', $payload, false, 'update');
        static::assertFalse($written->isError());
        static::assertSame('renamed', $this->productName($productId));
    }

    public function testModeCreateChecksTheVersionOfTheRecordInsteadOfTheLiveVersion(): void
    {
        $productId = Uuid::randomHex();
        $this->createProduct($productId);
        $versionId = $this->createDraftVersion();

        $payload = json_encode(['id' => $productId, 'versionId' => $versionId] + $this->productData(), \JSON_THROW_ON_ERROR);

        $result = ($this->tool)('product', $payload, true, 'create');

        static::assertFalse($result->isError(), 'the product exists only live, so creating it in the draft version must pass');
    }

    public function testModeCreateDoesNotTreatTheSameIdInAnotherVersionAsARepeat(): void
    {
        $productId = Uuid::randomHex();
        $versionId = $this->createDraftVersion();

        $payload = json_encode([
            ['id' => $productId] + $this->productData(),
            ['id' => $productId, 'versionId' => $versionId] + $this->productData(),
        ], \JSON_THROW_ON_ERROR);

        $result = ($this->tool)('product', $payload, true, 'create');

        static::assertFalse($result->isError(), 'the two records go to different versions, so neither overwrites the other');
    }

    public function testModeUpdateAcceptsARecordThatExistsOnlyInTheVersionOfThePayload(): void
    {
        $productId = Uuid::randomHex();
        $versionId = $this->createDraftVersion();
        $this->createProduct($productId, Context::createDefaultContext()->createWithVersionId($versionId));

        $payload = json_encode(['id' => $productId, 'versionId' => $versionId, 'stock' => 5], \JSON_THROW_ON_ERROR);

        $result = ($this->tool)('product', $payload, true, 'update');

        static::assertFalse($result->isError(), 'the product exists in the draft version, so updating it there must pass');
    }

    public function testModeUpdateRejectsARecordThatExistsOnlyLiveWhenThePayloadNamesADraftVersion(): void
    {
        $productId = Uuid::randomHex();
        $this->createProduct($productId);
        $versionId = $this->createDraftVersion();

        $payload = json_encode(['id' => $productId, 'versionId' => $versionId, 'stock' => 5], \JSON_THROW_ON_ERROR);

        $result = ($this->tool)('product', $payload, true, 'update');

        static::assertTrue($result->isError());
        $this->assertModeMismatch($result, 'update', 'product', \sprintf('the product %s at record 0', $productId), '/0', ['id' => $productId]);
    }

    public function testModeUpdateChecksTheFullPrimaryKeyOfAnEntityWithoutId(): void
    {
        $productId = Uuid::randomHex();
        $this->createProduct($productId);

        $existing = json_encode(['productId' => $productId, 'languageId' => Defaults::LANGUAGE_SYSTEM, 'name' => 'renamed'], \JSON_THROW_ON_ERROR);
        $updated = ($this->tool)('product_translation', $existing, true, 'update');
        static::assertFalse($updated->isError(), 'the translation exists, so updating it must pass');

        $missingLanguageId = $this->connection->fetchOne('SELECT LOWER(HEX(`id`)) FROM `language` WHERE `id` != :id', ['id' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)]);
        static::assertIsString($missingLanguageId);
        $missing = json_encode(['productId' => $productId, 'languageId' => $missingLanguageId, 'name' => 'new'], \JSON_THROW_ON_ERROR);
        $result = ($this->tool)('product_translation', $missing, true, 'update');

        static::assertTrue($result->isError());
        $this->assertModeMismatch(
            $result,
            'update',
            'product_translation',
            \sprintf('the product_translation with productId %s and languageId %s at record 0', $productId, $missingLanguageId),
            '/0',
            ['productId' => $productId, 'languageId' => $missingLanguageId],
        );
    }

    public function testReportsAnExistingLinkOfANestedManyToManyAssociationAsUpdate(): void
    {
        $productId = Uuid::randomHex();
        $linkedId = Uuid::randomHex();
        $newLinkId = Uuid::randomHex();
        $context = Context::createDefaultContext();
        static::getContainer()->get('category.repository')->create([
            ['id' => $linkedId, 'name' => 'linked'],
            ['id' => $newLinkId, 'name' => 'not linked yet'],
        ], $context);
        static::getContainer()->get('product.repository')->create([['id' => $productId, 'categories' => [['id' => $linkedId]]] + $this->productData()], $context);

        $payload = json_encode(['id' => $productId, 'categories' => [['id' => $linkedId], ['id' => $newLinkId]]], \JSON_THROW_ON_ERROR);

        foreach ([true, false] as $dryRun) {
            $result = ($this->tool)('product', $payload, $dryRun);

            static::assertFalse($result->isError());
            static::assertEquals(
                ['insert' => [$newLinkId], 'update' => [$linkedId]],
                $this->categoryIdsByOperation($result->data),
                \sprintf('dryRun=%s', $dryRun ? 'true' : 'false'),
            );
        }
    }

    public function testModeCreateFailsForANestedRecordOfTheSameEntityThatExists(): void
    {
        $parentId = Uuid::randomHex();
        $variantId = Uuid::randomHex();
        $this->createProduct($parentId);

        $payload = json_encode(['id' => $variantId, 'productNumber' => Uuid::randomHex(), 'stock' => 1, 'parent' => ['id' => $parentId]], \JSON_THROW_ON_ERROR);

        foreach ([true, false] as $dryRun) {
            $result = ($this->tool)('product', $payload, $dryRun, 'create');

            static::assertTrue($result->isError());
            $this->assertModeMismatch($result, 'create', 'product', \sprintf('the nested product %s at /0/parent of record 0', $parentId), '/0/parent', ['id' => $parentId]);
        }

        static::assertFalse($this->productExists($variantId));
    }

    public function testModeUpdateFailsForANestedRecordOfTheSameEntityThatDoesNotExist(): void
    {
        $parentId = Uuid::randomHex();
        $variantId = Uuid::randomHex();
        $this->createProduct($parentId);

        $payload = json_encode(['id' => $parentId, 'children' => [['id' => $variantId, 'productNumber' => Uuid::randomHex(), 'stock' => 1]]], \JSON_THROW_ON_ERROR);

        foreach ([true, false] as $dryRun) {
            $result = ($this->tool)('product', $payload, $dryRun, 'update');

            static::assertTrue($result->isError());
            $this->assertModeMismatch($result, 'update', 'product', \sprintf('the nested product %s at /0/children/0 of record 0', $variantId), '/0/children/0', ['id' => $variantId]);
        }

        static::assertFalse($this->productExists($variantId));
    }

    /**
     * The tool names the record the DAL rejected with its WriteTypeIntendException.
     *
     * @param array<string, string> $primaryKey
     */
    private function assertModeMismatch(McpToolResult $result, string $mode, string $entity, string $record, string $path, array $primaryKey): void
    {
        static::assertNotNull($result->error);
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertSame(
            \sprintf(
                'Nothing was written, mode "%s" does not match the stored data: %s %s. The mode applies to every %s in the payload, nested ones included. Use mode "upsert" to accept either.',
                $mode,
                $record,
                $mode === 'create' ? 'already exists, mode "create" would overwrite it' : 'does not exist, mode "update" would create it',
                $entity,
            ),
            $result->error->message,
        );
        static::assertSame(
            ['errorCode' => 'FRAMEWORK__WRITE_TYPE_INTEND_ERROR', 'entity' => $entity, 'path' => $path, 'primaryKey' => $primaryKey],
            $result->error->details,
        );
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<string, list<string>>
     */
    private function categoryIdsByOperation(array $data): array
    {
        $result = [];
        foreach ($data as $row) {
            if ($row['entity'] === 'product_category') {
                $ids = array_map(static fn (array $key): string => $key['categoryId'], $row['ids']);
                sort($ids);
                $result[$row['operation']] = $ids;
            }
        }

        return $result;
    }

    private function productExists(string $id): bool
    {
        return $this->connection->fetchOne('SELECT 1 FROM `product` WHERE `id` = :id', ['id' => Uuid::fromHexToBytes($id)]) !== false;
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<string, list<string>>
     */
    private function idsByOperation(array $data, string $entity): array
    {
        $result = [];
        foreach ($data as $row) {
            if ($row['entity'] === $entity) {
                $result[$row['operation']] = $row['ids'];
            }
        }

        return $result;
    }

    private function createTax(string $id, string $name, float $rate): void
    {
        $result = ($this->tool)('tax', json_encode(['id' => $id, 'name' => $name, 'taxRate' => $rate], \JSON_THROW_ON_ERROR), false);
        static::assertFalse($result->isError());
    }

    private function taxName(string $id): ?string
    {
        $name = $this->connection->fetchOne('SELECT `name` FROM `tax` WHERE `id` = :id', ['id' => Uuid::fromHexToBytes($id)]);

        return $name === false ? null : (string) $name;
    }

    private function productName(string $productId): ?string
    {
        $name = $this->connection->fetchOne(
            'SELECT `name` FROM `product_translation` WHERE `product_id` = :id AND `product_version_id` = :version AND `language_id` = :language',
            ['id' => Uuid::fromHexToBytes($productId), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION), 'language' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)],
        );

        return $name === false ? null : (string) $name;
    }

    private function createProduct(string $id, ?Context $context = null): void
    {
        static::getContainer()->get('product.repository')->create([['id' => $id] + $this->productData()], $context ?? Context::createDefaultContext());
    }

    /**
     * Returns a draft version that does not contain the products of a test, by versioning an unrelated product.
     */
    private function createDraftVersion(): string
    {
        $productId = Uuid::randomHex();
        $this->createProduct($productId);

        return static::getContainer()->get('product.repository')->createVersion($productId, Context::createDefaultContext());
    }

    /**
     * @return array<string, mixed>
     */
    private function productData(): array
    {
        return [
            'productNumber' => Uuid::randomHex(),
            'stock' => 1,
            'name' => 'MCP product',
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10.0, 'net' => 10.0, 'linked' => false]],
            'tax' => ['name' => 'MCP tax', 'taxRate' => 19.0],
        ];
    }
}
