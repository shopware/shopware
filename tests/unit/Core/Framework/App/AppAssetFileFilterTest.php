<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\AppAssetFileFilter;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AppAssetFileFilter::class)]
class AppAssetFileFilterTest extends TestCase
{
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
        yield 'locale part that is no extension' => ['messages.pl.json', true];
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
        yield 'htm document' => ['pages/index.htm', false];
        yield 'xml document' => ['data/feed.xml', false];
        yield 'pdf document' => ['docs/manual.pdf', false];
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
        yield 'php extension followed by a publishable extension' => ['readme.php.txt', false];
        yield 'php extension between other extensions' => ['readme.txt.php.css', false];
        yield 'mixed case compound php extension' => ['image.PHP.jpg', false];
        yield 'versioned php extension before an image extension' => ['image.php9.jpg', false];
        yield 'phtm before an image extension' => ['image.phtm.jpg', false];
        yield 'htaccess' => ['.htaccess', false];
        yield 'htaccess in a subdirectory' => ['js/.htaccess', false];
        yield 'htpasswd' => ['.htpasswd', false];
        yield 'user ini' => ['.user.ini', false];
        yield 'web config' => ['web.config', false];
        yield 'upper case web config' => ['Web.Config', false];
    }

    #[DataProvider('fileProvider')]
    public function testIsPublishable(string $path, bool $publishable): void
    {
        static::assertSame($publishable, AppAssetFileFilter::isPublishable($path));
    }
}
