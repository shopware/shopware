<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
use Mcp\Schema\Enum\ProtocolVersion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\ApiProtectionException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\InvalidAggregationQueryException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\RuntimeFieldInCriteriaException;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\SearchRequestException;
use Shopware\Core\Framework\Event\NestedEvent;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Feature\FeatureException;
use Shopware\Core\Framework\FrameworkException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Exception\McpDryRunRollbackFailedException;
use Shopware\Core\Framework\Mcp\McpException;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Result\McpToolResultParser;
use Shopware\Core\Framework\Mcp\Result\McpToolResultRenderer;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Shopware\Core\Framework\Mcp\ToolResultCacheStorage;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\Framework\Util\DryRunScope;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpToolResponse::class)]
class McpToolResponseTest extends TestCase
{
    public function testTinyPayloadHasNoResponseSizeHint(): void
    {
        $result = (new TestTool())->callSuccess(['items' => ['a', 'b']]);

        static::assertFalse($result->isError());
        static::assertSame(['items' => ['a', 'b']], $result->data);
        static::assertSame([], $result->meta);
        static::assertNull($result->summary);
    }

    public function testMidSizedPayloadIncludesResponseSizeHint(): void
    {
        $payload = ['items' => array_fill(0, 1000, str_repeat('x', 30))];
        $result = (new TestTool())->callSuccess($payload);

        static::assertFalse($result->isError());
        static::assertSame($payload, $result->data);
        static::assertIsInt($result->meta['responseSize']);
        static::assertGreaterThanOrEqual(20_000, $result->meta['responseSize']);
        static::assertLessThanOrEqual(100_000, $result->meta['responseSize']);
        static::assertArrayNotHasKey('resourceUri', $result->meta);
    }

    public function testALargePayloadIsReturnedInFullBecauseTheRendererDecidesAboutOffloading(): void
    {
        $result = (new TestTool())->callSuccess(['items' => array_fill(0, 5_000, str_repeat('x', 30))]);

        static::assertIsArray($result->data);
        static::assertCount(5_000, $result->data['items']);
        static::assertGreaterThan(100_000, $result->meta['responseSize']);
        static::assertArrayNotHasKey('resourceUri', $result->meta);
    }

    public function testSuccessKeepsMetaAndSummary(): void
    {
        $result = (new TestTool())->callSuccess(['x' => 1], ['total' => 5], '1 product found');

        static::assertSame(['x' => 1], $result->data);
        static::assertSame(['total' => 5], $result->meta);
        static::assertSame('1 product found', $result->summary);
    }

    public function testErrorCarriesMessageCodeAndDetails(): void
    {
        $result = (new TestTool())->callError('Something broke', McpToolError::INVALID_ARGUMENTS, ['field' => 'name']);

        static::assertTrue($result->isError());
        static::assertSame('Something broke', $result->error->message);
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertSame(['field' => 'name'], $result->error->details);
        static::assertNull($result->data);
    }

    public function testErrorDefaultsToTheToolErrorCode(): void
    {
        $result = (new TestTool())->callError('Something broke');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::TOOL_ERROR, $result->error->code);
        static::assertSame([], $result->error->details);
    }

    public function testRequirePrivilegeNamesTheFirstMissingPrivilege(): void
    {
        $source = new AdminApiSource(null, null);
        $source->setPermissions(['product:read']);
        $context = new Context($source, [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);

        static::assertNull((new TestTool())->callRequirePrivilege($context, 'product:read'));

        $result = (new TestTool())->callRequirePrivilege($context, 'product:read', 'order:read', 'tax:read');

        static::assertNotNull($result);
        static::assertTrue($result->isError());
        static::assertSame('Missing privilege: order:read', $result->error->message);
        static::assertSame(McpToolError::MISSING_PRIVILEGE, $result->error->code);
        static::assertSame(['privileges' => ['order:read']], $result->error->details);
    }

    public function testDecodeJsonOrErrorReturnsArrayOnValidInput(): void
    {
        $result = (new TestTool())->callDecodeJsonOrError('{"key":"value"}', 'criteria');

        static::assertSame(['key' => 'value'], $result);
    }

    public function testDecodeJsonOrErrorReturnsAFailureOnMalformedInput(): void
    {
        $result = (new TestTool())->callDecodeJsonOrError('not-json', 'criteria');

        static::assertInstanceOf(McpToolResult::class, $result);
        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertStringContainsString('criteria', $result->error->message);
        static::assertStringContainsString('Invalid JSON', $result->error->message);
    }

    public function testDecodeJsonOrErrorReturnsAFailureWhenNotAnArray(): void
    {
        $result = (new TestTool())->callDecodeJsonOrError('"just-a-string"', 'payload');

        static::assertInstanceOf(McpToolResult::class, $result);
        static::assertTrue($result->isError());
        static::assertStringContainsString('payload', $result->error->message);
    }

    public function testDryRunReturnsTheResultOfTheOperation(): void
    {
        $context = $this->createContext();
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('rollBack');

        $result = (new TestTool())->callDryRun($connection, $context, function () use ($context): McpToolResult {
            static::assertTrue($context->hasState(Context::SKIP_TRIGGER_FLOW));
            static::assertTrue($context->hasState(Context::DRY_RUN));
            static::assertTrue(DryRunScope::isActive());

            return McpToolResult::success(['id' => 'a'], ['dryRun' => true]);
        });

        static::assertSame(['id' => 'a'], $result->data);
        static::assertSame(['dryRun' => true], $result->meta);
        static::assertFalse($context->hasState(Context::SKIP_TRIGGER_FLOW));
        static::assertFalse($context->hasState(Context::DRY_RUN));
        static::assertFalse(DryRunScope::isActive());
    }

    public function testDryRunStaysOpenUntilTheRollbackIsDone(): void
    {
        $context = $this->createContext();
        $openDuringRollback = null;

        $connection = static::createStub(Connection::class);
        $connection->method('rollBack')->willReturnCallback(static function () use ($context, &$openDuringRollback): bool {
            $openDuringRollback = DryRunScope::isActive() && $context->hasState(Context::DRY_RUN);

            return true;
        });

        (new TestTool())->callDryRun($connection, $context, static fn (): McpToolResult => McpToolResult::success([]));

        static::assertTrue($openDuringRollback, 'Delayed work of the write must still be suppressed while the rollback runs');
    }

    public function testDryRunKeepsASkipTriggerFlowStateOfTheCaller(): void
    {
        $context = $this->createContext();
        $context->addState(Context::SKIP_TRIGGER_FLOW);

        (new TestTool())->callDryRun(static::createStub(Connection::class), $context, static fn (): McpToolResult => McpToolResult::success([]));

        static::assertTrue($context->hasState(Context::SKIP_TRIGGER_FLOW));
    }

    public function testDryRunThrowsOnRollbackFailureWithoutItsMessageAndKeepsTheCause(): void
    {
        $cause = new \RuntimeException('SQLSTATE[HY000]: rollback failed on secret_table');
        $connection = static::createStub(Connection::class);
        $connection->method('rollBack')->willThrowException($cause);

        try {
            (new TestTool())->callDryRun($connection, $this->createContext(), static fn (): McpToolResult => McpToolResult::success([]));
            static::fail('A failed rollback must reach McpToolResultReferenceHandler.');
        } catch (McpException $thrown) {
            static::assertSame(McpException::DRY_RUN_ROLLBACK_FAILED, $thrown->getErrorCode());
            static::assertSame('Dry-run rollback failed: data may have been persisted.', $thrown->getMessage());
            static::assertSame($cause, $thrown->getPrevious());
            static::assertInstanceOf(McpDryRunRollbackFailedException::class, $thrown);
            static::assertNull($thrown->getOperationException());
        }
    }

    public function testDryRunKeepsTheFailureOfTheOperationWhenTheRollbackFailsToo(): void
    {
        $rollbackException = new \RuntimeException('SQLSTATE[HY000]: rollback failed');
        $operationException = new \RuntimeException('boom inside operation');
        $connection = static::createStub(Connection::class);
        $connection->method('rollBack')->willThrowException($rollbackException);

        try {
            (new TestTool())->callDryRun($connection, $this->createContext(), static fn (): McpToolResult => throw $operationException);
            static::fail('A failed rollback must reach McpToolResultReferenceHandler.');
        } catch (McpDryRunRollbackFailedException $thrown) {
            static::assertSame($rollbackException, $thrown->getPrevious());
            static::assertSame($operationException, $thrown->getOperationException());
        }
    }

    public function testDryRunRollsBackAndRethrowsWhenTheOperationThrows(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('beginTransaction');
        $connection->expects($this->once())->method('rollBack');
        $context = $this->createContext();
        $exception = new \RuntimeException('boom inside operation');

        try {
            (new TestTool())->callDryRun($connection, $context, static fn (): McpToolResult => throw $exception);
            static::fail('The failure of the operation must reach McpToolResultReferenceHandler.');
        } catch (\RuntimeException $thrown) {
            static::assertSame($exception, $thrown);
        }

        static::assertFalse($context->hasState(Context::SKIP_TRIGGER_FLOW));
    }

    /**
     * @return iterable<string, array{ProtocolVersion, \Closure(TestTool): McpToolResult, \Closure(TestTool): string}>
     */
    public static function resultAndLegacyStringProvider(): iterable
    {
        $cases = [
            'an object' => [
                static fn (TestTool $tool): McpToolResult => $tool->callSuccess(['id' => 'a', 'nested' => ['x' => 1]]),
                static fn (TestTool $tool): string => $tool->callLegacySuccess(['id' => 'a', 'nested' => ['x' => 1]]),
            ],
            'a list with metadata' => [
                static fn (TestTool $tool): McpToolResult => $tool->callSuccess([['entity' => 'tax', 'ids' => ['a']]], ['dryRun' => true]),
                static fn (TestTool $tool): string => $tool->callLegacySuccess([['entity' => 'tax', 'ids' => ['a']]], ['dryRun' => true]),
            ],
            'a result with a response size hint' => [
                static fn (TestTool $tool): McpToolResult => $tool->callSuccess(['items' => array_fill(0, 1000, str_repeat('x', 30))], ['total' => 1000]),
                static fn (TestTool $tool): string => $tool->callLegacySuccess(['items' => array_fill(0, 1000, str_repeat('x', 30))], ['total' => 1000]),
            ],
            'a failure' => [
                static fn (TestTool $tool): McpToolResult => $tool->callError('Order not found.', McpToolError::NOT_FOUND),
                static fn (TestTool $tool): string => $tool->callLegacyError('Order not found.', McpToolError::NOT_FOUND),
            ],
        ];

        foreach ([ProtocolVersion::V2025_03_26, ProtocolVersion::V2025_06_18, ProtocolVersion::V2025_11_25, ProtocolVersion::V2026_07_28] as $revision) {
            foreach ($cases as $name => [$result, $legacy]) {
                yield $name . ' on ' . $revision->value => [$revision, $result, $legacy];
            }
        }
    }

    /**
     * @param \Closure(TestTool): McpToolResult $result
     * @param \Closure(TestTool): string $legacy
     */
    #[DataProvider('resultAndLegacyStringProvider')]
    #[TestDox('Returning the result object renders $_dataName exactly like the legacy string')]
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testTheResultObjectRendersLikeTheLegacyString(ProtocolVersion $revision, \Closure $result, \Closure $legacy): void
    {
        $renderer = new McpToolResultRenderer(new MockClock('2026-10-26 12:00:00'), static::createStub(ToolResultCacheStorage::class), new RequestStack(), new NullLogger());
        $tool = new TestTool();
        $legacyText = $legacy($tool);
        $parsed = (new McpToolResultParser())->parse($legacyText);
        static::assertNotNull($parsed);

        static::assertSame(
            Json::encode($renderer->render($parsed, $revision, $legacyText)),
            Json::encode($renderer->render($result($tool), $revision)),
        );
    }

    #[TestDox('The deprecated string helpers still build the legacy envelope, with responseSize from 20 KB')]
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testLegacySuccessBuildsTheEnvelope(): void
    {
        $tool = new TestTool();

        static::assertSame('{"success":true,"data":{"items":["a","b"]}}', $tool->callLegacySuccess(['items' => ['a', 'b']]));
        static::assertSame('{"success":true,"data":[],"_meta":{"total":0}}', $tool->callLegacySuccess([], ['total' => 0]));

        $json = $tool->callLegacySuccess(['items' => array_fill(0, 1000, str_repeat('x', 30))]);
        $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($data);
        static::assertGreaterThanOrEqual(20_000, $data['_meta']['responseSize']);
        static::assertSame(\strlen($tool->callLegacySuccess(['items' => array_fill(0, 1000, str_repeat('x', 30))])), \strlen($json));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testLegacyErrorHelpersBuildTheEnvelope(): void
    {
        $tool = new TestTool();
        $context = $this->createContext();

        static::assertSame('{"success":false,"error":"Something broke","code":"tool_error"}', $tool->callLegacyError('Something broke'));
        static::assertSame('{"success":false,"error":"Missing privilege: product:read","code":"missing_privilege"}', $tool->callLegacyRequirePrivilege($context, 'product:read'));
        static::assertSame('{"success":false,"error":"Missing privilege: product:read, order:read","code":"missing_privilege"}', $tool->callLegacyMissingPrivileges(['product:read', 'order:read']));
        static::assertSame(['a' => 1], $tool->callLegacyDecodeJsonOrError('{"a":1}'));
        static::assertSame('{"success":false,"error":"\"payload\" must be a JSON object or array","code":"invalid_arguments"}', $tool->callLegacyDecodeJsonOrError('1', 'payload'));
        static::assertSame('{"success":true}', $tool->callLegacyDryRun(static::createStub(Connection::class), $context, static fn (): string => '{"success":true}'));
        static::assertSame(
            '{"success":false,"error":"Invalid criteria: \\/filter\\/0: bad","code":"invalid_arguments"}',
            $tool->callLegacyInvalidCriteriaError($this->searchRequestException('bad', '/filter/0')),
        );
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testLegacyDryRunRethrowsTheFailureOfTheOperation(): void
    {
        $tool = new TestTool();

        $this->expectExceptionObject(new \RuntimeException('boom'));

        $tool->callLegacyDryRun(static::createStub(Connection::class), $this->createContext(), static fn (): string => throw new \RuntimeException('boom'));
    }

    /**
     * @return iterable<string, array{string, string, \Closure(TestTool): mixed}>
     */
    public static function deprecatedStringHelperProvider(): iterable
    {
        $context = new Context(new AdminApiSource(null, null), [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);

        yield 'success()' => ['success', 'successResult()', static fn (TestTool $tool): string => $tool->callLegacySuccess([])];
        yield 'error()' => ['error', 'errorResult()', static fn (TestTool $tool): string => $tool->callLegacyError('boom')];
        yield 'invalidCriteriaError()' => ['invalidCriteriaError', 'invalidCriteriaResult()', static fn (TestTool $tool): string => $tool->callLegacyInvalidCriteriaError(new SearchRequestException())];
        yield 'decodeJsonOrError()' => ['decodeJsonOrError', 'decodeJsonOrErrorResult()', static fn (TestTool $tool): array|string => $tool->callLegacyDecodeJsonOrError('{}')];
        yield 'requirePrivilege()' => ['requirePrivilege', 'requirePrivilegeResult()', static fn (TestTool $tool): ?string => $tool->callLegacyRequirePrivilege($context, 'product:read')];
        yield 'missingPrivilegesError()' => ['missingPrivilegesError', 'missingPrivilegesResult()', static fn (TestTool $tool): string => $tool->callLegacyMissingPrivileges(['product:read'])];
        yield 'executeWithDryRun()' => ['executeWithDryRun', 'executeWithDryRunResult()', static fn (TestTool $tool): string => $tool->callLegacyDryRun(static::createStub(Connection::class), $context, static fn (): string => '{"success":true}')];
        yield 'formatWriteEvents()' => ['formatWriteEvents', 'formatWriteResults()', static fn (TestTool $tool): array => $tool->callLegacyFormatWriteEvents(static::createStub(EntityWrittenContainerEvent::class), 'upsert')];
    }

    /**
     * @param \Closure(TestTool): mixed $call
     */
    #[DataProvider('deprecatedStringHelperProvider')]
    #[TestDox('The deprecated $_dataName throws once the 6.8.0.0 flag is active')]
    public function testDeprecatedStringHelperThrowsWithTheMajorFlag(string $method, string $replacement, \Closure $call): void
    {
        $this->expectExceptionObject(FeatureException::error(\sprintf(
            'Tried to access deprecated functionality: Method "%s::%s()" is deprecated and will be removed in v6.8.0.0. Use "%s" instead.',
            McpToolResponse::class,
            $method,
            $replacement,
        )));

        $call(new TestTool());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testLegacyFormatWriteEventsStillLabelsEveryEventWithTheGivenOperation(): void
    {
        $id = Uuid::randomHex();
        $events = EntityWrittenContainerEvent::createWithWrittenEvents([
            'product' => [new EntityWriteResult($id, [], 'product', EntityWriteResult::OPERATION_INSERT)],
        ], Context::createDefaultContext(), []);

        static::assertSame(
            [['entity' => 'product', 'ids' => [$id], 'operation' => 'upsert']],
            (new TestTool())->callLegacyFormatWriteEvents($events, 'upsert'),
        );
    }

    public function testFormatWriteResultsGroupsTheRecordsOfAnEntityByTheirOwnOperation(): void
    {
        $inserted = Uuid::randomHex();
        $updated = Uuid::randomHex();
        $events = EntityWrittenContainerEvent::createWithWrittenEvents([
            'product' => [
                new EntityWriteResult($inserted, [], 'product', EntityWriteResult::OPERATION_INSERT),
                new EntityWriteResult($updated, [], 'product', EntityWriteResult::OPERATION_UPDATE),
            ],
        ], Context::createDefaultContext(), []);

        static::assertSame(
            [
                ['entity' => 'product', 'ids' => [$inserted], 'operation' => 'insert'],
                ['entity' => 'product', 'ids' => [$updated], 'operation' => 'update'],
            ],
            (new TestTool())->callFormatWriteResults($events),
        );
    }

    public function testFormatWriteResultsSkipsEventsThatAreNoWrittenEvents(): void
    {
        $events = static::createStub(EntityWrittenContainerEvent::class);
        $events->method('getEvents')->willReturn(new NestedEventCollection([new class extends NestedEvent {
            public function getContext(): Context
            {
                return Context::createDefaultContext();
            }
        }]));

        static::assertSame([], (new TestTool())->callFormatWriteResults($events));
    }

    #[TestDox('The pointer of each rejected element is named, because the caller cannot infer which one was wrong')]
    public function testInvalidCriteriaErrorNamesThePointerOfEachRejectedElement(): void
    {
        $exception = new SearchRequestException();
        $exception->add(
            new InvalidAggregationQueryException('The aggregation should contain a "field".'),
            '/aggregations/0/avg/field'
        );
        $exception->add(
            DataAbstractionLayerException::invalidFilterQuery('The filter should contain a "field".', '/filter/1/equals/field'),
            '/filter/1/equals/field'
        );

        $data = (new TestTool())->callInvalidCriteriaError($exception);

        static::assertTrue($data->isError());
        static::assertStringContainsString('/aggregations/0/avg/field', $data->error->message);
        static::assertStringContainsString('The aggregation should contain a "field".', $data->error->message);
        static::assertStringContainsString('/filter/1/equals/field', $data->error->message);
    }

    /**
     * `RequestCriteriaBuilder::fromArray()` does not funnel every bad payload through
     * `SearchRequestException`; several classes are thrown directly. Each one already names
     * the offending part of the payload, so its own message is what the caller needs.
     *
     * @return iterable<string, array{ShopwareHttpException, list<string>}>
     */
    public static function directThrowProvider(): iterable
    {
        yield 'InvalidAggregationQueryException from the aggregation parser' => [
            new InvalidAggregationQueryException('The aggregations parameter has to be a list of aggregations.'),
            ['The aggregations parameter has to be a list of aggregations.'],
        ];
        yield 'the DataAbstractionLayerException base class, e.g. for {"includes":"id"}' => [
            DataAbstractionLayerException::expectedArrayWithType('includes', 'string'),
            ['includes', 'array'],
        ];
        yield 'FrameworkException for an association that does not exist' => [
            FrameworkException::associationNotFound('lineItem'),
            ['lineItem'],
        ];
        yield 'ApiProtectionException from the ApiCriteriaValidator' => [
            new ApiProtectionException('product.internalNote'),
            ['product.internalNote', 'not allowed'],
        ];
        yield 'RuntimeFieldInCriteriaException from the ApiCriteriaValidator' => [
            new RuntimeFieldInCriteriaException('product.variation'),
            ['product.variation', 'Runtime field'],
        ];
    }

    /**
     * @param list<string> $expectedFragments
     */
    #[DataProvider('directThrowProvider')]
    #[TestDox('$_dataName is rendered by its own message instead of the SDK\'s generic error')]
    public function testInvalidCriteriaErrorCarriesTheMessageOfADirectThrow(ShopwareHttpException $exception, array $expectedFragments): void
    {
        $data = (new TestTool())->callInvalidCriteriaError($exception);

        static::assertTrue($data->isError());
        static::assertStringNotContainsString('Invalid criteria: ', $data->error->message);

        foreach ($expectedFragments as $fragment) {
            static::assertStringContainsString($fragment, $data->error->message);
        }
    }

    public function testInvalidCriteriaErrorFallsBackToTheMessageWhenThereAreNoDetails(): void
    {
        $data = (new TestTool())->callInvalidCriteriaError(new SearchRequestException());

        static::assertTrue($data->isError());
        static::assertNotSame('', $data->error->message);
        static::assertStringNotContainsString('Invalid criteria: ', $data->error->message);
    }

    private function searchRequestException(string $message, string $pointer): SearchRequestException
    {
        $exception = new SearchRequestException();
        $exception->add(new InvalidAggregationQueryException($message), $pointer);

        return $exception;
    }

    private function createContext(): Context
    {
        return new Context(new AdminApiSource(null, null), [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]);
    }
}

/**
 * @internal
 */
class TestTool extends McpToolResponse
{
    /**
     * @param array<string, mixed> $meta
     */
    public function callSuccess(mixed $data, array $meta = [], ?string $summary = null): McpToolResult
    {
        return $this->successResult($data, $meta, $summary);
    }

    /**
     * @param array<string, mixed> $details
     */
    public function callError(string $message, string $code = McpToolError::TOOL_ERROR, array $details = []): McpToolResult
    {
        return $this->errorResult($message, $code, $details);
    }

    /**
     * @return array<mixed>|McpToolResult
     */
    public function callDecodeJsonOrError(string $json, string $fieldName = 'input'): array|McpToolResult
    {
        return $this->decodeJsonOrErrorResult($json, $fieldName);
    }

    /**
     * @param callable(): McpToolResult $operation
     */
    public function callDryRun(Connection $connection, Context $context, callable $operation): McpToolResult
    {
        return $this->executeWithDryRunResult($connection, $context, $operation);
    }

    public function callInvalidCriteriaError(ShopwareHttpException $e): McpToolResult
    {
        return $this->invalidCriteriaResult($e);
    }

    public function callRequirePrivilege(Context $context, string ...$privileges): ?McpToolResult
    {
        return $this->requirePrivilegeResult($context, ...$privileges);
    }

    /**
     * @param array<string, mixed>|list<mixed> $data
     * @param array<string, mixed> $meta
     */
    public function callLegacySuccess(array $data, array $meta = []): string
    {
        return $this->success($data, $meta);
    }

    public function callLegacyError(string $message, string $code = McpToolError::TOOL_ERROR): string
    {
        return $this->error($message, $code);
    }

    /**
     * @return array<mixed>|string
     */
    public function callLegacyDecodeJsonOrError(string $json, string $fieldName = 'input'): array|string
    {
        return $this->decodeJsonOrError($json, $fieldName);
    }

    public function callLegacyRequirePrivilege(Context $context, string ...$privileges): ?string
    {
        return $this->requirePrivilege($context, ...$privileges);
    }

    public function callLegacyInvalidCriteriaError(ShopwareHttpException $e): string
    {
        return $this->invalidCriteriaError($e);
    }

    /**
     * @param non-empty-list<string> $privileges
     */
    public function callLegacyMissingPrivileges(array $privileges): string
    {
        return $this->missingPrivilegesError($privileges);
    }

    /**
     * @return list<array{entity: string, ids: list<string>, operation: string}>
     */
    public function callLegacyFormatWriteEvents(EntityWrittenContainerEvent $events, string $operation): array
    {
        return $this->formatWriteEvents($events, $operation);
    }

    /**
     * @return list<array{entity: string, ids: list<string|array<string, string>>, operation: string}>
     */
    public function callFormatWriteResults(EntityWrittenContainerEvent $events): array
    {
        return $this->formatWriteResults($events);
    }

    /**
     * @param callable(): string $operation
     */
    public function callLegacyDryRun(Connection $connection, Context $context, callable $operation): string
    {
        return $this->executeWithDryRun($connection, $context, $operation);
    }
}
