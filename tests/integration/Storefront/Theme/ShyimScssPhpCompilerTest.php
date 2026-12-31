<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Theme;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Storefront\Theme\CompilerConfiguration;
use Shopware\Storefront\Theme\ShyimScssPhpCompiler;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[Package('discovery')]
class ShyimScssPhpCompilerTest extends TestCase
{
    private Filesystem $filesystem;

    private string $directory;

    private ShyimScssPhpCompiler $compiler;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->directory = sys_get_temp_dir() . '/scss-compiler-' . Uuid::randomHex();
        $this->filesystem->mkdir([$this->directory . '/styles', $this->directory . '/cache']);
        $this->filesystem->dumpFile($this->directory . '/styles/_button.scss', '.button { color: $color; }');

        $this->compiler = new ShyimScssPhpCompiler($this->directory . '/cache/scss', $this->filesystem);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->directory);
    }

    public function testCachedStylesheetUsesCurrentVariables(): void
    {
        static::assertSame(".button {\n  color: red;\n}", $this->compile('red'));
        static::assertCount(2, glob($this->directory . '/cache/scss/*.php') ?: []);

        static::assertSame(".button {\n  color: blue;\n}", $this->compile('blue'));
    }

    public function testChangedImportInvalidatesCache(): void
    {
        $this->compile('red');
        $this->filesystem->dumpFile($this->directory . '/styles/_button.scss', '.link { color: $color; }');

        static::assertSame(".link {\n  color: red;\n}", $this->compile('red'));
    }

    public function testCompilesWithoutCacheIfDirectoryIsWritableByOthers(): void
    {
        $this->filesystem->mkdir($this->directory . '/cache/scss');
        $this->filesystem->chmod($this->directory . '/cache/scss', 0777);

        static::assertSame(".button {\n  color: red;\n}", $this->compile('red'));
        static::assertSame([], glob($this->directory . '/cache/scss/*'));
    }

    private function compile(string $color): string
    {
        return trim($this->compiler->compileString(
            new CompilerConfiguration(['importPaths' => [$this->directory . '/styles']]),
            '$color: ' . $color . '; @import "button";'
        ));
    }
}
