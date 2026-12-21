<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\ProductExport\Service;

use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductExport\Service\ProductExportFileHandler;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductExportFileHandler::class)]
class ProductExportFileHandlerTest extends TestCase
{
    private const PARTIAL_SIZE = 32 * 1024 * 1024;

    private const MAX_PEAK_GROWTH = 8 * 1024 * 1024;

    private string $directory;

    private Filesystem $fileSystem;

    private ProductExportFileHandler $handler;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/' . Uuid::randomHex();
        $this->fileSystem = new Filesystem(new LocalFilesystemAdapter($this->directory));
        $this->fileSystem->write('export/feed.xml.partial', str_repeat('x', self::PARTIAL_SIZE));
        $this->handler = new ProductExportFileHandler($this->fileSystem, 'export', new MockClock());
    }

    protected function tearDown(): void
    {
        $this->fileSystem->deleteDirectory('export');
        rmdir($this->directory);
    }

    public function testAppendDoesNotReadTheExistingFileIntoMemory(): void
    {
        memory_reset_peak_usage();
        $memoryBefore = memory_get_usage();

        $this->handler->writeProductExportContent('<item>last</item>', 'export/feed.xml.partial', true);

        static::assertLessThan(self::MAX_PEAK_GROWTH, memory_get_peak_usage() - $memoryBefore);
        static::assertSame(self::PARTIAL_SIZE + 17, $this->fileSystem->fileSize('export/feed.xml.partial'));
    }

    public function testFinalizeDoesNotReadThePartialFileIntoMemory(): void
    {
        memory_reset_peak_usage();
        $memoryBefore = memory_get_usage();

        $this->handler->finalizePartialProductExport('export/feed.xml.partial', 'export/feed.xml', '<h>', '</h>');

        static::assertLessThan(self::MAX_PEAK_GROWTH, memory_get_peak_usage() - $memoryBefore);
        static::assertSame(self::PARTIAL_SIZE + 7, $this->fileSystem->fileSize('export/feed.xml'));
    }
}
