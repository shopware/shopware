<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\Aggregate\CategoryTag\CategoryTagDefinition;
use Shopware\Core\Content\Category\CategoryDefinition;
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
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Tool\EntityUpsertTool;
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
    public function testDeniesAccessWithoutCreatePermission(): void
    {
        $source = new AdminApiSource(null, null);
        $source->setPermissions(['product:read']);
        $context = new Context($source, [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);

        $registry = $this->createMock(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->expects($this->never())->method('getRepository');

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($context);

        $tool = new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class));
        $result = ($tool)('product', '{"name": "Test"}');

        static::assertTrue($result->isError());
        static::assertStringContainsString('product:create', $result->error->message);
    }

    public function testDeniesAccessWithoutUpdatePermission(): void
    {
        $source = new AdminApiSource(null, null);
        $source->setPermissions(['product:read', 'product:create']);
        $context = new Context($source, [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);

        $registry = $this->createMock(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->expects($this->never())->method('getRepository');

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($context);

        $tool = new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class));
        // Payload with an id triggers an update operation, which requires :update privilege
        $result = ($tool)('product', '{"id": "' . Defaults::CURRENCY . '", "name": "Test"}');

        static::assertTrue($result->isError());
        static::assertStringContainsString('product:update', $result->error->message);
    }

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

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($context);

        $tool = new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class));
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

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($context);

        $tool = new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class));
        // Payload with id — only update privilege needed
        $result = ($tool)('product', '{"id": "' . Defaults::CURRENCY . '", "name": "Test"}', false);

        static::assertFalse($result->isError());
    }

    public function testEmptyPayloadRequiresCreatePrivilege(): void
    {
        $source = new AdminApiSource(null, null);
        $source->setPermissions([]);
        $context = new Context($source, [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($context);

        $tool = new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class));
        $result = ($tool)('product', '[]');

        static::assertTrue($result->isError());
        static::assertStringContainsString('product:create', $result->error->message);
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

    public function testDryRunReturnsErrorWhenUpsertThrows(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('rollBack');

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())->method('upsert')->willThrowException(new \RuntimeException('Constraint violation'));

        $tool = $this->createTool($repository, $connection);
        $result = ($tool)('product', '[{"name": "Test"}]', true);

        static::assertTrue($result->isError());
        static::assertSame('Constraint violation', $result->error->message);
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

    public function testUnknownEntityReturnsError(): void
    {
        $registry = $this->createMock(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(false);
        $registry->expects($this->never())->method('getRepository');

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn(Context::createDefaultContext());

        $tool = new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class));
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
        $repository->method('searchIds')->willReturn($this->idSearchResult([$id]));
        $repository->expects($this->never())->method('create');

        $result = ($this->createTool($repository))('product', json_encode([['id' => $id, 'name' => 'Test']], \JSON_THROW_ON_ERROR), false, 'create');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertStringContainsString('record 0 already exists', $result->error->message);
        static::assertSame(0, $result->error->details['records'][0]['recordIndex']);
    }

    public function testModeCreateFailsWhenAnIdRepeatsInThePayload(): void
    {
        $id = Uuid::randomHex();

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('searchIds')->willReturn($this->idSearchResult([]));
        $repository->expects($this->never())->method('create');

        $payload = json_encode([['id' => $id, 'name' => 'A'], ['id' => $id, 'name' => 'B']], \JSON_THROW_ON_ERROR);
        $result = ($this->createTool($repository))('product', $payload, false, 'create');

        static::assertTrue($result->isError());
        static::assertStringContainsString('record 1 repeats the id of record 0', $result->error->message);
    }

    public function testModeCreateWritesRecordsWithoutAnIdAndWithAnUnusedId(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('searchIds')->willReturn($this->idSearchResult([]));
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
        $repository->method('searchIds')->willReturn($this->idSearchResult([$existing]));
        $repository->expects($this->never())->method('update');

        $payload = json_encode([['id' => $existing, 'name' => 'A'], ['name' => 'B'], ['id' => $missing, 'name' => 'C']], \JSON_THROW_ON_ERROR);
        $result = ($this->createTool($repository))('product', $payload, false, 'update');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertSame([1, 2], array_column($result->error->details['records'], 'recordIndex'));
        static::assertStringContainsString('record 1 has no id', $result->error->message);
        static::assertStringContainsString('record 2 does not exist', $result->error->message);
    }

    public function testModeCheckRejectsAnIdInUppercaseBecauseTheDalStoresLowercaseHex(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('searchIds');
        $repository->expects($this->never())->method('create');

        $result = ($this->createTool($repository))('product', json_encode([['id' => strtoupper(Uuid::randomHex()), 'name' => 'A']], \JSON_THROW_ON_ERROR), false, 'create');

        static::assertTrue($result->isError());
        static::assertStringContainsString('record 0 has an id that is not a UUID', $result->error->message);
    }

    public function testModeUpdateRejectsAnIdThatIsNotAUuid(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->never())->method('searchIds');
        $repository->expects($this->never())->method('update');

        $result = ($this->createTool($repository))('product', '{"id": "nope"}', false, 'update');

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
        $repository->method('searchIds')->willReturn($this->idSearchResult([$id]));
        $repository->expects($this->never())->method('upsert');
        $repository->expects($this->once())->method('update')->willReturn(static::createStub(EntityWrittenContainerEvent::class));

        $result = ($this->createTool($repository, $connection))('product', json_encode(['id' => $id, 'name' => 'A'], \JSON_THROW_ON_ERROR), false, 'update');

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
        $repository->method('searchIds')->willReturn($this->idSearchResult([$id]));
        $repository->expects($this->never())->method('create');

        $result = ($this->createTool($repository, $connection))('product', json_encode(['id' => $id, 'name' => 'A'], \JSON_THROW_ON_ERROR), true, 'create');

        static::assertTrue($result->isError());
        static::assertStringContainsString('already exists', $result->error->message);
    }

    public function testModeCreateNeedsTheCreatePrivilegeEvenForARecordWithAnId(): void
    {
        $source = new AdminApiSource(null, null);
        $source->setPermissions(['product:read', 'product:update']);
        $context = new Context($source, [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);

        $registry = $this->createMock(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->expects($this->never())->method('getRepository');

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($context);

        $tool = new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class));
        $result = ($tool)('product', '{"id": "' . Uuid::randomHex() . '", "name": "Test"}', false, 'create');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::MISSING_PRIVILEGE, $result->error->code);
        static::assertStringContainsString('product:create', $result->error->message);
    }

    public function testModeUpdateNeedsOnlyTheUpdatePrivilege(): void
    {
        $source = new AdminApiSource(null, null);
        $source->setPermissions(['tax:read', 'tax:update']);
        $context = new Context($source, [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);

        $id = Uuid::randomHex();
        $repository = static::createStub(EntityRepository::class);
        $repository->method('getDefinition')->willReturn($this->taxDefinition());
        $repository->method('searchIds')->willReturn($this->idSearchResult([$id]));

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getRepository')->willReturn($repository);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($context);

        $tool = new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class));
        $result = ($tool)('tax', '[{"id": "' . $id . '"}, {"name": "x"}]', false, 'update');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code, 'the call must pass the privilege check without tax:create');
        static::assertSame([['recordIndex' => 1, 'problem' => 'has no id, mode "update" needs the id of an existing record']], $result->error->details['records']);
    }

    public function testModeCreateFailsForAnExistingOrRepeatedLinkOfAMappingEntity(): void
    {
        $category = Uuid::randomHex();
        $existingTag = Uuid::randomHex();
        $newTag = Uuid::randomHex();

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())
            ->method('searchIds')
            ->with(
                static::callback(static fn (Criteria $criteria): bool => $criteria->getFilters()[0] instanceof EqualsFilter
                    && $criteria->getFilters()[0]->getField() === 'categoryVersionId'
                    && $criteria->getFilters()[0]->getValue() === Defaults::LIVE_VERSION),
                static::callback(static fn (Context $context): bool => $context->getVersionId() === Defaults::LIVE_VERSION),
            )
            ->willReturn($this->linkSearchResult([['categoryId' => $category, 'tagId' => $existingTag]]));
        $repository->expects($this->never())->method('create');

        $payload = json_encode([
            ['categoryId' => $category, 'tagId' => $newTag],
            ['categoryId' => $category, 'tagId' => $existingTag],
            ['categoryId' => $category, 'tagId' => $newTag],
        ], \JSON_THROW_ON_ERROR);
        $result = ($this->createTool($repository, definition: $this->categoryTagDefinition()))('category_tag', $payload, false, 'create');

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
        $repository->expects($this->never())->method('searchIds');
        $repository->expects($this->once())->method('create')->willReturn(static::createStub(EntityWrittenContainerEvent::class));

        $payload = json_encode([['categoryId' => Uuid::randomHex()], ['categoryId' => Uuid::randomHex(), 'tagId' => 'abc'], 'no record'], \JSON_THROW_ON_ERROR);
        $result = ($this->createTool($repository, definition: $this->categoryTagDefinition()))('category_tag', $payload, false, 'create');

        static::assertFalse($result->isError());
    }

    public function testModeUpdateFailsForAMissingLinkAndForALinkWithoutItsFullPrimaryKey(): void
    {
        $category = Uuid::randomHex();
        $existingTag = Uuid::randomHex();
        $missingTag = Uuid::randomHex();

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())->method('searchIds')->willReturn($this->linkSearchResult([['categoryId' => $category, 'tagId' => $existingTag]]));
        $repository->expects($this->never())->method('update');

        $payload = json_encode([
            ['categoryId' => $category, 'tagId' => $existingTag],
            ['categoryId' => $category, 'tagId' => $missingTag],
            ['categoryId' => $category],
        ], \JSON_THROW_ON_ERROR);
        $result = ($this->createTool($repository, definition: $this->categoryTagDefinition()))('category_tag', $payload, false, 'update');

        static::assertTrue($result->isError());
        static::assertSame([
            ['recordIndex' => 1, 'primaryKey' => ['categoryId' => $category, 'categoryVersionId' => Defaults::LIVE_VERSION, 'tagId' => $missingTag], 'problem' => 'does not exist, mode "update" would create it'],
            ['recordIndex' => 2, 'problem' => 'has no valid categoryId, tagId, mode "update" needs the primary key of an existing record'],
        ], $result->error->details['records']);
    }

    /**
     * @param list<string> $ids
     */
    private function idSearchResult(array $ids): IdSearchResult
    {
        $data = [];
        foreach ($ids as $id) {
            $data[$id] = ['primaryKey' => $id, 'data' => ['id' => $id]];
        }

        return new IdSearchResult(\count($ids), $data, new Criteria(), Context::createDefaultContext());
    }

    /**
     * @param list<array<string, string>> $primaryKeys
     */
    private function linkSearchResult(array $primaryKeys): IdSearchResult
    {
        $data = [];
        foreach ($primaryKeys as $primaryKey) {
            $data[implode('-', $primaryKey)] = ['primaryKey' => $primaryKey, 'data' => []];
        }

        return new IdSearchResult(\count($primaryKeys), $data, new Criteria(), Context::createDefaultContext());
    }

    /**
     * @param (MockObject&EntityRepository<EntityCollection<Entity>>)|(Stub&EntityRepository<EntityCollection<Entity>>)|null $repository
     */
    private function createTool(?EntityRepository $repository = null, ?Connection $connection = null, ?EntityDefinition $definition = null): EntityUpsertTool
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

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn(Context::createDefaultContext());

        return new EntityUpsertTool($registry, $contextProvider, $connection);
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
