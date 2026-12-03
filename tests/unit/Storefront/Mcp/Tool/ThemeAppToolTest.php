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
    public function testExportsTheRequestedFilesInAnInstallableZip(): void
    {
        $fs = new Filesystem();
        $tool = new ThemeAppTool(new McpContextProvider(new RequestStack()), $fs);
        $result = $tool('Studio', '.hero { display: grid; }');
        static::assertFalse($result->isError());
        $path = $fs->tempnam(sys_get_temp_dir(), 'export-test-');
        try {
            $contents = base64_decode($result->data['base64'], true);
            static::assertIsString($contents);
            $fs->dumpFile($path, $contents);
            $zip = new \ZipArchive();
            static::assertTrue($zip->open($path));
            $name = substr($result->data['filename'], 0, -\strlen('-1.0.0.zip'));
            static::assertSame('.hero { display: grid; }', $zip->getFromName($name . '/Resources/app/storefront/src/assets/theme-design.css'));
            static::assertSame(\count($result->data['files']), $zip->numFiles);
            static::assertTrue($zip->close());
        } finally {
            $fs->remove($path);
        }
    }

    public function testRejectsMalformedNamesBeforeCreatingTheArchive(): void
    {
        $tool = new ThemeAppTool(new McpContextProvider(new RequestStack()), new Filesystem());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $tool("\xff", '.hero {}')->error?->code);
    }
}
