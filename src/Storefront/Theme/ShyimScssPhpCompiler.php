<?php declare(strict_types=1);

namespace Shopware\Storefront\Theme;

use Shopware\Core\Framework\Log\Package;
use Shyim\ScssPhp\Compiler;
use Shyim\ScssPhp\OutputStyle;
use Shyim\ScssPhp\SassVersion;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal - may be changed in the future
 */
#[Package('discovery')]
class ShyimScssPhpCompiler extends AbstractScssCompiler
{
    /**
     * The theme compilation itself relies on `@import`, and Bootstrap 5 on the other features.
     * Theme developers cannot resolve these notices, and they would hide the relevant warnings.
     */
    private const SILENCED_DEPRECATIONS = [
        'import',
        'global-builtin',
        'color-functions',
        'slash-div',
        'if-function',
    ];

    /**
     * @param string|null $cacheDir directory for the code cache of parsed stylesheets, `null` disables the cache
     */
    public function __construct(
        private readonly ?string $cacheDir = null,
        private readonly Filesystem $filesystem = new Filesystem(),
    ) {
    }

    public function compileString(AbstractCompilerConfiguration $config, string $scss, ?string $path = null): string
    {
        $importPaths = $config->getValue('importPaths') ?? [];
        // The compiler is stateful, a new instance prevents that a configuration leaks into the next compilation.
        // Without imports there is nothing to reuse, and every validated theme config value would leave a cache file behind.
        $compiler = $importPaths === [] ? new Compiler() : $this->createCachedCompiler();
        // Bootstrap 5 relies on Sass 1 behavior, e.g. `/` as division
        $compiler->setSassVersion(SassVersion::V1);
        $compiler->setSilenceDeprecations(self::SILENCED_DEPRECATIONS);
        $compiler->setImportPaths($importPaths);

        $outputStyle = $config->getValue('outputStyle');

        if ($outputStyle === OutputStyle::COMPRESSED || $outputStyle === OutputStyle::EXPANDED) {
            $compiler->setOutputStyle($outputStyle);
        }

        return $compiler->compileString($scss, $path)->getCss();
    }

    private function createCachedCompiler(): Compiler
    {
        if ($this->cacheDir === null) {
            return new Compiler();
        }

        try {
            // The cache contains executable PHP, the compiler rejects directories that are writable by others.
            $this->filesystem->mkdir($this->cacheDir, 0700);

            return new Compiler(['cacheDir' => $this->cacheDir]);
        } catch (IOException|\InvalidArgumentException) {
            // The cache is optional, e.g. the directory can be read-only or owned by another system user.
            return new Compiler();
        }
    }
}
