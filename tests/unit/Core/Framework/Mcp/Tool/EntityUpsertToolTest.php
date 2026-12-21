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
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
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
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteTypeIntendException;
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
use Symfony\Component\EventDispatcher\EventDispatcher;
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

        $tool = new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class), $this->validator(), new McpRecordExistence($registry, static::createStub(Connection::class)), new EventDispatcher());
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

        $tool = new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class), $this->validator(), new McpRecordExistence($registry, static::createStub(Connection::class)), new EventDispatcher());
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

        $tool = new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class), $this->validator(), new McpRecordExistence($registry, static::createStub(Connection::class)), new EventDispatcher());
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
        $repository->expects($this->never())->method('create');
        $repository->expects($this->never())->method('update');

        $result = ($this->createTool($repository))('product', '{"name": "Test"}', false, 'replace');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertStringContainsString('Unknown mode "replace"', $result->error->message);
    }

    public function testModeCreateWritesWithTheCreateOfTheRepository(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())->method('create')->willReturn($this->writtenEvents());
        $repository->expects($this->never())->method('upsert');
        $repository->expects($this->never())->method('update');

        $result = ($this->createTool($repository))('tax', '{"name": "Test", "taxRate": 7}', false, 'create');

        static::assertFalse($result->isError());
    }

    public function testModeUpdateWritesWithTheUpdateOfTheRepositoryWithoutAnOuterTransaction(): void
    {
        // The DAL commits its own write before it dispatches the written events, an outer transaction would dispatch them too early.
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('transactional');
        $connection->expects($this->never())->method('beginTransaction');

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())->method('update')->willReturn($this->writtenEvents());
        $repository->expects($this->never())->method('upsert');
        $repository->expects($this->never())->method('create');

        $result = ($this->createTool($repository, $connection))('tax', '{"id": "' . Defaults::CURRENCY . '", "name": "Test"}', false, 'update');

        static::assertFalse($result->isError());
    }

    public function testModeCreateNamesTheExistingRecordTheDalRejected(): void
    {
        $id = Uuid::randomHex();
        $repository = static::createStub(EntityRepository::class);
        $repository->method('create')->willThrowException(
            DataAbstractionLayerException::writeTypeIntendErrorForRecord(new TaxDefinition(), InsertCommand::class, UpdateCommand::class, '/1', ['id' => $id])
        );

        $result = ($this->createTool($repository))('tax', '[{"name": "New"}, {"id": "' . $id . '", "name": "Test"}]', false, 'create');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertSame(
            \sprintf('Nothing was written, mode "create" does not match the stored data: the tax %s at record 1 already exists, mode "create" would overwrite it. The mode applies to every tax in the payload, nested ones included. Use mode "upsert" to accept either.', $id),
            $result->error->message,
        );
        static::assertSame(
            ['errorCode' => WriteTypeIntendException::WRITE_TYPE_INTEND_ERROR, 'entity' => 'tax', 'path' => '/1', 'primaryKey' => ['id' => $id]],
            $result->error->details,
        );
    }

    public function testModeUpdateNamesTheNestedRecordThatDoesNotExistAndRollsBackTheDryRun(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('rollBack');

        $id = Uuid::randomHex();
        $repository = static::createStub(EntityRepository::class);
        $repository->method('update')->willThrowException(
            DataAbstractionLayerException::writeTypeIntendErrorForRecord(new ProductDefinition(), UpdateCommand::class, InsertCommand::class, '/0/children/1', ['id' => $id])
        );

        $result = ($this->createTool($repository, $connection))('product', '{"id": "' . Defaults::CURRENCY . '"}', true, 'update');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertSame(
            \sprintf('Nothing was written, mode "update" does not match the stored data: the nested product %s at /0/children/1 of record 0 does not exist, mode "update" would create it. The mode applies to every product in the payload, nested ones included. Use mode "upsert" to accept either.', $id),
            $result->error->message,
        );
        static::assertSame(
            ['errorCode' => WriteTypeIntendException::WRITE_TYPE_INTEND_ERROR, 'entity' => 'product', 'path' => '/0/children/1', 'primaryKey' => ['id' => $id]],
            $result->error->details,
        );
    }

    public function testModeUpdateOfALinkOfAMappingEntityPointsToCreateAndDelete(): void
    {
        $primaryKey = ['categoryId' => Uuid::randomHex(), 'tagId' => Uuid::randomHex()];
        $repository = static::createStub(EntityRepository::class);
        $repository->method('update')->willThrowException(
            DataAbstractionLayerException::writeTypeIntendErrorForRecord(new CategoryTagDefinition(), UpdateCommand::class, InsertCommand::class, '/0', $primaryKey)
        );

        $result = ($this->createTool($repository))('category_tag', (string) json_encode($primaryKey), false, 'update');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertSame(
            \sprintf('Nothing was written, mode "update" cannot write the category_tag with categoryId %s and tagId %s at record 0: a link of a mapping entity cannot be updated. Use mode "create" or "upsert" to add it, or shopware-entity-delete to remove it.', $primaryKey['categoryId'], $primaryKey['tagId']),
            $result->error->message,
        );
        static::assertSame(
            ['errorCode' => WriteTypeIntendException::WRITE_TYPE_INTEND_ERROR, 'entity' => 'category_tag', 'path' => '/0', 'primaryKey' => $primaryKey],
            $result->error->details,
        );
    }

    public function testNamesOnlyTheEntityWhenTheDalExceptionHasNoRecord(): void
    {
        $repository = static::createStub(EntityRepository::class);
        $repository->method('create')->willThrowException(DataAbstractionLayerException::writeTypeIntendError(new TaxDefinition(), InsertCommand::class, UpdateCommand::class));

        $result = ($this->createTool($repository))('tax', '{"id": "' . Defaults::CURRENCY . '", "name": "Test"}', false, 'create');

        static::assertTrue($result->isError());
        static::assertSame(
            'Nothing was written, mode "create" does not match the stored data: the tax already exists, mode "create" would overwrite it. The mode applies to every tax in the payload, nested ones included. Use mode "upsert" to accept either.',
            $result->error->message,
        );
        static::assertSame(
            ['errorCode' => WriteTypeIntendException::WRITE_TYPE_INTEND_ERROR, 'entity' => 'tax', 'path' => null, 'primaryKey' => []],
            $result->error->details,
        );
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

        $tool = new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class), $this->validator(), new McpRecordExistence(static::createStub(DefinitionInstanceRegistry::class), static::createStub(Connection::class)), new EventDispatcher());
        $result = ($tool)('manufacturer', '{"name": "Acme"}');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertStringContainsString('Did you mean "product_manufacturer"?', $result->error->message);
        static::assertSame(['suggestion' => 'product_manufacturer'], $result->error->details);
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
            (new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class), $this->validator(), new McpRecordExistence($registry, static::createStub(Connection::class)), new EventDispatcher()))('tax', '{"name":"x"}', false);
        } catch (\RuntimeException) {
        }

        static::assertSame([$requestContext], $seen);
        static::assertFalse($requestContext->considerInheritance());
    }

    private function writtenEvents(): EntityWrittenContainerEvent
    {
        $events = static::createStub(EntityWrittenContainerEvent::class);
        $events->method('getEvents')->willReturn(new NestedEventCollection());

        return $events;
    }

    /**
     * @param (MockObject&EntityRepository<EntityCollection<Entity>>)|(Stub&EntityRepository<EntityCollection<Entity>>)|null $repository
     */
    private function createTool(?EntityRepository $repository = null, ?Connection $connection = null): EntityUpsertTool
    {
        if ($repository === null) {
            $repository = static::createStub(EntityRepository::class);
            $repository->method('upsert')->willReturn($this->writtenEvents());
        }

        if ($connection === null) {
            $connection = static::createStub(Connection::class);
            $connection->method('transactional')->willReturnCallback(static fn (\Closure $callback): mixed => $callback());
        }

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getRepository')->willReturn($repository);
        $registry->method('getByEntityName')->willReturnCallback(fn (string $entity): EntityDefinition => match ($entity) {
            'category_tag' => $this->categoryTagDefinition(),
            'product' => $this->definition(),
            default => $this->taxDefinition(),
        });

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn(Context::createDefaultContext());

        return new EntityUpsertTool($registry, $contextProvider, $connection, $this->validator(), new McpRecordExistence($registry, $connection), new EventDispatcher());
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
