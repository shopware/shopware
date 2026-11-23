<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App;

use Shopware\Core\Framework\Log\Package;

/**
 * Decides which files of an app may be published to the public filesystem: the files of its "Resources/public" directory,
 * the assets and the compiled script files of its theme.
 * Apps are not trusted code, and the public filesystem is served by the web server, so an app may only publish the asset types
 * a storefront needs, and never a file the server could execute as a script or one that configures the server for the directory
 * it is published to. Every part of the file name counts as extension there, as a handler matched by extension executes
 * "index.php.txt" as well, although its last extension is publishable.
 * Bundles are trusted code and publish their files as they are.
 *
 * @internal
 */
#[Package('framework')]
class AppAssetFileFilter
{
    /**
     * The asset types an app may publish, by the last extension of the file name: stylesheets, scripts with their source maps and data,
     * images, fonts and a few media formats. HTML is not among them, as a published HTML document would run scripts on the origin of the shop.
     */
    private const PUBLISHABLE_EXTENSIONS = [
        'css', 'js', 'mjs', 'map', 'json', 'webmanifest', 'wasm', 'txt',
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico',
        'woff', 'woff2', 'ttf', 'otf', 'eot',
        'mp4', 'webm', 'mp3', 'ogg', 'wav',
    ];

    /**
     * Extensions a web server may execute as a script, checked on every part of the file name
     */
    private const EXECUTABLE_EXTENSIONS = ['phtml', 'phps', 'pht', 'phtm', 'phar', 'cgi', 'fcgi', 'shtml', 'shtm'];

    /**
     * Files that configure the web server or PHP for the directory they are located in
     */
    private const SERVER_CONFIGURATION_FILES = ['.htaccess', '.htpasswd', '.user.ini', 'web.config'];

    /**
     * @param string $path The path or name of the file inside the app, only the file name decides
     */
    public static function isPublishable(string $path): bool
    {
        $fileName = mb_strtolower(basename(str_replace('\\', '/', $path)));

        if (\in_array($fileName, self::SERVER_CONFIGURATION_FILES, true)) {
            return false;
        }

        $extensions = explode('.', $fileName);
        // the first part is the base name, which is no extension
        array_shift($extensions);

        if ($extensions === [] || !\in_array($extensions[\count($extensions) - 1], self::PUBLISHABLE_EXTENSIONS, true)) {
            return false;
        }

        foreach ($extensions as $extension) {
            if (preg_match('/^php[0-9]*$/D', $extension) === 1 || \in_array($extension, self::EXECUTABLE_EXTENSIONS, true)) {
                return false;
            }
        }

        return true;
    }
}
