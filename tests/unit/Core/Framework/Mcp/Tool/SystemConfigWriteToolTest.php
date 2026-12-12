<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Tool\SystemConfigWriteTool;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SystemConfigWriteTool::class)]
class SystemConfigWriteToolTest extends TestCase
{
    public function testDryRunReturnsPreviewWithoutCallingSet(): void
    {
        $configService = $this->createMock(SystemConfigService::class);
        $configService->expects($this->once())->method('get')->with('core.test.key', null)->willReturn('old-value');
        $configService->expects($this->never())->method('set');

        $tool = new SystemConfigWriteTool($configService);
        $output = ($tool)('core.test.key', '"new-value"');

        static::assertFalse($output->isError());
        static::assertTrue($output->meta['dryRun']);
        static::assertSame('old-value', $output->data['oldValue']);
        static::assertSame('new-value', $output->data['newValue']);
    }

    public function testNonDryRunCallsSetAndReturnsSuccess(): void
    {
        $configService = $this->createMock(SystemConfigService::class);
        $configService->expects($this->once())->method('get')->with('core.test.key', null)->willReturn('old-value');
        $configService->expects($this->once())->method('set')->with('core.test.key', 'new-value', null);

        $tool = new SystemConfigWriteTool($configService);
        $output = ($tool)('core.test.key', '"new-value"', null, false);

        static::assertFalse($output->isError());
        static::assertFalse($output->meta['dryRun']);
    }

    public function testJsonValueDecoding(): void
    {
        $configService = $this->createMock(SystemConfigService::class);
        $configService->method('get')->willReturn(false);
        $configService->expects($this->once())->method('set')->with('core.bool.key', true, null);

        $tool = new SystemConfigWriteTool($configService);
        $output = ($tool)('core.bool.key', 'true', null, false);

        static::assertTrue($output->data['newValue']);
    }

    public function testNonJsonValueIsUsedAsString(): void
    {
        $configService = $this->createMock(SystemConfigService::class);
        $configService->method('get')->willReturn(null);
        $configService->expects($this->once())->method('set')->with('core.text.key', 'plain text value', null);

        $tool = new SystemConfigWriteTool($configService);
        $output = ($tool)('core.text.key', 'plain text value', null, false);

        static::assertFalse($output->isError());
        static::assertSame('plain text value', $output->data['newValue']);
    }

    public function testNullJsonValueReturnsError(): void
    {
        $configService = $this->createMock(SystemConfigService::class);
        $configService->expects($this->never())->method('set');
        $configService->expects($this->never())->method('get');

        $tool = new SystemConfigWriteTool($configService);
        $output = ($tool)('core.test.key', 'null', null, false);

        static::assertTrue($output->isError());
        static::assertStringContainsString('Setting null is not supported via MCP', $output->error->message);
    }

    public function testWriteWithSalesChannelId(): void
    {
        $configService = $this->createMock(SystemConfigService::class);
        $configService->expects($this->once())->method('get')->with('core.test.key', 'sc-1')->willReturn('old');
        $configService->expects($this->once())->method('set')->with('core.test.key', 'new', 'sc-1');

        $tool = new SystemConfigWriteTool($configService);
        $output = ($tool)('core.test.key', '"new"', 'sc-1', false);

        static::assertSame('sc-1', $output->meta['salesChannelId']);
    }
}
