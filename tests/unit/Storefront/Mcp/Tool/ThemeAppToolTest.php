<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Mcp\Tool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Storefront\Mcp\Tool\ThemeAppTool;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ThemeAppTool::class)]
class ThemeAppToolTest extends TestCase
{
    public function testRejectsMalformedNamesBeforeCreatingTheArchive(): void
    {
        $tool = new ThemeAppTool(new McpContextProvider(new RequestStack()), new Filesystem());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $tool("\xff", '.hero {}')->error?->code);
    }
}
