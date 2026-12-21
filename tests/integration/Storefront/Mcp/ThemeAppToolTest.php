<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Mcp;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Storefront\Mcp\Theme\ThemeAppDraft;
use Shopware\Storefront\Mcp\Tool\ThemeAppTool;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[Package('discovery')]
class ThemeAppToolTest extends TestCase
{
    use KernelTestBehaviour;

    public function testExportLeavesTheAppForTheExtensionAdministratorToInstall(): void
    {
        $result = static::getContainer()->get(ThemeAppTool::class)('Winter', '.hero {}');

        static::assertFalse($result->isError());
        $name = substr($result->data['filename'], 0, -\strlen('-1.0.0.zip'));
        static::assertFalse(static::getContainer()->get(Connection::class)->fetchOne('SELECT 1 FROM app WHERE name = ?', [$name]));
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
