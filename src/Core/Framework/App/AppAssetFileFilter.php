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
 * The publishable types are the web code types only apps ship (stylesheets, scripts, fonts, ...) and the content types a shop
 * allows as public files in "shopware.filesystem.allowed_extensions" (images, audio, video, documents), which media uploads use as well.
 * The two lists are not merged into one: the media list lacks stylesheets, scripts and fonts, and adding them there would widen
 * what media uploads accept. HTML is not allowed by default, as a published HTML document runs scripts on the origin of the shop.
 * SVG stays allowed through the default list without media content validation because app themes and storefront assets rely on SVG
 * icons and graphics, and apps already run JavaScript on the storefront origin.
 * The configuration parameter is used instead of the MediaFileExtensionWhitelistEvent, as asset installation and theme compilation
 * run without a Context.
 *
 * @internal
 */
#[Package('framework')]
class AppAssetFileFilter
{
    /**
     * Web code types apps ship, which the media upload list does not contain.
     * "bcmap" and "properties" are data files of the pdf.js viewer used by app themes.
     */
    private const WEB_ASSET_EXTENSIONS = [
        'css', 'js', 'mjs', 'map', 'json', 'wasm', 'webmanifest',
        'woff', 'woff2', 'ttf', 'otf', 'eot',
        'bcmap', 'properties',
    ];

    /**
     * Extensions a web server may execute as a script, checked on every part of the file name
     */
    private const EXECUTABLE_EXTENSIONS = [
        'phtml', 'phps', 'pht', 'phtm', 'phar', 'cgi', 'fcgi', 'shtml', 'shtm',
        'pl', 'py', 'rb', 'sh', 'asp', 'aspx', 'jsp', 'jspx',
        'cfm', 'cfc', 'ashx', 'asmx', 'asa', 'cer', 'cshtml',
    ];

    /**
     * Files that configure the web server or PHP for the directory they are located in
     */
    private const SERVER_CONFIGURATION_FILES = ['.htaccess', '.htpasswd', '.user.ini', 'web.config'];

    /**
     * @var array<string, true>
     */
    private readonly array $publishableExtensions;

    /**
     * @param array<array-key, mixed> $allowedExtensions The value of "shopware.filesystem.allowed_extensions"
     */
    public function __construct(array $allowedExtensions = [])
    {
        $publishableExtensions = array_fill_keys(self::WEB_ASSET_EXTENSIONS, true);

        foreach ($allowedExtensions as $extension) {
            if (!\is_scalar($extension)) {
                continue;
            }

            $extension = mb_strtolower(ltrim(trim((string) $extension), '.'));

            if ($extension !== '') {
                $publishableExtensions[$extension] = true;
            }
        }

        $this->publishableExtensions = $publishableExtensions;
    }

    /**
     * @param string $path The path or name of the file inside the app, only the file name decides
     */
    public function isPublishable(string $path): bool
    {
        $fileName = mb_strtolower(basename(str_replace('\\', '/', $path)));

        if (\in_array($fileName, self::SERVER_CONFIGURATION_FILES, true)) {
            return false;
        }

        $extensions = explode('.', $fileName);
        // the first part is the base name, which is no extension
        array_shift($extensions);

        foreach ($extensions as $extension) {
            $normalizedExtension = trim($extension);
            if (preg_match('/^php[0-9]*$/D', $normalizedExtension) === 1 || \in_array($normalizedExtension, self::EXECUTABLE_EXTENSIONS, true)) {
                return false;
            }
        }

        return $extensions !== [] && isset($this->publishableExtensions[$extensions[\count($extensions) - 1]]);
    }
}
