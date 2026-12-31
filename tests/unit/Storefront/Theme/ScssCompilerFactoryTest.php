<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Theme;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Storefront\Theme\AbstractScssCompiler;
use Shopware\Storefront\Theme\ScssCompilerFactory;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ScssCompilerFactory::class)]
class ScssCompilerFactoryTest extends TestCase
{
    public function testCreatesNewCompilerWithFlag(): void
    {
        $legacyCompiler = static::createStub(AbstractScssCompiler::class);
        $compiler = static::createStub(AbstractScssCompiler::class);

        static::assertSame($compiler, (new ScssCompilerFactory($legacyCompiler, $compiler))->create());
    }

    /**
     * @deprecated tag:v6.8.0 - Remove together with `ScssPhpCompiler`
     */
    #[DisabledFeatures(['THEME_SCSS_COMPILER'])]
    public function testCreatesLegacyCompilerWithoutFlag(): void
    {
        $legacyCompiler = static::createStub(AbstractScssCompiler::class);
        $compiler = static::createStub(AbstractScssCompiler::class);

        static::assertSame($legacyCompiler, (new ScssCompilerFactory($legacyCompiler, $compiler))->create());
    }
}
