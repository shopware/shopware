<?php declare(strict_types=1);

namespace Shopware\Storefront\Theme;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal - may be changed in the future
 */
#[Package('discovery')]
abstract class AbstractScssCompiler
{
    final public const OUTPUT_STYLE_EXPANDED = 'expanded';
    final public const OUTPUT_STYLE_COMPRESSED = 'compressed';

    abstract public function compileString(
        AbstractCompilerConfiguration $config,
        string $scss,
        ?string $path = null
    ): string;
}
