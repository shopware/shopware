<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Category\Aggregate\CategoryTag\CategoryTagDefinition;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\Tool\EntityUpsertTool;
use Shopware\Core\Framework\Mcp\Validation\McpWritePayloadValidator;
use Shopware\Core\Framework\Mcp\Write\McpRecordExistence;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Tag\TagDefinition;
use Shopware\Core\System\Tax\TaxDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(EntityUpsertTool::class)]
class EntityUpsertToolTest extends TestCase
{
    public function testAllowsCreateOnlyWithoutUpdatePermission(): void
    {
        $source = new AdminApiSource(null, null);
        $source->setPermissions(['product:read', 'product:create']);
        $context = new Context($source, [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);

        $events = static::createStub(EntityWrittenContainerEvent::class);
        $events->method('getEvents')->willReturn(new NestedEventCollection([]));

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())->method('upsert')->willReturn($events);

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getRepository')->willReturn($repository);
        $registry->method('getByEntityName')->willReturn($this->definition());

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($context);

        $tool = new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class), $this->validator(), new McpRecordExistence($registry, static::createStub(Connection::class)));
        // Payload without id — only create privilege needed
        $result = ($tool)('product', '{"name": "Test"}', false);

        static::assertFalse($result->isError());
    }

    public function testAllowsUpdateOnlyWithoutCreatePermission(): void
    {
        $source = new AdminApiSource(null, null);
        $source->setPermissions(['product:read', 'product:update']);
        $context = new Context($source, [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);

        $events = static::createStub(EntityWrittenContainerEvent::class);
        $events->method('getEvents')->willReturn(new NestedEventCollection([]));

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())->method('upsert')->willReturn($events);

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getRepository')->willReturn($repository);
        $registry->method('getByEntityName')->willReturn($this->definition());

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($context);

        $tool = new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class), $this->validator(), new McpRecordExistence($registry, static::createStub(Connection::class)));
        // Payload with id — only update privilege needed
        $result = ($tool)('product', '{"id": "' . Defaults::CURRENCY . '", "name": "Test"}', false);

        static::assertFalse($result->isError());
    }

    public function testReturnsErrorForNonArrayPayload(): void
    {
        $tool = $this->createTool();
        $result = ($tool)('product', '"just a string"');

        static::assertTrue($result->isError());
        static::assertStringContainsString('"payload"', $result->error->message);
        static::assertStringContainsString('must be a JSON object or array', $result->error->message);
    }

    public function testNormalizesObjectPayloadToList(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())
            ->method('upsert')
            ->with(static::callback(fn (array $data): bool => \array_is_list($data) && \count($data) === 1));

        $tool = $this->createTool($repository);
        $result = ($tool)('product', '{"name": "Test"}', false);

        static::assertFalse($result->isError());
    }

    public function testDryRunRollsBackAndReturnsWriteResult(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('rollBack');

        $writeResult = new EntityWriteResult('abc', [], 'product', EntityWriteResult::OPERATION_INSERT);
        $writtenEvent = new EntityWrittenEvent('product', [$writeResult], Context::createDefaultContext());
        $events = static::createStub(EntityWrittenContainerEvent::class);
        $events->method('getEvents')->willReturn(new NestedEventCollection([$writtenEvent]));

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())->method('upsert')->willReturn($events);

        $tool = $this->createTool($repository, $connection);
        $result = ($tool)('product', '[{"name": "Test"}]', true);

        static::assertFalse($result->isError());
        static::assertTrue($result->meta['dryRun']);
        static::assertSame('product', $result->data[0]['entity']);
        static::assertSame(['abc'], $result->data[0]['ids']);
    }

    public function testDryRunRollsBackAndRethrowsWhenUpsertThrows(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('rollBack');

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())->method('upsert')->willThrowException(new \RuntimeException('Constraint violation'));

        $tool = $this->createTool($repository, $connection);

        $this->expectExceptionObject(new \RuntimeException('Constraint violation'));

        ($tool)('product', '[{"name": "Test"}]', true);
    }

    public function testRealUpsertDoesNotRollBack(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('beginTransaction');
        $connection->expects($this->never())->method('rollBack');

        $events = static::createStub(EntityWrittenContainerEvent::class);
        $events->method('getEvents')->willReturn(new NestedEventCollection());

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())->method('upsert')->willReturn($events);

        $tool = $this->createTool($repository, $connection);
        $result = ($tool)('product', '{"name": "Test"}', false);

        static::assertFalse($result->isError());
        static::assertFalse($result->meta['dryRun']);
    }

    #[DataProvider('dryRunProvider')]
    public function testAnUnknownFieldFailsTheCallBeforeAnythingIsWritten(bool $dryRun): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('beginTransaction');

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('upsert');

        $tool = $this->createTool($repository, $connection);
        $result = ($tool)('product', '[{"name": "Test"}, {"nmae": "Typo"}]', $dryRun);

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::UNKNOWN_FIELD, $result->error->code);
        static::assertSame('/nmae', $result->error->pointer);
        static::assertSame(1, $result->error->recordIndex);
        static::assertSame(['suggestion' => 'name'], $result->error->details);
    }

    #[DataProvider('dryRunProvider')]
    public function testAReadOnlyFieldFailsTheCall(bool $dryRun): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('upsert');

        $tool = $this->createTool($repository);
        $result = ($tool)('product', '{"name": "Test", "updatedAt": "2026-01-01T00:00:00+00:00"}', $dryRun);

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::READ_ONLY_FIELD, $result->error->code);
        static::assertSame('/updatedAt', $result->error->pointer);
        static::assertSame(0, $result->error->recordIndex);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function dryRunProvider(): iterable
    {
        yield 'dry run' => [true];
        yield 'write' => [false];
    }

    public function testUnknownEntityReturnsError(): void
    {
        $registry = $this->createMock(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(false);
        $registry->expects($this->never())->method('getRepository');

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn(Context::createDefaultContext());

        $tool = new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class), $this->validator(), new McpRecordExistence($registry, static::createStub(Connection::class)));
        $result = ($tool)('unknown_entity', '{"name": "Test"}');

        static::assertTrue($result->isError());
        static::assertStringContainsString('unknown_entity', $result->error->message);
        static::assertStringContainsString('shopware://entities', $result->error->message);
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
    }

    public function testReportsTheOperationOfEveryRecord(): void
    {
        $events = static::createStub(EntityWrittenContainerEvent::class);
        $events->method('getEvents')->willReturn(new NestedEventCollection([
            new EntityWrittenEvent('product', [
                new EntityWriteResult('a', [], 'product', EntityWriteResult::OPERATION_INSERT),
                new EntityWriteResult('b', [], 'product', EntityWriteResult::OPERATION_UPDATE),
                new EntityWriteResult('c', [], 'product', EntityWriteResult::OPERATION_INSERT),
            ], Context::createDefaultContext()),
        ]));

        $repository = static::createStub(EntityRepository::class);
        $repository->method('upsert')->willReturn($events);

        $result = ($this->createTool($repository))('product', '[{"name": "A"}, {"id": "b"}, {"name": "C"}]', false);

        static::assertFalse($result->isError());
        static::assertSame([
            ['entity' => 'product', 'ids' => ['a', 'c'], 'operation' => 'insert'],
            ['entity' => 'product', 'ids' => ['b'], 'operation' => 'update'],
        ], $result->data);
    }

    public function testRejectsAnUnknownMode(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('upsert');

        $result = ($this->createTool($repository))('product', '{"name": "Test"}', false, 'replace');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertStringContainsString('Unknown mode "replace"', $result->error->message);
    }

    public function testModeCreateFailsWhenARecordExists(): void
    {
        $id = Uuid::randomHex();

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('create');

        $result = ($this->createTool($repository, stored: [$id]))('product', json_encode([['id' => $id, 'name' => 'Test']], \JSON_THROW_ON_ERROR), false, 'create');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertStringContainsString('record 0 already exists', $result->error->message);
        static::assertSame(0, $result->error->details['records'][0]['recordIndex']);
    }

    public function testModeCreateFailsWhenAnIdRepeatsInThePayload(): void
    {
        $id = Uuid::randomHex();

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('create');

        $payload = json_encode([['id' => $id, 'name' => 'A'], ['id' => $id, 'name' => 'B']], \JSON_THROW_ON_ERROR);
        $result = ($this->createTool($repository))('product', $payload, false, 'create');

        static::assertTrue($result->isError());
        static::assertStringContainsString('record 1 repeats the id of record 0', $result->error->message);
    }

    public function testModeCreateWritesRecordsWithoutAnIdAndWithAnUnusedId(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('upsert');
        $repository->expects($this->once())->method('create')->willReturn(static::createStub(EntityWrittenContainerEvent::class));

        $payload = json_encode([['name' => 'A'], ['id' => Uuid::randomHex(), 'name' => 'B']], \JSON_THROW_ON_ERROR);
        $result = ($this->createTool($repository))('product', $payload, false, 'create');

        static::assertFalse($result->isError());
    }

    public function testModeUpdateFailsForAMissingRecordAndForARecordWithoutId(): void
    {
        $existing = Uuid::randomHex();
        $missing = Uuid::randomHex();

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('update');

        $payload = json_encode([['id' => $existing, 'name' => 'A'], ['name' => 'B'], ['id' => $missing, 'name' => 'C']], \JSON_THROW_ON_ERROR);
        $result = ($this->createTool($repository, stored: [$existing]))('product', $payload, false, 'update');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertSame([1, 2], array_column($result->error->details['records'], 'recordIndex'));
        static::assertStringContainsString('record 1 has no id', $result->error->message);
        static::assertStringContainsString('record 2 does not exist', $result->error->message);
    }

    public function testModeCheckRejectsAnIdInUppercaseBecauseTheDalStoresLowercaseHex(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('create');

        $result = ($this->createTool($repository, stored: null))('product', json_encode([['id' => strtoupper(Uuid::randomHex()), 'name' => 'A']], \JSON_THROW_ON_ERROR), false, 'create');

        static::assertTrue($result->isError());
        static::assertStringContainsString('record 0 has an id that is not a UUID', $result->error->message);
    }

    public function testModeUpdateRejectsAnIdThatIsNotAUuid(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('update');

        $result = ($this->createTool($repository, stored: null))('product', '{"id": "nope"}', false, 'update');

        static::assertTrue($result->isError());
        static::assertStringContainsString('not a UUID', $result->error->message);
    }

    public function testModeUpdateWritesWithoutAnOuterTransactionWhenAllRecordsExist(): void
    {
        $id = Uuid::randomHex();

        // The DAL commits its own write before it dispatches the written events, an outer transaction would dispatch them too early.
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('transactional');
        $connection->expects($this->never())->method('beginTransaction');

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('upsert');
        $repository->expects($this->once())->method('update')->willReturn(static::createStub(EntityWrittenContainerEvent::class));

        $result = ($this->createTool($repository, $connection, stored: [$id]))('product', json_encode(['id' => $id, 'name' => 'A'], \JSON_THROW_ON_ERROR), false, 'update');

        static::assertFalse($result->isError());
    }

    public function testDryRunChecksTheModeInsideTheRolledBackTransaction(): void
    {
        $id = Uuid::randomHex();

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('rollBack');
        $connection->expects($this->never())->method('transactional');

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('create');

        $result = ($this->createTool($repository, $connection, stored: [$id]))('product', json_encode(['id' => $id, 'name' => 'A'], \JSON_THROW_ON_ERROR), true, 'create');

        static::assertTrue($result->isError());
        static::assertStringContainsString('already exists', $result->error->message);
    }

    public function testModeCreateFailsForAnExistingOrRepeatedLinkOfAMappingEntity(): void
    {
        $category = Uuid::randomHex();
        $existingTag = Uuid::randomHex();
        $newTag = Uuid::randomHex();

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('create');

        $payload = json_encode([
            ['categoryId' => $category, 'tagId' => $newTag],
            ['categoryId' => $category, 'tagId' => $existingTag],
            ['categoryId' => $category, 'tagId' => $newTag],
        ], \JSON_THROW_ON_ERROR);
        $result = ($this->createTool($repository, definition: $this->categoryTagDefinition(), stored: [$category . '|' . $existingTag]))('category_tag', $payload, false, 'create');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertSame([
            ['recordIndex' => 1, 'primaryKey' => ['categoryId' => $category, 'categoryVersionId' => Defaults::LIVE_VERSION, 'tagId' => $existingTag], 'problem' => 'already exists, mode "create" would overwrite it'],
            ['recordIndex' => 2, 'primaryKey' => ['categoryId' => $category, 'categoryVersionId' => Defaults::LIVE_VERSION, 'tagId' => $newTag], 'problem' => 'repeats the primary key of record 0, mode "create" would overwrite it'],
        ], $result->error->details['records']);
    }

    public function testModeCreateLeavesAnIncompleteLinkOfAMappingEntityToTheDal(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())->method('create')->willReturn(static::createStub(EntityWrittenContainerEvent::class));

        $payload = json_encode([['categoryId' => Uuid::randomHex()], ['categoryId' => Uuid::randomHex(), 'tagId' => 'abc'], 'no record'], \JSON_THROW_ON_ERROR);
        $result = ($this->createTool($repository, definition: $this->categoryTagDefinition(), stored: null))('category_tag', $payload, false, 'create');

        static::assertFalse($result->isError());
    }

    public function testKeepsTheRequestContextWithoutEnablingInheritance(): void
    {
        $requestContext = Context::createDefaultContext();
        $seen = [];

        $repository = static::createStub(EntityRepository::class);
        $repository->method('getDefinition')->willReturn($this->taxDefinition());
        $repository->method('upsert')->willReturnCallback(static function (array $data, Context $context) use (&$seen): void {
            $seen[] = $context;

            throw new \RuntimeException('stop after capturing the context');
        });

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getRepository')->willReturn($repository);
        $registry->method('getByEntityName')->willReturn($this->taxDefinition());

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($requestContext);

        try {
            (new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class), $this->validator(), new McpRecordExistence($registry, static::createStub(Connection::class))))('tax', '{"name":"x"}', false);
        } catch (\RuntimeException) {
        }

        static::assertSame([$requestContext], $seen);
        static::assertFalse($requestContext->considerInheritance());
    }

    public function testAnUnknownEntityNamesTheEntityTheCallerMeant(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [ProductDefinition::class, ProductManufacturerDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn(Context::createDefaultContext());

        $tool = new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class), $this->validator(), new McpRecordExistence($registry, static::createStub(Connection::class)));
        $result = ($tool)('manufacturer', '{"name": "Acme"}');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertStringContainsString('Did you mean "product_manufacturer"?', $result->error->message);
        static::assertSame(['suggestion' => 'product_manufacturer'], $result->error->details);
    }

    /**
     * The DAL writes every mapping row as an insert, so its update() fails for any row. The tool refuses the mode
     * before it looks anything up or writes, for a stored link as for an incomplete one.
     */
    public function testModeUpdateOfAMappingEntityIsRefusedWithoutALookupOrAWrite(): void
    {
        $category = Uuid::randomHex();
        $tag = Uuid::randomHex();

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('update');
        $repository->expects($this->never())->method('upsert');

        $payload = json_encode([['categoryId' => $category, 'tagId' => $tag], ['categoryId' => $category]], \JSON_THROW_ON_ERROR);
        $result = ($this->createTool($repository, definition: $this->categoryTagDefinition(), stored: null))('category_tag', $payload, false, 'update');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertStringStartsWith('Entity "category_tag" is a mapping', $result->error->message);
    }

    /**
     * @param (MockObject&EntityRepository<EntityCollection<Entity>>)|(Stub&EntityRepository<EntityCollection<Entity>>)|null $repository
     * @param list<string>|null $stored the keys the existence lookup finds, joined with `|`; null expects no lookup
     */
    private function createTool(?EntityRepository $repository = null, ?Connection $connection = null, ?EntityDefinition $definition = null, ?array $stored = []): EntityUpsertTool
    {
        if ($repository === null) {
            $repository = static::createStub(EntityRepository::class);
            $events = static::createStub(EntityWrittenContainerEvent::class);
            $events->method('getEvents')->willReturn(new NestedEventCollection());
            $repository->method('upsert')->willReturn($events);
        }

        if ($connection === null) {
            $connection = static::createStub(Connection::class);
            $connection->method('transactional')->willReturnCallback(static fn (\Closure $callback): mixed => $callback());
        }

        if ($repository instanceof Stub) {
            $repository->method('getDefinition')->willReturn($definition ?? $this->taxDefinition());
        }

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getRepository')->willReturn($repository);
        $registry->method('getByEntityName')->willReturn($definition ?? $this->definition());

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn(Context::createDefaultContext());

        if ($stored === null) {
            $lookup = $this->createMock(EntityRepository::class);
            $lookup->expects($this->never())->method('searchIds');
        } else {
            $lookup = static::createStub(EntityRepository::class);
            $lookup->method('searchIds')->willReturnCallback(static function (Criteria $criteria, Context $context) use ($stored): IdSearchResult {
                $fields = self::searchedFields($criteria);
                $data = [];
                foreach ($stored as $key) {
                    $data[$key] = ['primaryKey' => \count($fields) === 1 ? $key : array_combine($fields, explode('|', $key)), 'data' => []];
                }

                return new IdSearchResult(\count($data), $data, $criteria, $context);
            });
        }

        $lookupRegistry = static::createStub(DefinitionInstanceRegistry::class);
        $lookupRegistry->method('getRepository')->willReturn($lookup);

        return new EntityUpsertTool($registry, $contextProvider, $connection, $this->validator(), new McpRecordExistence($lookupRegistry, static::createStub(Connection::class)));
    }

    private function validator(): McpWritePayloadValidator
    {
        return new McpWritePayloadValidator(new McpToolErrorMapper(static::createStub(LoggerInterface::class), static::createStub(DefinitionInstanceRegistry::class)), new McpRecordExistence(static::createStub(DefinitionInstanceRegistry::class), static::createStub(Connection::class)));
    }

    private function definition(): EntityDefinition
    {
        /** @phpstan-ignore method.deprecated */
        $definition = new class extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'product';
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([
                    (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
                    new StringField('name', 'name'),
                    new CreatedAtField(),
                ]);
            }
        };
        $definition->compile(static::createStub(DefinitionInstanceRegistry::class));

        return $definition;
    }

    /**
     * @return list<string> the key fields a lookup searches for, in the order of the definition
     */
    private static function searchedFields(Criteria $criteria): array
    {
        foreach ($criteria->getFilters() as $filter) {
            if ($filter instanceof EqualsAnyFilter) {
                return [$filter->getField()];
            }

            if ($filter instanceof OrFilter) {
                $first = $filter->getQueries()[0];
                static::assertInstanceOf(AndFilter::class, $first);

                return array_values(array_map(static fn (Filter $part): string => $part instanceof EqualsFilter ? $part->getField() : '', $first->getQueries()));
            }
        }

        return [];
    }

    private function taxDefinition(): TaxDefinition
    {
        new StaticDefinitionInstanceRegistry(
            [$definition = new TaxDefinition()],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );

        return $definition;
    }

    private function categoryTagDefinition(): CategoryTagDefinition
    {
        new StaticDefinitionInstanceRegistry(
            [$definition = new CategoryTagDefinition(), new CategoryDefinition(), new TagDefinition()],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );

        return $definition;
    }
}
