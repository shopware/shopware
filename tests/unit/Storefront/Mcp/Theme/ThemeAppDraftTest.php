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

    public function testTheStylesheetUrlChangesOnlyWithItsContent(): void
    {
        $meta = 'Resources/views/storefront/layout/meta.html.twig';
        $first = (new ThemeAppDraft('Store', '.hero { display: grid; }', []))->files();
        $sameStyles = (new ThemeAppDraft('Store', '.hero { display: grid; }', [], version: '1.1.0'))->files();
        $newStyles = (new ThemeAppDraft('Store', '.hero { display: flex; }', [], version: '1.1.0'))->files();

        static::assertMatchesRegularExpression('~asset\(\'assets/theme-design\.css\?v=[a-f0-9]+\', \'theme\'\)~', $first[$meta]);
        static::assertSame($first[$meta], $sameStyles[$meta]);
        static::assertNotSame($first[$meta], $newStyles[$meta]);
        static::assertSame(array_keys($first), array_keys($newStyles));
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

    public function testABrandColorAloneBecomesThePrimaryColorOfTheTheme(): void
    {
        $draft = new ThemeAppDraft('Store', '', [], '#12685b');
        static::assertNull($draft->error());

        $files = $draft->files();
        $theme = json_decode($files['Resources/theme.json'], true, flags: \JSON_THROW_ON_ERROR);
        static::assertSame(['fields' => ['sw-color-brand-primary' => ['value' => '#12685b']]], $theme['config']);
        static::assertSame(['@Storefront'], $theme['asset']);
        static::assertSame(['Resources/theme.json', 'manifest.xml'], array_keys($files));
    }

    #[DataProvider('invalidDrafts')]
    public function testRejectsInvalidDrafts(ThemeAppDraft $draft, string $message): void
    {
        static::assertSame($message, $draft->error());
    }

    /**
     * @return iterable<string, array{ThemeAppDraft, string}>
     */
    public static function invalidDrafts(): iterable
    {
        $name = 'Use a single-line theme name of 1 to 80 characters.';
        yield 'blank label' => [new ThemeAppDraft(' ', '.a {}', []), $name];
        yield 'too long label' => [new ThemeAppDraft(str_repeat('a', 81), '.a {}', []), $name];
        yield 'multi-line label' => [new ThemeAppDraft("Store\nTheme", '.a {}', []), $name];
        yield 'version with a prefix' => [new ThemeAppDraft('Store', '.a {}', [], version: 'v1.0.0'), 'Use a numeric major.minor.patch version.'];
        yield 'version with leading zero' => [new ThemeAppDraft('Store', '.a {}', [], version: '1.01.0'), 'Use a numeric major.minor.patch version.'];
        yield 'stylesheet not in UTF-8' => [new ThemeAppDraft('Store', "\xff", []), 'Use UTF-8 for the stylesheet.'];
        yield 'short brand color' => [new ThemeAppDraft('Store', '', [], '#fff'), 'Enter a six-digit hex brand color, for example #12685b.'];
        yield 'nothing to export' => [new ThemeAppDraft('Store', '', []), 'Supply a stylesheet, a template or a brand color.'];
        yield 'too many templates' => [new ThemeAppDraft('Store', '', array_map(static fn (int $i): array => ['path' => 'storefront/t' . $i . '.html.twig', 'source' => 'x'], range(1, 33))), 'Supply a list of up to 32 Storefront templates.'];
        yield 'templates keyed by path' => [new ThemeAppDraft('Store', '', ['storefront/base.html.twig' => ['path' => 'storefront/base.html.twig', 'source' => 'x']]), 'Supply a list of up to 32 Storefront templates.'];
        yield 'own meta template next to the stylesheet' => [new ThemeAppDraft('Store', '.a {}', [['path' => 'storefront/layout/meta.html.twig', 'source' => 'x']]), 'The supplied stylesheet uses storefront/layout/meta.html.twig. Include your own stylesheet link when overriding that template.'];
        yield 'sources above 256 KiB' => [new ThemeAppDraft('Store', str_repeat('a', 262145), []), 'The combined Twig and CSS source exceeds 256 KiB.'];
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
