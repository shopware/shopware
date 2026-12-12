<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Telemetry;

use Mcp\Capability\Registry\ToolReference;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Tool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Telemetry\McpToolCallRecorder;
use Shopware\Core\Framework\Mcp\Tool\EntitySearchTool;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpToolCallRecorder::class)]
class McpToolCallRecorderTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure|array{0: object|string, 1: string}|string, string}>
     */
    public static function originProvider(): iterable
    {
        yield 'app tool registered as a closure' => [static fn (): string => '', McpToolCallRecorder::ORIGIN_APP];
        yield 'core tool registered with its class name' => [[EntitySearchTool::class, '__invoke'], McpToolCallRecorder::ORIGIN_CORE];
        yield 'core tool registered with a leading backslash' => [['\\' . EntitySearchTool::class, '__invoke'], McpToolCallRecorder::ORIGIN_CORE];
        yield 'core tool registered as a Class::method string' => [EntitySearchTool::class . '::__invoke', McpToolCallRecorder::ORIGIN_CORE];
        yield 'Storefront tool' => [['Shopware\\Storefront\\Mcp\\SomeTool', '__invoke'], McpToolCallRecorder::ORIGIN_CORE];
        yield 'Administration tool' => [['Shopware\\Administration\\Mcp\\SomeTool', '__invoke'], McpToolCallRecorder::ORIGIN_CORE];
        yield 'Elasticsearch tool' => [['Shopware\\Elasticsearch\\Mcp\\SomeTool', '__invoke'], McpToolCallRecorder::ORIGIN_CORE];
        yield 'Commercial tool' => [['Shopware\\Commercial\\Mcp\\SomeTool', '__invoke'], McpToolCallRecorder::ORIGIN_PLUGIN];
        yield 'plugin tool registered with its class name' => [['Swag\\Example\\Mcp\\SomeTool', '__invoke'], McpToolCallRecorder::ORIGIN_PLUGIN];
        // the SDK builder accepts an [instance, method] handler too
        // @phpstan-ignore symplify.forbiddenArrayMethodCall
        yield 'plugin tool registered with an instance' => [[new \ArrayObject(), 'count'], McpToolCallRecorder::ORIGIN_PLUGIN];
        yield 'plugin tool registered as a function name' => ['swag_example_tool', McpToolCallRecorder::ORIGIN_PLUGIN];
    }

    /**
     * @param \Closure|array{0: object|string, 1: string}|string $handler
     */
    #[DataProvider('originProvider')]
    public function testClassifiesTheToolOrigin(\Closure|array|string $handler, string $expected): void
    {
        $recorder = new McpToolCallRecorder();
        $call = new CallToolRequest('t', []);

        $recorder->recordTool($call, $this->reference($handler));

        static::assertSame($expected, $recorder->origin($call));
        static::assertNull($recorder->errorCode($call));
    }

    public function testRecordsTheErrorCodeOfARecordedCall(): void
    {
        $recorder = new McpToolCallRecorder();
        $call = new CallToolRequest('t', []);
        $recorder->recordTool($call, $this->reference(static fn (): string => ''));

        $recorder->recordErrorCode($call, 'not_found');

        static::assertSame('not_found', $recorder->errorCode($call));
        static::assertSame(McpToolCallRecorder::ORIGIN_APP, $recorder->origin($call), 'the origin is kept');
    }

    public function testIgnoresTheErrorCodeOfACallThatReachedNoTool(): void
    {
        $recorder = new McpToolCallRecorder();
        $call = new CallToolRequest('t', []);

        $recorder->recordErrorCode($call, 'not_found');

        static::assertNull($recorder->origin($call));
        static::assertNull($recorder->errorCode($call));
    }

    public function testKeepsTheCallsApart(): void
    {
        $recorder = new McpToolCallRecorder();
        $first = new CallToolRequest('t', []);
        $second = new CallToolRequest('t', []);
        $recorder->recordTool($first, $this->reference(static fn (): string => ''));
        $recorder->recordTool($second, $this->reference([EntitySearchTool::class, '__invoke']));

        $recorder->recordErrorCode($first, 'not_found');

        static::assertSame(McpToolCallRecorder::ORIGIN_APP, $recorder->origin($first));
        static::assertSame(McpToolCallRecorder::ORIGIN_CORE, $recorder->origin($second));
        static::assertNull($recorder->errorCode($second));
    }

    /**
     * @param \Closure|array{0: object|string, 1: string}|string $handler
     */
    private function reference(\Closure|array|string $handler): ToolReference
    {
        return new ToolReference(new Tool('t', null, ['type' => 'object', 'properties' => [], 'required' => null], null, null), $handler);
    }
}
