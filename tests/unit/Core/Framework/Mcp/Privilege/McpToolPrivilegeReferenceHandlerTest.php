<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Privilege;

use Doctrine\DBAL\Connection;
use Mcp\Capability\Registry\PromptReference;
use Mcp\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Capability\Registry\ToolReference;
use Mcp\Schema\Prompt;
use Mcp\Schema\Tool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProviderInterface;
use Shopware\Core\Framework\Mcp\Loader\AppMcpPrivilegeProvider;
use Shopware\Core\Framework\Mcp\Privilege\McpToolPrivilegeEnforcer;
use Shopware\Core\Framework\Mcp\Privilege\McpToolPrivilegeReferenceHandler;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Write\McpRecordExistence;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpToolPrivilegeReferenceHandler::class)]
class McpToolPrivilegeReferenceHandlerTest extends TestCase
{
    public function testAToolWithEveryPrivilegeRuns(): void
    {
        $inner = $this->createMock(ReferenceHandlerInterface::class);
        $inner->expects($this->once())->method('handle')->willReturn('inner result');

        $handler = $this->handler($inner, ['order:read']);

        static::assertSame('inner result', $handler->handle($this->tool('shopware-order-state'), ['orderId' => '1']));
    }

    public function testAToolWithoutAPrivilegeNeverRuns(): void
    {
        $inner = $this->createMock(ReferenceHandlerInterface::class);
        $inner->expects($this->never())->method('handle');

        $result = $this->handler($inner, [])->handle($this->tool('shopware-order-state'), []);

        static::assertInstanceOf(McpToolResult::class, $result);
        static::assertSame(McpToolError::MISSING_PRIVILEGE, $result->error?->code);
        static::assertSame('Missing privilege: order:read', $result->error->message);
        static::assertSame(['privileges' => ['order:read']], $result->error->details);
    }

    public function testTheCallArgumentsDecideWhichPrivilegesApply(): void
    {
        $inner = $this->createMock(ReferenceHandlerInterface::class);
        $inner->expects($this->never())->method('handle');

        $result = $this->handler($inner, ['order:read'])->handle($this->tool('shopware-order-state'), ['orderAction' => 'cancel', 'dryRun' => false]);

        static::assertInstanceOf(McpToolResult::class, $result);
        static::assertSame(['privileges' => ['order:update']], $result->error?->details);
    }

    public function testAnAppToolIsCheckedAgainstTheAppDeclaration(): void
    {
        $inner = $this->createMock(ReferenceHandlerInterface::class);
        $inner->expects($this->never())->method('handle');

        $reference = new ToolReference(new Tool('my-app-sync-orders', null, ['type' => 'object', 'properties' => []], null, null), ['AppTool', '__invoke']);

        $result = $this->handler($inner, ['order:read'])->handle($reference, []);

        static::assertInstanceOf(McpToolResult::class, $result);
        static::assertSame(['privileges' => ['product:update']], $result->error?->details);
    }

    public function testAClosureHandledToolOfTheContainerKeepsItsDeclaredRules(): void
    {
        $inner = $this->createMock(ReferenceHandlerInterface::class);
        $inner->expects($this->never())->method('handle');

        $reference = new ToolReference(new Tool('shopware-order-state', null, ['type' => 'object', 'properties' => []], null, null), static fn (): string => '');

        $result = $this->handler($inner, [])->handle($reference, []);

        static::assertInstanceOf(McpToolResult::class, $result);
        static::assertSame(['privileges' => ['order:read']], $result->error?->details);
    }

    public function testAClassBasedToolWithoutRulesIsNotTreatedAsAnAppTool(): void
    {
        $inner = $this->createMock(ReferenceHandlerInterface::class);
        $inner->expects($this->once())->method('handle')->willReturn('inner result');

        $reference = new ToolReference(new Tool('shopware-closure-tool', null, ['type' => 'object', 'properties' => []], null, null), static fn (): string => '');

        static::assertSame('inner result', $this->handler($inner, [])->handle($reference, []));
    }

    public function testAPromptIsPassedThrough(): void
    {
        $inner = $this->createMock(ReferenceHandlerInterface::class);
        $inner->expects($this->once())->method('handle')->willReturn('prompt');

        $reference = new PromptReference(new Prompt('shopware-order-state'), static fn (): string => '');

        static::assertSame('prompt', $this->handler($inner, [])->handle($reference, []));
    }

    /**
     * @param list<string> $permissions
     */
    private function handler(ReferenceHandlerInterface $inner, array $permissions): McpToolPrivilegeReferenceHandler
    {
        $source = new AdminApiSource(null, null);
        $source->setPermissions($permissions);

        $contextProvider = static::createStub(McpContextProviderInterface::class);
        $contextProvider->method('getContext')->willReturn(new Context($source, [], Defaults::CURRENCY, [Defaults::LANGUAGE_SYSTEM]));

        $appPrivileges = static::createStub(AppMcpPrivilegeProvider::class);
        $appPrivileges->method('getAppToolPrivileges')->willReturn(['my-app-sync-orders' => ['order:read', 'product:update']]);

        $enforcer = new McpToolPrivilegeEnforcer([
            'shopware-order-state' => [
                $this->rule('order:read'),
                $this->rule('order:update', whenArgument: 'orderAction', exceptDryRun: true),
            ],
        ], ['shopware-order-state', 'shopware-closure-tool'], $appPrivileges, static::createStub(DefinitionInstanceRegistry::class), new McpRecordExistence(static::createStub(DefinitionInstanceRegistry::class), static::createStub(Connection::class)));

        return new McpToolPrivilegeReferenceHandler($inner, $enforcer, $contextProvider);
    }

    private function tool(string $name): ToolReference
    {
        return new ToolReference(new Tool($name, null, ['type' => 'object', 'properties' => []], null, null), ['Tool', '__invoke']);
    }

    /**
     * @return array{privilege: ?string, entityParam: ?string, operations: list<string>, whenArgument: ?string, whenArgumentEquals: ?string, exceptDryRun: bool, recordsArgument: ?string, operationsArgument: ?string, entityKey: ?string, modeArgument: ?string}
     */
    private function rule(string $privilege, ?string $whenArgument = null, bool $exceptDryRun = false): array
    {
        return [
            'privilege' => $privilege,
            'entityParam' => null,
            'operations' => [],
            'whenArgument' => $whenArgument,
            'whenArgumentEquals' => null,
            'exceptDryRun' => $exceptDryRun,
            'recordsArgument' => null,
            'operationsArgument' => null,
            'entityKey' => null,
            'modeArgument' => null,
        ];
    }
}
