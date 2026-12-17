<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Util;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Filesystem;
use Shopware\Core\Framework\Util\UtilException;
use Symfony\Component\Filesystem\Filesystem as Io;
use Symfony\Component\Filesystem\Path;

/**
 * @internal
 */
#[Package('framework')]
class FilesystemTest extends TestCase
{
    private Io $io;

    private string $root;

    protected function setUp(): void
    {
        $this->io = new Io();

        $this->root = Path::join(sys_get_temp_dir(), uniqid('util-filesystem-', true));

        $this->io->mkdir($this->root);

        $this->root = (string) realpath($this->root);
    }

    protected function tearDown(): void
    {
        $this->io->remove($this->root);
    }

    public function testPathsOutsideTheLocationAreNotAccessible(): void
    {
        $this->io->dumpFile($this->root . '/outside.txt', 'secret');
        $this->io->mkdir($this->root . '/app');

        $fs = new Filesystem($this->root . '/app');

        static::assertFalse($fs->has('../outside.txt'));
        static::assertFalse($fs->has('folder/../../outside.txt'));
        static::assertFalse($fs->has('..', 'outside.txt'));
        static::assertFalse($fs->hasFile('../outside.txt'));

        static::expectExceptionObject(UtilException::cannotFindFileInFilesystem('../outside.txt', $this->root . '/app'));

        $fs->read('../outside.txt');
    }

    public function testPathsOutsideTheLocationAreAccessibleWithoutRestriction(): void
    {
        $this->io->dumpFile($this->root . '/node_modules/package/index.scss', 'scss');
        $this->io->mkdir($this->root . '/plugin');

        $fs = new Filesystem($this->root . '/plugin', restrictToLocation: false);

        static::assertTrue($fs->has('../node_modules/package/index.scss'));
        static::assertSame('scss', $fs->read('../node_modules/package/index.scss'));
    }

    public function testNestedAndNormalizedPathsInsideTheLocationAreAccessible(): void
    {
        $this->io->dumpFile($this->root . '/app/Resources/config/icon.png', 'icon');

        $fs = new Filesystem($this->root . '/app');

        static::assertTrue($fs->hasFile('Resources/config/icon.png'));
        static::assertTrue($fs->hasFile('Resources/./config/../config/icon.png'));
        static::assertTrue($fs->hasFile('Resources/config/../../Resources/config/icon.png'));
    }

    public function testAbsolutePathsAreResolvedInsideTheLocation(): void
    {
        $this->io->dumpFile($this->root . '/outside.txt', 'secret');
        $this->io->dumpFile($this->root . '/app/inside.txt', 'inside');

        $fs = new Filesystem($this->root . '/app');

        static::assertFalse($fs->has($this->root . '/outside.txt'));
        static::assertTrue($fs->has('/inside.txt'));
        static::assertSame('inside', $fs->read('/inside.txt'));
    }
}
