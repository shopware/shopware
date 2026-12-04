<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Tool\EntityUpsertTool;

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

    /**
     * @param (MockObject&EntityRepository<EntityCollection<Entity>>)|null $repository
     */
    private function createTool(?EntityRepository $repository = null, ?Connection $connection = null): EntityUpsertTool
    {
        if ($repository === null) {
            $repository = static::createStub(EntityRepository::class);
            $events = static::createStub(EntityWrittenContainerEvent::class);
            $events->method('getEvents')->willReturn(new NestedEventCollection());
            $repository->method('upsert')->willReturn($events);
        }

        $connection ??= static::createStub(Connection::class);

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getRepository')->willReturn($repository);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn(Context::createDefaultContext());

        return new EntityUpsertTool($registry, $contextProvider, $connection);
    }

    public function testKeepsTheRequestContextWithoutEnablingInheritance(): void
    {
        $requestContext = Context::createDefaultContext();
        $seen = [];

        $repository = static::createStub(EntityRepository::class);
        $repository->method('upsert')->willReturnCallback(static function (array $data, Context $context) use (&$seen): void {
            $seen[] = $context;

            throw new \RuntimeException('stop after capturing the context');
        });

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getRepository')->willReturn($repository);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($requestContext);

        try {
            (new EntityUpsertTool($registry, $contextProvider, static::createStub(Connection::class)))('product', '{"name":"x"}', false);
        } catch (\RuntimeException) {
        }

        static::assertSame([$requestContext], $seen);
        static::assertFalse($requestContext->considerInheritance());
    }
}
