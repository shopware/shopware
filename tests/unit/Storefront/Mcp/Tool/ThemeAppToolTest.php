<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Mcp\Tool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Storefront\Mcp\Tool\ThemeAppTool;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ThemeAppTool::class)]
class ThemeAppToolTest extends TestCase
{
    public function testRejectsMalformedNamesBeforeCreatingTheArchive(): void
    {
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->expects($this->never())->method('tempnam');

        static::assertSame(McpToolError::INVALID_ARGUMENTS, (new ThemeAppTool($filesystem))("\xff", '.hero {}')->error?->code);
    }
}
