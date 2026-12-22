<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
use Mcp\Capability\Registry;
use Mcp\Capability\Registry\Loader\ReflectedElementLoader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\Aggregate\ProductCategory\ProductCategoryDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\Api\Sync\SyncBehavior;
use Shopware\Core\Framework\Api\Sync\SyncOperation;
use Shopware\Core\Framework\Api\Sync\SyncResult;
use Shopware\Core\Framework\Api\Sync\SyncServiceInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\Tool\EntitySyncTool;
use Shopware\Core\Framework\Mcp\Validation\McpWritePayloadValidator;
use Shopware\Core\Framework\Mcp\Write\McpRecordExistence;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\System\Tax\TaxDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(EntitySyncTool::class)]
class EntitySyncToolTest extends TestCase
{
    private const PRODUCT_ID = '0198c0de000070008000000000000001';
    private const CATEGORY_ID = '0198c0de000070008000000000000002';

    public function testDryRunIsTheDefaultAndRunsTheWholeBatchInOneRolledBackTransaction(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('rollBack');

        $syncService = $this->createMock(SyncServiceInterface::class);
        $syncService->expects($this->once())
            ->method('sync')
            ->willReturnCallback(function (array $operations, Context $context, SyncBehavior $behavior): SyncResult {
                static::assertCount(2, $operations);
                // The scope of a dry run, which keeps flows, written events, webhooks, messages and mails from leaving the transaction.
                static::assertTrue($context->hasState(Context::DRY_RUN));
                static::assertTrue($context->hasState(Context::SKIP_TRIGGER_FLOW));
                static::assertSame(Context::CRUD_API_SCOPE, $context->getScope());

                $this->handOver($behavior, $context, [
                    'tax' => [new EntityWriteResult(self::PRODUCT_ID, [], 'tax', EntityWriteResult::OPERATION_INSERT)],
                    'product_category' => [new EntityWriteResult(['productId' => self::PRODUCT_ID, 'categoryId' => self::CATEGORY_ID], [], 'product_category', EntityWriteResult::OPERATION_DELETE)],
                ]);

                return new SyncResult(['tax' => [self::PRODUCT_ID]], ['tax' => ['missing']]);
            });

        $result = $this->createTool($syncService, $connection)($this->twoOperations());

        static::assertNull($result->error);
        static::assertSame([
            'results' => [
                ['entity' => 'tax', 'ids' => [self::PRODUCT_ID], 'operation' => 'insert'],
                ['entity' => 'product_category', 'ids' => [['productId' => self::PRODUCT_ID, 'categoryId' => self::CATEGORY_ID]], 'operation' => 'delete'],
            ],
            'notFound' => ['tax' => ['missing']],
        ], $result->data);
        static::assertSame(['dryRun' => true, 'operations' => 2, 'indexingBehavior' => 'default', 'skipTriggerFlow' => false], $result->meta);
        static::assertSame('Dry run, nothing was changed. Would be: 1 inserted, 0 updated, 1 deleted, 1 not found. Call again with dryRun=false to write.', $result->summary);
    }

    public function testAWriteRunsOutsideATransactionAndOutsideTheDryRunScope(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('beginTransaction');
        $connection->expects($this->never())->method('rollBack');

        $syncService = $this->createMock(SyncServiceInterface::class);
        $syncService->expects($this->once())
            ->method('sync')
            ->willReturnCallback(function (array $operations, Context $context, SyncBehavior $behavior): SyncResult {
                static::assertFalse($context->hasState(Context::DRY_RUN));
                static::assertFalse($context->hasState(Context::SKIP_TRIGGER_FLOW));

                $this->handOver($behavior, $context, [
                    'tax' => [
                        new EntityWriteResult(self::PRODUCT_ID, [], 'tax', EntityWriteResult::OPERATION_INSERT),
                        new EntityWriteResult(self::CATEGORY_ID, [], 'tax', EntityWriteResult::OPERATION_UPDATE),
                    ],
                ]);

                return new SyncResult(['tax' => [self::PRODUCT_ID, self::CATEGORY_ID]]);
            });

        $result = $this->createTool($syncService, $connection)('[{"entity":"tax","action":"upsert","payload":[{"name":"Reduced","taxRate":7},{"id":"' . self::CATEGORY_ID . '","taxRate":19}]}]', false);

        static::assertNull($result->error);
        static::assertSame([
            'results' => [
                ['entity' => 'tax', 'ids' => [self::PRODUCT_ID], 'operation' => 'insert'],
                ['entity' => 'tax', 'ids' => [self::CATEGORY_ID], 'operation' => 'update'],
            ],
            'notFound' => [],
        ], $result->data);
        static::assertSame('Done: 1 inserted, 1 updated, 0 deleted, 0 not found.', $result->summary);
    }

    public function testTheSummaryCountsSideWritesApartFromTheRecordsOfTheOperations(): void
    {
        $syncService = static::createStub(SyncServiceInterface::class);
        $syncService->method('sync')->willReturnCallback(function (array $operations, Context $context, SyncBehavior $behavior): SyncResult {
            $this->handOver($behavior, $context, [
                'tax' => [new EntityWriteResult(self::PRODUCT_ID, [], 'tax', EntityWriteResult::OPERATION_INSERT)],
                'product_category' => [new EntityWriteResult(['productId' => self::PRODUCT_ID, 'categoryId' => self::CATEGORY_ID], [], 'product_category', EntityWriteResult::OPERATION_DELETE)],
                // Written by the DAL next to the deleted link, not by an operation of the batch.
                'product' => [new EntityWriteResult(self::PRODUCT_ID, [], 'product', EntityWriteResult::OPERATION_UPDATE)],
                'category' => [new EntityWriteResult(self::CATEGORY_ID, [], 'category', EntityWriteResult::OPERATION_UPDATE)],
            ]);

            return new SyncResult([]);
        });

        $result = $this->createTool($syncService)($this->twoOperations());

        static::assertNull($result->error);
        static::assertIsArray($result->data);
        static::assertCount(4, $result->data['results'], 'the results still list every written record');
        static::assertSame('Dry run, nothing was changed. Would be: 1 inserted, 0 updated, 1 deleted, 0 not found. Plus 2 side writes to other entities, such as translations, listed in results. Call again with dryRun=false to write.', $result->summary);
    }

    public function testTheContextOfTheRequestStaysUntouched(): void
    {
        $context = Context::createDefaultContext();

        $syncService = static::createStub(SyncServiceInterface::class);
        $syncService->method('sync')->willReturn(new SyncResult([]));

        $this->createTool($syncService, null, $context)($this->twoOperations(), true, '', true);

        static::assertFalse($context->hasState(Context::DRY_RUN));
        static::assertFalse($context->hasState(Context::SKIP_TRIGGER_FLOW));
    }

    public function testAcceptsOperationsKeyedByName(): void
    {
        $syncService = $this->createMock(SyncServiceInterface::class);
        $syncService->expects($this->once())
            ->method('sync')
            ->willReturnCallback(static function (array $operations): SyncResult {
                static::assertContainsOnlyInstancesOf(SyncOperation::class, $operations);
                static::assertSame('reduced', $operations[0]->getKey());

                return new SyncResult([]);
            });

        $result = $this->createTool($syncService)('{"reduced":{"entity":"tax","action":"upsert","payload":[{"name":"Reduced","taxRate":7}]}}');

        static::assertNull($result->error);
    }

    #[DataProvider('dryRunModes')]
    public function testSkipTriggerFlowAndIndexingBehaviorReachTheSyncServiceWithOrWithoutDryRun(bool $dryRun): void
    {
        $syncService = $this->createMock(SyncServiceInterface::class);
        $syncService->expects($this->once())
            ->method('sync')
            ->willReturnCallback(static function (array $operations, Context $context, SyncBehavior $behavior): SyncResult {
                static::assertTrue($context->hasState(Context::SKIP_TRIGGER_FLOW));
                static::assertSame('use-queue-indexing', $behavior->getIndexingBehavior());

                return new SyncResult([]);
            });

        $result = $this->createTool($syncService)($this->twoOperations(), $dryRun, 'use-queue-indexing', true);

        static::assertNull($result->error);
        static::assertSame(['dryRun' => $dryRun, 'operations' => 2, 'indexingBehavior' => 'use-queue-indexing', 'skipTriggerFlow' => true], $result->meta);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function dryRunModes(): iterable
    {
        yield 'dry run' => [true];
        yield 'write' => [false];
    }

    public function testTheDefaultIndexingBehaviorIsNullAndFlowsAreNotSkipped(): void
    {
        $syncService = $this->createMock(SyncServiceInterface::class);
        $syncService->expects($this->once())
            ->method('sync')
            ->willReturnCallback(static function (array $operations, Context $context, SyncBehavior $behavior): SyncResult {
                static::assertNull($behavior->getIndexingBehavior());
                static::assertFalse($context->hasState(Context::SKIP_TRIGGER_FLOW));

                return new SyncResult([]);
            });

        $this->createTool($syncService)($this->twoOperations(), false);
    }

    /**
     * The `indexing-behavior` header of the MCP request ends up as a state of the request context.
     */
    #[DataProvider('indexingStatesOfTheRequest')]
    public function testTheIndexingBehaviorArgumentWinsOverTheIndexingStateOfTheRequest(string $requestState, string $indexingBehavior): void
    {
        $context = Context::createDefaultContext();
        $context->addState($requestState);

        $syncService = $this->createMock(SyncServiceInterface::class);
        $syncService->expects($this->once())
            ->method('sync')
            ->willReturnCallback(static function (array $operations, Context $context, SyncBehavior $behavior) use ($indexingBehavior): SyncResult {
                static::assertFalse($context->hasState(EntityIndexerRegistry::DISABLE_INDEXING, EntityIndexerRegistry::USE_INDEXING_QUEUE));
                static::assertSame($indexingBehavior !== '' ? $indexingBehavior : null, $behavior->getIndexingBehavior());

                return new SyncResult([]);
            });

        $result = $this->createTool($syncService, null, $context)($this->twoOperations(), false, $indexingBehavior);

        static::assertNull($result->error);
        static::assertIsArray($result->meta);
        static::assertSame($indexingBehavior !== '' ? $indexingBehavior : 'default', $result->meta['indexingBehavior']);
        static::assertTrue($context->hasState($requestState), 'the context of the request stays untouched');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function indexingStatesOfTheRequest(): iterable
    {
        yield 'disable-indexing header, default argument' => [EntityIndexerRegistry::DISABLE_INDEXING, ''];
        yield 'use-queue-indexing header, default argument' => [EntityIndexerRegistry::USE_INDEXING_QUEUE, ''];
        yield 'disable-indexing header, use-queue-indexing argument' => [EntityIndexerRegistry::DISABLE_INDEXING, EntityIndexerRegistry::USE_INDEXING_QUEUE];
    }

    #[DataProvider('skipTriggerFlowArguments')]
    public function testTheSkipTriggerFlowArgumentWinsOverTheFlowStateOfTheRequest(bool $skipTriggerFlow): void
    {
        $context = Context::createDefaultContext();
        $context->addState(Context::SKIP_TRIGGER_FLOW);

        $syncService = $this->createMock(SyncServiceInterface::class);
        $syncService->expects($this->once())
            ->method('sync')
            ->willReturnCallback(static function (array $operations, Context $context) use ($skipTriggerFlow): SyncResult {
                static::assertSame($skipTriggerFlow, $context->hasState(Context::SKIP_TRIGGER_FLOW));

                return new SyncResult([]);
            });

        $result = $this->createTool($syncService, null, $context)($this->twoOperations(), false, '', $skipTriggerFlow);

        static::assertNull($result->error);
        static::assertIsArray($result->meta);
        static::assertSame($skipTriggerFlow, $result->meta['skipTriggerFlow']);
        static::assertTrue($context->hasState(Context::SKIP_TRIGGER_FLOW), 'the context of the request stays untouched');
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function skipTriggerFlowArguments(): iterable
    {
        yield 'sw-skip-trigger-flow header, skipTriggerFlow false' => [false];
        yield 'sw-skip-trigger-flow header, skipTriggerFlow true' => [true];
    }

    public function testInputSchemaRestrictsIndexingBehaviorToTheAcceptedValues(): void
    {
        // Registers the tool the way the MCP SDK does, which generates the advertised input schema from the parameter attributes.
        $registry = new Registry();
        (new ReflectedElementLoader(tools: [[
            'handler' => [EntitySyncTool::class, '__invoke'],
            'name' => 'shopware-entity-sync',
            'title' => null,
            'description' => null,
            'annotations' => null,
            'icons' => null,
            'meta' => null,
            'outputSchema' => null,
        ]]))->load($registry);

        $properties = $registry->getTool('shopware-entity-sync')->tool->inputSchema['properties'] ?? null;
        static::assertIsArray($properties);
        $indexingBehavior = $properties['indexingBehavior'] ?? null;
        static::assertIsArray($indexingBehavior);
        static::assertSame('string', $indexingBehavior['type'] ?? null);
        static::assertSame('', $indexingBehavior['default'] ?? null);
        static::assertSame(['', 'use-queue-indexing'], $indexingBehavior['enum'] ?? null);
    }

    #[DataProvider('unsupportedIndexingBehaviors')]
    public function testRejectsUnsupportedIndexingBehavior(string $indexingBehavior): void
    {
        $result = $this->createTool($this->neverSyncs())($this->twoOperations(), true, $indexingBehavior);

        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error?->code);
        static::assertStringContainsString('Unsupported indexingBehavior', $result->error->message);
        static::assertStringContainsString('"disable-indexing" is not supported', $result->error->message);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsupportedIndexingBehaviors(): iterable
    {
        yield 'disable indexing' => ['disable-indexing'];
        yield 'unknown value' => ['nope'];
    }

    #[DataProvider('invalidOperations')]
    public function testRejectsInvalidOperations(string $operations, string $expected): void
    {
        $result = $this->createTool($this->neverSyncs())($operations);

        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error?->code);
        static::assertStringContainsString($expected, $result->error->message);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidOperations(): iterable
    {
        yield 'no json' => ['{nope', 'Invalid JSON'];
        yield 'empty' => ['[]', 'non-empty'];
        yield 'not an object' => ['["x"]', 'must be an object'];
        yield 'no entity' => ['[{"action":"upsert","payload":[{"id":"1"}]}]', 'entity'];
        yield 'payload rows that are no objects' => ['[{"entity":"tax","action":"upsert","payload":["x"]}]', 'list of objects'];
        yield 'a repeated key' => ['[{"key":"a","entity":"tax","action":"upsert","payload":[{"name":"x"}]},{"key":"a","entity":"tax","action":"upsert","payload":[{"name":"y"}]}]', 'more than one operation'];
    }

    /**
     * @param array<string, string|int> $details
     */
    #[DataProvider('malformedOperations')]
    public function testAMalformedOperationNamesTheOperationAndTheFieldInDetails(string $operations, array $details, string $expected): void
    {
        $result = $this->createTool($this->neverSyncs())($operations);

        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error?->code);
        static::assertSame($details, $result->error->details);
        // A pointer always points into a single record, which a malformed operation has none of.
        static::assertNull($result->error->pointer);
        static::assertStringContainsString($expected, $result->error->message);
    }

    /**
     * @return iterable<string, array{string, array<string, string|int>, string}>
     */
    public static function malformedOperations(): iterable
    {
        $valid = '{"entity":"tax","action":"upsert","payload":[{"name":"x"}]},';

        yield 'a key that is an array' => ['[' . $valid . '{"key":["a"],"entity":"tax","action":"upsert","payload":[{"name":"x"}]}]', ['operation' => '1', 'field' => 'key'], '"key" must be a string'];
        yield 'an entity that is a number' => ['[{"key":"first","entity":5,"action":"upsert","payload":[{"name":"x"}]}]', ['operation' => 'first', 'field' => 'entity'], '"entity" must be a string'];
        yield 'an entity that is an object' => ['[{"entity":{},"action":"upsert","payload":[{"name":"x"}]}]', ['operation' => '0', 'field' => 'entity'], '"entity" must be a string'];
        yield 'an action that is a number' => ['[' . $valid . '{"entity":"tax","action":5,"payload":[{"name":"x"}]}]', ['operation' => '1', 'field' => 'action'], '"action" must be a string'];
        yield 'a payload that is a string' => ['[{"key":"first","entity":"tax","action":"upsert","payload":"x"}]', ['operation' => 'first', 'field' => 'payload'], '"payload" must be a list of objects'];
        yield 'a payload that is an object' => ['[{"entity":"tax","action":"upsert","payload":{"name":"x"}}]', ['operation' => '0', 'field' => 'payload'], '"payload" must be a list of objects'];
        yield 'payload rows that are no objects' => ['[{"entity":"tax","action":"upsert","payload":[{"name":"x"},"x"]}]', ['operation' => '0', 'field' => 'payload', 'item' => 1], 'item 1 is not an object'];
        yield 'criteria that is a string' => ['[{"entity":"tax","action":"delete","criteria":"x"}]', ['operation' => '0', 'field' => 'criteria'], '"criteria" must be a list of filter objects'];
        yield 'criteria filters that are no objects' => ['[{"entity":"tax","action":"delete","criteria":[5]}]', ['operation' => '0', 'field' => 'criteria', 'item' => 0], 'item 0 is not an object'];
        yield 'operations keyed by a name with a slash' => ['{"a/b":{"entity":"tax","action":"upsert","payload":"x"}}', ['operation' => 'a/b', 'field' => 'payload'], '"payload" must be a list of objects'];
    }

    public function testRejectsUnknownEntity(): void
    {
        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(false);

        $tool = new EntitySyncTool(
            $this->neverSyncs(),
            $registry,
            $this->contextProvider(Context::createDefaultContext()),
            static::createStub(Connection::class),
            $this->validator(),
            $this->mapper(),
        );

        $result = $tool('[{"key":"first","entity":"nope","action":"upsert","payload":[{"id":"1"}]}]');

        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error?->code);
        static::assertSame(['operation' => 'first'], $result->error->details);
        static::assertStringContainsString('Operation "first": Entity "nope" not found.', $result->error->message);
    }

    public function testAnUnknownEntityNamesTheEntityTheCallerMeant(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [ProductDefinition::class, ProductManufacturerDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );

        $tool = new EntitySyncTool(
            $this->neverSyncs(),
            $registry,
            $this->contextProvider(Context::createDefaultContext()),
            static::createStub(Connection::class),
            $this->validator(),
            $this->mapper(),
        );

        $result = $tool('[{"key":"brands","entity":"manufacturer","action":"upsert","payload":[{"name":"Acme"}]}]');

        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error?->code);
        static::assertSame(['operation' => 'brands', 'suggestion' => 'product_manufacturer'], $result->error->details);
        static::assertStringContainsString('Did you mean "product_manufacturer"?', $result->error->message);
    }

    public function testAnUnknownFieldFailsTheBatchWithTheOperationAndTheRecordIndexWithinThatOperation(): void
    {
        $operations = json_encode([
            ['key' => 'first', 'entity' => 'product', 'action' => 'upsert', 'payload' => [['name' => 'a'], ['name' => 'b']]],
            ['key' => 'second', 'entity' => 'product', 'action' => 'upsert', 'payload' => [['name' => 'c'], ['nmae' => 'd']]],
        ], \JSON_THROW_ON_ERROR);

        $result = $this->createTool($this->neverSyncs())($operations, false);

        static::assertSame(McpToolError::UNKNOWN_FIELD, $result->error?->code);
        static::assertSame('/nmae', $result->error->pointer);
        static::assertSame(1, $result->error->recordIndex, 'the second record of "second", not the fourth of the batch');
        static::assertSame('second', $result->error->details['operation']);
        static::assertStringStartsWith('operation "second", record 1, /nmae', $result->error->message);
    }

    public function testARecordAnEarlierOperationQueuedIsAnUpdateForTheCreatedAtCheckOfALaterOperation(): void
    {
        $id = Uuid::randomHex();
        $operations = json_encode([
            ['key' => 'first', 'entity' => 'product', 'action' => 'upsert', 'payload' => [['id' => $id, 'name' => 'a']]],
            ['key' => 'second', 'entity' => 'product', 'action' => 'upsert', 'payload' => [['id' => $id, 'name' => 'b', 'createdAt' => '2020-01-01T00:00:00+00:00']]],
        ], \JSON_THROW_ON_ERROR);

        $result = $this->createTool($this->neverSyncs())($operations);

        static::assertSame(McpToolError::READ_ONLY_FIELD, $result->error?->code);
        static::assertSame('/createdAt', $result->error->pointer);
        static::assertSame(0, $result->error->recordIndex);
        static::assertSame('second', $result->error->details['operation']);
    }

    public function testTheFailuresOfSeveralOperationsAreReportedTogether(): void
    {
        $operations = json_encode([
            ['key' => 'first', 'entity' => 'product', 'action' => 'upsert', 'payload' => [['nmae' => 'a']]],
            ['key' => 'second', 'entity' => 'product', 'action' => 'upsert', 'payload' => [['nmae' => 'b']]],
        ], \JSON_THROW_ON_ERROR);

        $result = $this->createTool($this->neverSyncs())($operations);

        static::assertSame(McpToolError::WRITE_FAILED, $result->error?->code);
        static::assertSame([
            ['code' => 'unknown_field', 'pointer' => '/nmae', 'recordIndex' => 0, 'suggestion' => 'name', 'operation' => 'first'],
            ['code' => 'unknown_field', 'pointer' => '/nmae', 'recordIndex' => 0, 'suggestion' => 'name', 'operation' => 'second'],
        ], array_map(
            static fn (array $violation): array => array_diff_key($violation, ['message' => true]),
            $result->error->details['violations'],
        ));
    }

    public function testRejectsMappingDeletesWithoutEveryKeyField(): void
    {
        $result = $this->createTool($this->neverSyncs(), definition: new ProductCategoryDefinition())(
            '[{"key":"unlink","entity":"product_category","action":"delete","payload":[{"productId":"' . self::PRODUCT_ID . '","categoryId":"' . self::CATEGORY_ID . '"},{"productId":"' . self::PRODUCT_ID . '"}]}]'
        );

        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error?->code);
        static::assertSame('/categoryId', $result->error->pointer);
        static::assertSame(1, $result->error->recordIndex);
        static::assertSame('unlink', $result->error->details['operation']);
        static::assertStringContainsString('productId and categoryId', $result->error->message);
    }

    public function testRejectsMappingDeletesAfterAnEarlierOperationWithTheRecordIndexWithinTheDelete(): void
    {
        $row = '{"productId":"' . self::PRODUCT_ID . '","categoryId":"' . self::CATEGORY_ID . '"}';
        $result = $this->createTool($this->neverSyncs(), definition: new ProductCategoryDefinition())(
            '[{"key":"create","entity":"product_category","action":"upsert","payload":[' . $row . ',' . $row . ']},'
            . '{"key":"unlink","entity":"product_category","action":"delete","payload":[' . $row . ',{"productId":"' . self::PRODUCT_ID . '"}]}]'
        );

        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error?->code);
        static::assertSame(1, $result->error->recordIndex);
        static::assertSame('unlink', $result->error->details['operation']);
    }

    public function testRejectsMappingDeletesWithoutVersionFieldsOutsideTheLiveVersion(): void
    {
        $context = new Context(new AdminApiSource(null, null), [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM], Uuid::randomHex());

        $result = $this->createTool($this->neverSyncs(), null, $context, new ProductCategoryDefinition())(
            '[{"entity":"product_category","action":"delete","payload":[{"productId":"' . self::PRODUCT_ID . '","categoryId":"' . self::CATEGORY_ID . '"}]}]'
        );

        // one failure per version field of the key
        static::assertSame(McpToolError::WRITE_FAILED, $result->error?->code);
        static::assertCount(2, $result->error->details['violations']);
        static::assertStringContainsString('Name every version field', $result->error->message);
    }

    public function testAcceptsCriteriaDeletesAndMappingDeletesWithEveryKeyField(): void
    {
        $syncService = static::createStub(SyncServiceInterface::class);
        $syncService->method('sync')->willReturn(new SyncResult([]));

        $tool = $this->createTool($syncService, definition: new ProductCategoryDefinition());

        static::assertNull($tool('[{"entity":"product_category","action":"delete","criteria":[{"type":"equals","field":"productId","value":"' . self::PRODUCT_ID . '"}]}]')->error);
        static::assertNull($tool('[{"entity":"product_category","action":"delete","payload":[{"productId":"' . self::PRODUCT_ID . '","categoryId":"' . self::CATEGORY_ID . '"}]}]')->error);
    }

    public function testRejectsMappingDeletesWithAKeyThatIsNotAUuidOrAVersionThatIsNotAVersionUuid(): void
    {
        $result = $this->createTool($this->neverSyncs(), definition: new ProductCategoryDefinition())(
            '[{"key":"unlink","entity":"product_category","action":"delete","payload":[{"productId":"not-a-uuid","categoryId":"' . self::CATEGORY_ID . '","productVersionId":"not-a-version","categoryVersionId":"' . Defaults::LIVE_VERSION . '"}]}]'
        );

        static::assertSame(McpToolError::WRITE_FAILED, $result->error?->code);
        static::assertSame([
            ['code' => McpToolError::INVALID_ARGUMENTS, 'pointer' => '/productId', 'recordIndex' => 0, 'operation' => 'unlink'],
            ['code' => McpToolError::INVALID_ARGUMENTS, 'pointer' => '/productVersionId', 'recordIndex' => 0, 'operation' => 'unlink'],
        ], array_map(
            static fn (array $violation): array => array_diff_key($violation, ['message' => true]),
            $result->error->details['violations'],
        ));
        static::assertStringContainsString('"productId" must be a UUID.', $result->error->message);
        static::assertStringContainsString('"productVersionId" must be a version UUID.', $result->error->message);
    }

    public function testAcceptsDeletesOfAnEntityWithASingleKey(): void
    {
        $syncService = $this->createMock(SyncServiceInterface::class);
        $syncService->expects($this->once())->method('sync')->willReturn(new SyncResult([]));

        $result = $this->createTool($syncService)('[{"entity":"tax","action":"delete","payload":[{"id":"' . self::PRODUCT_ID . '"}]}]');

        static::assertNull($result->error);
    }

    public function testAWriteFailureNamesTheOperationAndTheRecordWithinItAndRollsBackADryRun(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('rollBack');

        $violation = new WriteConstraintViolationException(new ConstraintViolationList([
            new ConstraintViolation('This value should not be blank.', null, [], null, '/taxRate', null, null, 'c1051bb4-d103-4f74-8988-acbcafc7fdc3'),
        ]), '/second/1');

        $syncService = static::createStub(SyncServiceInterface::class);
        $syncService->method('sync')->willThrowException((new WriteException())->add($violation));

        $operations = json_encode([
            ['key' => 'first', 'entity' => 'tax', 'action' => 'upsert', 'payload' => [['name' => 'a', 'taxRate' => 1], ['name' => 'b', 'taxRate' => 2]]],
            ['key' => 'second', 'entity' => 'tax', 'action' => 'upsert', 'payload' => [['name' => 'c', 'taxRate' => 3], ['name' => 'd']]],
        ], \JSON_THROW_ON_ERROR);

        $result = $this->createTool($syncService, $connection)($operations);

        static::assertSame(McpToolError::REQUIRED_FIELD_MISSING, $result->error?->code);
        static::assertSame('/taxRate', $result->error->pointer);
        static::assertSame(1, $result->error->recordIndex);
        static::assertSame('second', $result->error->details['operation']);
    }

    public function testAKeyWithASlashStillFindsItsOperation(): void
    {
        $violation = new WriteConstraintViolationException(new ConstraintViolationList([
            new ConstraintViolation('This value is not valid.', null, [], null, '/name', null, null, 'x'),
        ]), '/a/b/0');

        $syncService = static::createStub(SyncServiceInterface::class);
        $syncService->method('sync')->willThrowException((new WriteException())->add($violation));

        $result = $this->createTool($syncService)('[{"key":"a","entity":"tax","action":"upsert","payload":[{"name":"x"}]},{"key":"a/b","entity":"tax","action":"upsert","payload":[{"name":"y"}]}]', false);

        static::assertSame('a/b', $result->error?->details['operation']);
        static::assertSame(0, $result->error->recordIndex);
        static::assertSame('/name', $result->error->pointer);
    }

    /**
     * @param array<string, mixed> $expectedDetails
     */
    #[DataProvider('writeFailurePaths')]
    public function testAWriteFailureIsLocatedByTheOperationKeyOfItsPath(string $path, ?int $expectedRecordIndex, array $expectedDetails): void
    {
        $violation = new WriteConstraintViolationException(new ConstraintViolationList([
            new ConstraintViolation('This value should not be blank.', null, [], null, '/taxRate', null, null, 'c1051bb4-d103-4f74-8988-acbcafc7fdc3'),
        ]), $path);

        $syncService = static::createStub(SyncServiceInterface::class);
        $syncService->method('sync')->willThrowException((new WriteException())->add($violation));

        $operations = json_encode([
            ['key' => 'first', 'entity' => 'tax', 'action' => 'upsert', 'payload' => [['name' => 'a', 'taxRate' => 1]]],
            ['key' => 'second', 'entity' => 'tax', 'action' => 'upsert', 'payload' => [['name' => 'b', 'taxRate' => 2]]],
        ], \JSON_THROW_ON_ERROR);

        $result = $this->createTool($syncService)($operations, false);

        static::assertSame('/taxRate', $result->error?->pointer);
        static::assertSame($expectedRecordIndex, $result->error->recordIndex);
        static::assertSame($expectedDetails, array_intersect_key($result->error->details, ['operation' => true]));
    }

    /**
     * @return iterable<string, array{string, int|null, array<string, mixed>}>
     */
    public static function writeFailurePaths(): iterable
    {
        yield 'the operation with the shorter key, looked up after the longer one' => ['/first/0', 0, ['operation' => 'first']];
        yield 'a path that names no operation' => ['', null, []];
    }

    public function testAPrivilegeTheDalDeniesRollsBackADryRunAndReachesTheErrorMapper(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('rollBack');

        $syncService = static::createStub(SyncServiceInterface::class);
        $syncService->method('sync')->willThrowException(new MissingPrivilegeException(['product_price:create']));

        try {
            $this->createTool($syncService, $connection)($this->twoOperations());
            static::fail('The missing privilege must reach the caller.');
        } catch (MissingPrivilegeException $e) {
            // McpToolResultReferenceHandler maps it like this.
            $error = $this->mapper()->map($e);
        }

        static::assertSame(McpToolError::MISSING_PRIVILEGE, $error->code);
        static::assertSame(['privileges' => ['product_price:create']], $error->details);
        static::assertSame('Missing privilege: product_price:create', $error->message);
    }

    public function testThePayloadIsValidatedInTheScopeTheSyncWritesWith(): void
    {
        $definition = new class extends EntityDefinition {
            public function getEntityName(): string
            {
                return 'mcp_sync_scope_test';
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection([
                    (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
                    (new StringField('api_only', 'apiOnly'))->addFlags(new WriteProtected(Context::CRUD_API_SCOPE)),
                ]);
            }
        };

        $syncService = $this->createMock(SyncServiceInterface::class);
        $syncService->expects($this->once())->method('sync')->willReturn(new SyncResult([]));

        $result = $this->createTool($syncService, definition: $definition)(
            '[{"entity":"mcp_sync_scope_test","action":"upsert","payload":[{"apiOnly":"a"}]}]',
            false,
        );

        static::assertNull($result->error, (string) $result->error?->message);
    }

    public function testAnUnexpectedFailureOfADryRunStillRollsBackAndReachesTheCaller(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('rollBack');

        $syncService = static::createStub(SyncServiceInterface::class);
        $syncService->method('sync')->willThrowException(new \RuntimeException('boom'));

        $this->expectException(\RuntimeException::class);

        $this->createTool($syncService, $connection)($this->twoOperations());
    }

    /**
     * @param array<string, list<EntityWriteResult>> $results
     */
    private function handOver(SyncBehavior $behavior, Context $context, array $results): void
    {
        $callback = $behavior->getWrittenCallback();
        static::assertNotNull($callback);

        $callback(EntityWrittenContainerEvent::createWithWrittenEvents($results, $context, []));
    }

    private function twoOperations(): string
    {
        return json_encode([
            ['entity' => 'tax', 'action' => 'upsert', 'payload' => [['name' => 'Reduced', 'taxRate' => 7]]],
            ['entity' => 'product_category', 'action' => 'delete', 'payload' => [['productId' => self::PRODUCT_ID, 'categoryId' => self::CATEGORY_ID]]],
        ], \JSON_THROW_ON_ERROR);
    }

    private function createTool(
        SyncServiceInterface $syncService,
        ?Connection $connection = null,
        ?Context $context = null,
        ?EntityDefinition $definition = null,
    ): EntitySyncTool {
        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getByEntityName')->willReturnCallback(function (string $entity) use ($definition): EntityDefinition {
            $resolved = $definition ?? match ($entity) {
                'product_category' => new ProductCategoryDefinition(),
                'tax' => new TaxDefinition(),
                default => new ProductDefinition(),
            };
            $resolved->compile($this->createStub(DefinitionInstanceRegistry::class));

            return $resolved;
        });

        return new EntitySyncTool(
            $syncService,
            $registry,
            $this->contextProvider($context ?? Context::createDefaultContext()),
            $connection ?? static::createStub(Connection::class),
            $this->validator(),
            $this->mapper(),
        );
    }

    private function mapper(): McpToolErrorMapper
    {
        return new McpToolErrorMapper(static::createStub(LoggerInterface::class), static::createStub(DefinitionInstanceRegistry::class));
    }

    private function validator(): McpWritePayloadValidator
    {
        return new McpWritePayloadValidator($this->mapper(), new McpRecordExistence(static::createStub(DefinitionInstanceRegistry::class), static::createStub(Connection::class)));
    }

    private function contextProvider(Context $context): McpContextProvider
    {
        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($context);

        return $contextProvider;
    }

    private function neverSyncs(): SyncServiceInterface
    {
        $syncService = $this->createMock(SyncServiceInterface::class);
        $syncService->expects($this->never())->method('sync');

        return $syncService;
    }
}
