<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Theme;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Theme\AbstractScssCompiler;
use Shopware\Storefront\Theme\CompilerConfiguration;
use Shopware\Storefront\Theme\ShyimScssPhpCompiler;
use Shyim\ScssPhp\Exception\SassException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ShyimScssPhpCompiler::class)]
class ShyimScssPhpCompilerTest extends TestCase
{
    public function testCompilesExpandedByDefault(): void
    {
        $css = (new ShyimScssPhpCompiler())->compileString(
            new CompilerConfiguration([]),
            '$background: #123456; .a { background-color: $background; }'
        );

        static::assertSame(".a {\n  background-color: #123456;\n}", trim($css));
    }

    public function testOutputStyleDoesNotLeakIntoNextCompilation(): void
    {
        $compiler = new ShyimScssPhpCompiler();
        $scss = '.a { color: #123456; }';

        $compressed = $compiler->compileString(
            new CompilerConfiguration(['outputStyle' => AbstractScssCompiler::OUTPUT_STYLE_COMPRESSED]),
            $scss
        );
        $expanded = $compiler->compileString(new CompilerConfiguration([]), $scss);

        static::assertSame('.a{color:#123456}', trim($compressed));
        static::assertSame(".a {\n  color: #123456;\n}", trim($expanded));
    }

    public function testCompilesSassModules(): void
    {
        $css = (new ShyimScssPhpCompiler())->compileString(
            new CompilerConfiguration(['outputStyle' => AbstractScssCompiler::OUTPUT_STYLE_COMPRESSED]),
            '@use "sass:math"; .a { width: math.div(10px, 4); }'
        );

        static::assertSame('.a{width:2.5px}', trim($css));
    }

    public function testUsesSlashAsDivision(): void
    {
        $css = (new ShyimScssPhpCompiler())->compileString(
            new CompilerConfiguration(['outputStyle' => AbstractScssCompiler::OUTPUT_STYLE_COMPRESSED]),
            '$gap: 10px; .a { width: $gap / 4; }'
        );

        static::assertSame('.a{width:2.5px}', trim($css));
    }

    public function testCompilesWithoutCacheIfDirectoryIsNotWritable(): void
    {
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->expects($this->once())
            ->method('mkdir')
            ->with('/theme-scss', 0700)
            ->willThrowException(new IOException('read-only'));

        $css = (new ShyimScssPhpCompiler('/theme-scss', $filesystem))->compileString(
            new CompilerConfiguration(['importPaths' => ['/styles']]),
            '.a { color: #123456; }'
        );

        static::assertSame(".a {\n  color: #123456;\n}", trim($css));
    }

    public function testDoesNotCacheWithoutImportPaths(): void
    {
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->expects($this->never())->method('mkdir');

        (new ShyimScssPhpCompiler('/theme-scss', $filesystem))->compileString(
            new CompilerConfiguration(['importPaths' => []]),
            '.a { color: #123456; }'
        );
    }

    public function testCallsImportPathCallback(): void
    {
        $requested = [];

        try {
            (new ShyimScssPhpCompiler())->compileString(
                new CompilerConfiguration(['importPaths' => [
                    static function (string $path) use (&$requested): ?string {
                        $requested[] = $path;

                        return null;
                    },
                ]]),
                '@import "~vendor/missing";'
            );
            static::fail('A missing import has to fail the compilation');
        } catch (SassException) {
            static::assertSame(['~vendor/missing'], $requested);
        }
    }
}
