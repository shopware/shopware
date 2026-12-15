<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Mcp\Theme;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Mcp\Theme\ThemeAppDraft;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ThemeAppDraft::class)]
class ThemeAppDraftTest extends TestCase
{
    public function testDesignUpdatesKeepTheSameAppName(): void
    {
        $first = new ThemeAppDraft('Store', '.hero { display: grid; }', []);
        $revised = new ThemeAppDraft('Store', '.hero { display: flex; }', [], version: '1.1.0');

        static::assertSame($first->technicalName(), $revised->technicalName());
        static::assertStringContainsString('<version>1.1.0</version>', $revised->files()['manifest.xml']);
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
        static::assertSame('.hero { display: grid; }', $files['Resources/app/storefront/src/assets/theme-design.css']);
        static::assertStringContainsString('assets/theme-design.css', $files['Resources/views/storefront/layout/meta.html.twig']);
        static::assertSame(['@Storefront'], json_decode($files['Resources/theme.json'], true, flags: \JSON_THROW_ON_ERROR)['style']);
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
        yield 'scalar item' => [['invalid']];
        yield 'outside storefront views' => [[['path' => '../manifest.xml', 'source' => 'layout']]];
        yield 'non-template file' => [[['path' => 'storefront/file.txt', 'source' => 'layout']]];
        yield 'missing source' => [[['path' => 'storefront/base.html.twig']]];
        yield 'duplicate path' => [array_fill(0, 2, ['path' => 'storefront/base.html.twig', 'source' => 'layout'])];
    }
}
