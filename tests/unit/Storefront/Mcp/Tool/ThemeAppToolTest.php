<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Mcp\Tool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Storefront\Mcp\Theme\ThemeAppDraft;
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
        $tool = new ThemeAppTool(new Filesystem());

        static::assertSame(McpToolError::INVALID_ARGUMENTS, $tool("\xff", '.hero {}')->error?->code);
    }

    public function testExportsEveryFileOfTheDraftInOneZip(): void
    {
        $filesystem = new Filesystem();
        $path = 'storefront/layout/header/header.html.twig';
        $templates = [['path' => $path, 'source' => '{% sw_extends \'@Storefront/' . $path . '\' %}']];

        $result = (new ThemeAppTool($filesystem))('Studio', '.hero { display: grid; }', $templates, '#12685B', '1.2.0');

        static::assertFalse($result->isError());
        $draft = new ThemeAppDraft('Studio', '.hero { display: grid; }', $templates, '#12685b', '1.2.0');
        $name = $draft->technicalName();
        static::assertSame($name . '-1.2.0.zip', $result->data['filename']);
        static::assertSame('application/zip', $result->data['mimeType']);
        static::assertSame(array_keys($draft->files()), $result->data['files']);

        $archive = $filesystem->tempnam(sys_get_temp_dir(), 'theme-export-test-');
        try {
            $contents = base64_decode($result->data['base64'], true);
            static::assertIsString($contents);
            $filesystem->dumpFile($archive, $contents);

            $zip = new \ZipArchive();
            static::assertTrue($zip->open($archive));
            static::assertSame(\count($draft->files()), $zip->numFiles);
            foreach ($draft->files() as $file => $source) {
                static::assertSame($source, $zip->getFromName($name . '/' . $file), $file);
            }
            static::assertTrue($zip->close());
        } finally {
            $filesystem->remove($archive);
        }
    }
}
