<?php declare(strict_types=1);

namespace Shopware\Storefront\Theme;

use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
class ScssCompilerFactory
{
    public function __construct(
        private readonly AbstractScssCompiler $legacyCompiler,
        private readonly AbstractScssCompiler $compiler,
    ) {
    }

    public function create(): AbstractScssCompiler
    {
        // @deprecated tag:v6.8.0 - Remove this factory together with `ScssPhpCompiler`, the `THEME_SCSS_COMPILER` flag and the `scssphp/scssphp` package
        if (!Feature::isActive('THEME_SCSS_COMPILER')) {
            return $this->legacyCompiler;
        }

        return $this->compiler;
    }
}
