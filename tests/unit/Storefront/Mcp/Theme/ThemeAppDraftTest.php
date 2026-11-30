<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Mcp\Theme;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Mcp\Theme\ThemeAppDraft;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ThemeAppDraft::class)]
class ThemeAppDraftTest extends TestCase
{
    public function testRevisionBindsTheFilesAndSalesChannel(): void
    {
        $first = new ThemeAppDraft('Store', '.hero { display: grid; }', []);
        $revised = new ThemeAppDraft('Store', '.hero { display: flex; }', []);

        static::assertNotSame($first->revision('one'), $revised->revision('one'));
        static::assertNotSame($revised->revision('one'), $revised->revision('two'));
        static::assertNotSame($first->technicalName(), $revised->technicalName());
    }

    public function testThemeContainsTheAuthoredMarkupAndStyles(): void
    {
        $path = 'storefront/layout/header/header.html.twig';
        $source = '{% sw_extends \'@Storefront/' . $path . "' %}\n{% block layout_header %}<aside>{{ parent() }}</aside>{% endblock %}";
        $draft = new ThemeAppDraft('Tea & Coffee', '.hero { display: grid; }', [['path' => $path, 'source' => $source]]);
        static::assertNull($draft->error());
        $files = $draft->files();
        static::assertSame($draft->technicalName(), Manifest::createFromXml($files['manifest.xml'])->getMetadata()->getName());
        static::assertStringContainsString('Tea &amp; Coffee', $files['manifest.xml']);
        static::assertSame($source, $files['Resources/views/' . $path]);
        static::assertSame($draft->stylesheet, $files['Resources/app/storefront/src/scss/base.scss']);
    }

    public function testDetectsChangesToAnInstalledPackage(): void
    {
        $draft = new ThemeAppDraft('Autumn', '.hero { display: grid; }', []);
        $fs = new Filesystem();
        $dir = $fs->tempnam(sys_get_temp_dir(), 'theme-integrity-');
        $fs->remove($dir);

        try {
            foreach ($draft->files() as $path => $contents) {
                $fs->dumpFile(Path::join($dir, $path), $contents);
            }
            static::assertTrue($draft->matchesDirectory($dir));
            $fs->dumpFile(Path::join($dir, '.extra'), 'unexpected');
            static::assertFalse($draft->matchesDirectory($dir));
            $fs->remove(Path::join($dir, '.extra'));
            $fs->dumpFile(Path::join($dir, 'manifest.xml'), 'changed');
            static::assertFalse($draft->matchesDirectory($dir));
        } finally {
            $fs->remove($dir);
        }
    }

    /**
     * @param array<mixed> $templates
     */
    #[DataProvider('invalidTemplates')]
    public function testRejectsInvalidTemplateFiles(array $templates): void
    {
        static::assertNotNull((new ThemeAppDraft('Store', '', $templates))->error());
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function invalidTemplates(): iterable
    {
        yield 'outside storefront views' => [[['path' => '../manifest.xml', 'source' => 'layout']]];
        yield 'non-template file' => [[['path' => 'storefront/file.txt', 'source' => 'layout']]];
        yield 'missing source' => [[['path' => 'storefront/base.html.twig']]];
        yield 'duplicate path' => [array_fill(0, 2, ['path' => 'storefront/base.html.twig', 'source' => 'layout'])];
    }
}
