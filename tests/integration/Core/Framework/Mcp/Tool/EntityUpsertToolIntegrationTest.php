<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteTypeIntendException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Tool\EntityUpsertTool;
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

        $this->tool = new EntityUpsertTool($registry, $contextProvider, $this->connection, static::getContainer()->get(McpRecordExistence::class));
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
            static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
            static::assertStringContainsString('record 1', $result->error->message);
            static::assertSame([['recordIndex' => 1, 'id' => $existingId, 'problem' => 'already exists, mode "create" would overwrite it']], $result->error->details['records']);
        }

        static::assertSame('existing', $this->taxName($existingId));
        static::assertNull($this->taxName($newId), 'a mismatch must roll the whole call back');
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

        $result = ($this->tool)('tax', $payload, false, 'update');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertStringContainsString('does not exist', $result->error->message);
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

    public function testModeCreateFailsForAnExistingLinkOfAMappingEntityWithoutId(): void
    {
        $categoryId = Uuid::randomHex();
        $tagId = Uuid::randomHex();
        $context = Context::createDefaultContext();
        static::getContainer()->get('category.repository')->create([['id' => $categoryId, 'name' => 'MCP category']], $context);
        static::getContainer()->get('tag.repository')->create([['id' => $tagId, 'name' => 'MCP tag']], $context);

        $payload = json_encode(['categoryId' => $categoryId, 'tagId' => $tagId], \JSON_THROW_ON_ERROR);

        $created = ($this->tool)('category_tag', $payload, false, 'create');
        static::assertFalse($created->isError());

        $repeated = ($this->tool)('category_tag', $payload, false, 'create');
        static::assertTrue($repeated->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $repeated->error->code);
        static::assertSame([[
            'recordIndex' => 0,
            'primaryKey' => ['categoryId' => $categoryId, 'tagId' => $tagId],
            'problem' => 'already exists, mode "create" would overwrite it',
        ]], $repeated->error->details['records']);
    }

    /**
     * The DAL writes every mapping row as an insert, so it rejects mode "update" even for an existing link.
     * The tool leaves that decision to the DAL.
     */
    public function testModeUpdateOfAnExistingMappingLinkFailsInTheDalAndWritesNothing(): void
    {
        $categoryId = Uuid::randomHex();
        $tagId = Uuid::randomHex();
        static::getContainer()->get('category.repository')->create([['id' => $categoryId, 'name' => 'MCP category', 'tags' => [['id' => $tagId, 'name' => 'MCP tag']]]], Context::createDefaultContext());

        $payload = json_encode(['categoryId' => $categoryId, 'tagId' => $tagId], \JSON_THROW_ON_ERROR);

        $dryRun = ($this->tool)('category_tag', $payload, true, 'update');

        static::assertTrue($dryRun->isError());
        static::assertSame(McpToolError::TOOL_ERROR, $dryRun->error->code);
        static::assertSame(
            'Expected command for "category_tag" to be "' . UpdateCommand::class . '". (Got: ' . InsertCommand::class . ')Hint: Use POST method to create new entities.',
            $dryRun->error->message,
        );
        static::assertSame('1', (string) $this->connection->fetchOne('SELECT COUNT(*) FROM category_tag WHERE category_id = :id', ['id' => Uuid::fromHexToBytes($categoryId)]));

        $this->expectException(WriteTypeIntendException::class);
        ($this->tool)('category_tag', $payload, false, 'update');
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

    public function testModeUpdateFailsForAMissingOrIncompleteTranslationAndWritesNothing(): void
    {
        $productId = Uuid::randomHex();
        $missingProductId = Uuid::randomHex();
        $this->createProduct($productId);

        $payload = json_encode([
            ['productId' => $productId, 'languageId' => Defaults::LANGUAGE_SYSTEM, 'name' => 'renamed'],
            ['productId' => $missingProductId, 'languageId' => Defaults::LANGUAGE_SYSTEM, 'name' => 'missing'],
            ['productId' => $productId, 'name' => 'no language'],
        ], \JSON_THROW_ON_ERROR);

        foreach ([true, false] as $dryRun) {
            $result = ($this->tool)('product_translation', $payload, $dryRun, 'update');

            static::assertTrue($result->isError());
            static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
            static::assertSame([
                ['recordIndex' => 1, 'primaryKey' => ['productId' => $missingProductId, 'languageId' => Defaults::LANGUAGE_SYSTEM], 'problem' => 'does not exist, mode "update" would create it'],
                ['recordIndex' => 2, 'problem' => 'has no complete primary key (productId, languageId), mode "update" needs an existing record'],
            ], $result->error->details['records']);
        }

        static::assertSame('MCP product', $this->productName($productId), 'a mismatch must roll the whole call back');
    }

    public function testModeCreateFailsForAnExistingTranslation(): void
    {
        $productId = Uuid::randomHex();
        $this->createProduct($productId);

        $payload = json_encode(['productId' => $productId, 'languageId' => Defaults::LANGUAGE_SYSTEM, 'name' => 'overwritten'], \JSON_THROW_ON_ERROR);

        foreach ([true, false] as $dryRun) {
            $result = ($this->tool)('product_translation', $payload, $dryRun, 'create');

            static::assertTrue($result->isError());
            static::assertSame([[
                'recordIndex' => 0,
                'primaryKey' => ['productId' => $productId, 'languageId' => Defaults::LANGUAGE_SYSTEM],
                'problem' => 'already exists, mode "create" would overwrite it',
            ]], $result->error->details['records']);
        }

        static::assertSame('MCP product', $this->productName($productId));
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
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertSame([['recordIndex' => 0, 'id' => $productId, 'problem' => 'does not exist, mode "update" would create it']], $result->error->details['records']);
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
