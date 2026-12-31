<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\AppAssetFileFilter;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Yaml\Yaml;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AppAssetFileFilter::class)]
class AppAssetFileFilterTest extends TestCase
{
    /**
     * @var array<array-key, mixed>|null
     */
    private static ?array $defaultAllowedExtensions = null;

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function fileProvider(): iterable
    {
        yield 'stylesheet' => ['css/all.css', true];
        yield 'script' => ['js/app.js', true];
        yield 'script module' => ['js/app.mjs', true];
        yield 'source map' => ['js/app.js.map', true];
        yield 'required vite metadata' => ['storefront/components/.vite/build-meta.json', true];
        yield 'json data' => ['data/config.json', true];
        yield 'locale part that is no extension' => ['messages.de.json', true];
        yield 'web manifest' => ['site.webmanifest', true];
        yield 'web assembly' => ['wasm/module.wasm', true];
        yield 'text file' => ['LICENSE.txt', true];
        yield 'php mentioned in the base name only' => ['phpinfo.txt', true];
        yield 'image' => ['images/logo.png', true];
        yield 'upper case image extension' => ['images/LOGO.PNG', true];
        yield 'svg image' => ['icons/cart.svg', true];
        yield 'favicon' => ['favicon.ico', true];
        yield 'font' => ['fonts/icons.woff2', true];
        yield 'video' => ['video/teaser.mp4', true];
        yield 'audio' => ['audio/notification.mp3', true];
        yield 'dotfile with a publishable extension' => ['.hidden.txt', true];

        yield 'html document' => ['pages/index.html', false];
        yield 'html document with an upper case extension' => ['pages/INDEX.HTML', false];
        yield 'htm document' => ['pages/index.htm', false];
        yield 'xml document' => ['data/feed.xml', false];
        yield 'pdf document' => ['docs/manual.pdf', true];
        yield 'pdf.js character map' => ['pdfviewer/web/cmaps/78-H.bcmap', true];
        yield 'pdf.js locale' => ['pdfviewer/web/locale/de/viewer.properties', true];
        yield 'archive' => ['dist.zip', false];
        yield 'file without an extension' => ['LICENSE', false];
        yield 'dotfile without a publishable extension' => ['.gitkeep', false];
        yield 'unknown extension similar to php' => ['x.phpx', false];
        yield 'php script' => ['index.php', false];
        yield 'php script in a subdirectory' => ['js/vendor/index.php', false];
        yield 'php script with a windows path' => ['js\\vendor\\index.php', false];
        yield 'upper case php script' => ['INDEX.PHP', false];
        yield 'versioned php extension' => ['index.php7', false];
        yield 'phtml' => ['page.phtml', false];
        yield 'phar archive' => ['archive.phar', false];
        yield 'cgi script' => ['run.cgi', false];
        yield 'server side include' => ['page.shtml', false];
        yield 'perl extension before a script extension' => ['x.pl.js', false];
        yield 'python extension before an image extension' => ['x.py.png', false];
        yield 'ruby extension before a stylesheet extension' => ['x.rb.css', false];
        yield 'shell extension before a text extension' => ['x.sh.txt', false];
        yield 'asp extension before a stylesheet extension' => ['x.asp.css', false];
        yield 'aspx extension before a json extension' => ['x.aspx.json', false];
        yield 'jsp extension before an image extension' => ['x.JSP.jpg', false];
        yield 'jspx extension before a script extension' => ['x.jspx.js', false];
        yield 'cfm extension before an image extension' => ['x.cfm.png', false];
        yield 'cfc extension before a stylesheet extension' => ['x.cfc.css', false];
        yield 'ashx extension before an image extension' => ['x.ashx.png', false];
        yield 'asmx extension before a json extension' => ['x.asmx.json', false];
        yield 'asa extension before a text extension' => ['x.asa.txt', false];
        yield 'cer extension before an image extension' => ['x.cer.jpg', false];
        yield 'cshtml extension before a stylesheet extension' => ['x.cshtml.css', false];
        yield 'php extension with trailing dot' => ['x.php.', false];
        yield 'php extension with trailing whitespace before an image extension' => ['x.php .jpg', false];
        yield 'php extension followed by a publishable extension' => ['readme.php.txt', false];
        yield 'php extension between other extensions' => ['readme.txt.php.css', false];
        yield 'mixed case compound php extension' => ['image.PHP.jpg', false];
        yield 'versioned php extension before an image extension' => ['image.php9.jpg', false];
        yield 'phtm before an image extension' => ['image.phtm.jpg', false];
        yield 'htaccess' => ['.htaccess', false];
        yield 'upper case htaccess' => ['.HTACCESS', false];
        yield 'htaccess in a subdirectory' => ['js/.htaccess', false];
        yield 'htpasswd' => ['.htpasswd', false];
        yield 'user ini' => ['.user.ini', false];
        yield 'web config' => ['web.config', false];
        yield 'upper case web config' => ['Web.Config', false];
    }

    #[DataProvider('fileProvider')]
    public function testIsPublishableWithTheDefaultConfiguration(string $path, bool $publishable): void
    {
        $filter = new AppAssetFileFilter(self::getDefaultAllowedExtensions());

        static::assertSame($publishable, $filter->isPublishable($path));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function webAssetProvider(): iterable
    {
        yield 'stylesheet' => ['css/all.css', true];
        yield 'script' => ['js/app.js', true];
        yield 'font' => ['fonts/icons.woff2', true];
        yield 'json data' => ['data/config.json', true];
        yield 'image' => ['images/logo.png', false];
        yield 'text file' => ['LICENSE.txt', false];
        yield 'php script' => ['index.php', false];
    }

    #[DataProvider('webAssetProvider')]
    public function testWithoutAllowedExtensionsOnlyWebAssetsArePublishable(string $path, bool $publishable): void
    {
        static::assertSame($publishable, (new AppAssetFileFilter())->isPublishable($path));
    }

    public function testConfiguredExtensionsArePublishable(): void
    {
        $filter = new AppAssetFileFilter(['html', ' .ZIP ', '', '.']);

        static::assertTrue($filter->isPublishable('pages/index.html'));
        static::assertTrue($filter->isPublishable('pages/INDEX.HTML'));
        static::assertTrue($filter->isPublishable('dist.zip'));
        static::assertTrue($filter->isPublishable('css/all.css'));
        static::assertFalse($filter->isPublishable('images/logo.png'));
        static::assertFalse($filter->isPublishable('LICENSE'));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function configuredUnsafeFileProvider(): iterable
    {
        yield 'php extension before a configured extension' => [['html'], 'x.php.html'];
        yield 'php extension configured' => [['php'], 'index.php'];
        yield 'versioned php extension configured' => [['php8'], 'index.php8'];
        yield 'phtml extension configured' => [['phtml'], 'page.phtml'];
        yield 'script extension configured' => [['pl'], 'run.pl'];
        yield 'htaccess as extension configured' => [['htaccess'], '.htaccess'];
        yield 'web config extension configured' => [['config'], 'web.config'];
        yield 'user ini extension configured' => [['ini'], '.user.ini'];
    }

    /**
     * @param list<string> $allowedExtensions
     */
    #[DataProvider('configuredUnsafeFileProvider')]
    public function testUnsafeFilesStayRejectedWhenTheirExtensionIsConfigured(array $allowedExtensions, string $path): void
    {
        static::assertFalse((new AppAssetFileFilter($allowedExtensions))->isPublishable($path));
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function getDefaultAllowedExtensions(): array
    {
        if (self::$defaultAllowedExtensions !== null) {
            return self::$defaultAllowedExtensions;
        }

        $config = Yaml::parseFile(__DIR__ . '/../../../../../src/Core/Framework/Resources/config/packages/shopware.yaml');
        static::assertIsArray($config);

        $allowedExtensions = $config['shopware']['filesystem']['allowed_extensions'] ?? null;
        static::assertIsArray($allowedExtensions);

        return self::$defaultAllowedExtensions = $allowedExtensions;
    }
}
