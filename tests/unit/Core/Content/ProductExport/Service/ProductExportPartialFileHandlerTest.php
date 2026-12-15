<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ProductExport\Service;

use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductExport\Service\ProductExportPartialFileHandler;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductExportPartialFileHandler::class)]
class ProductExportPartialFileHandlerTest extends TestCase
{
    private const PARTIAL_FILE = 'export/feed.xml.partial';

    private const FINAL_FILE = 'export/feed.xml';

    public function testFinalizeWritesHeaderBatchesInOffsetOrderAndFooter(): void
    {
        $fileSystem = new Filesystem(new InMemoryFilesystemAdapter());
        $handler = new ProductExportPartialFileHandler($fileSystem);

        $handler->writeBatch(self::PARTIAL_FILE, 0, '<first/>');
        $handler->writeBatch(self::PARTIAL_FILE, 9, '<second/>');
        $handler->writeBatch(self::PARTIAL_FILE, 10, '<third/>');
        $handler->finalize(self::PARTIAL_FILE, self::FINAL_FILE, '<feed>', '</feed>');

        static::assertSame('<feed><first/><second/><third/></feed>', $fileSystem->read(self::FINAL_FILE));
        static::assertSame([self::FINAL_FILE], $this->listFiles($fileSystem));
    }

    public function testFinalizeWithoutBatchesWritesHeaderAndFooter(): void
    {
        $fileSystem = new Filesystem(new InMemoryFilesystemAdapter());

        (new ProductExportPartialFileHandler($fileSystem))->finalize(self::PARTIAL_FILE, self::FINAL_FILE, '<feed>', '</feed>');

        static::assertSame('<feed></feed>', $fileSystem->read(self::FINAL_FILE));
    }

    public function testFirstBatchRemovesTheBatchesOfAPreviousRun(): void
    {
        $fileSystem = new Filesystem(new InMemoryFilesystemAdapter());
        $handler = new ProductExportPartialFileHandler($fileSystem);

        $handler->writeBatch(self::PARTIAL_FILE, 0, '<old-first/>');
        $handler->writeBatch(self::PARTIAL_FILE, 5, '<old-second/>');
        $handler->writeBatch(self::PARTIAL_FILE, 7, '<old-third/>');

        $handler->writeBatch(self::PARTIAL_FILE, 0, '<first/>');
        $handler->writeBatch(self::PARTIAL_FILE, 5, '<second/>');
        $handler->finalize(self::PARTIAL_FILE, self::FINAL_FILE, '<feed>', '</feed>');

        static::assertSame('<feed><first/><second/></feed>', $fileSystem->read(self::FINAL_FILE));
    }

    public function testWritingABatchAgainReplacesIt(): void
    {
        $fileSystem = new Filesystem(new InMemoryFilesystemAdapter());
        $handler = new ProductExportPartialFileHandler($fileSystem);

        $handler->writeBatch(self::PARTIAL_FILE, 0, '<first/>');
        $handler->writeBatch(self::PARTIAL_FILE, 5, '<second/>');
        $handler->writeBatch(self::PARTIAL_FILE, 5, '<second/>');
        $handler->finalize(self::PARTIAL_FILE, self::FINAL_FILE, '<feed>', '</feed>');

        static::assertSame('<feed><first/><second/></feed>', $fileSystem->read(self::FINAL_FILE));
    }

    public function testFinalizeKeepsTheContentOfAPartialFileWrittenBeforeTheBatchFiles(): void
    {
        $fileSystem = new Filesystem(new InMemoryFilesystemAdapter());
        $fileSystem->write(self::PARTIAL_FILE, '<first/><second/>');
        $handler = new ProductExportPartialFileHandler($fileSystem);

        $handler->writeBatch(self::PARTIAL_FILE, 400, '<third/>');
        $handler->finalize(self::PARTIAL_FILE, self::FINAL_FILE, '<feed>', '</feed>');

        static::assertSame('<feed><first/><second/><third/></feed>', $fileSystem->read(self::FINAL_FILE));
        static::assertSame([self::FINAL_FILE], $this->listFiles($fileSystem));
    }

    public function testFirstBatchRemovesAPartialFileWrittenBeforeTheBatchFiles(): void
    {
        $fileSystem = new Filesystem(new InMemoryFilesystemAdapter());
        $fileSystem->write(self::PARTIAL_FILE, '<old/>');
        $handler = new ProductExportPartialFileHandler($fileSystem);

        $handler->writeBatch(self::PARTIAL_FILE, 0, '<first/>');
        $handler->finalize(self::PARTIAL_FILE, self::FINAL_FILE, '<feed>', '</feed>');

        static::assertSame('<feed><first/></feed>', $fileSystem->read(self::FINAL_FILE));
    }

    public function testFinalizeReplacesTheExistingFeed(): void
    {
        $fileSystem = new Filesystem(new InMemoryFilesystemAdapter());
        $fileSystem->write(self::FINAL_FILE, '<previous/>');
        $handler = new ProductExportPartialFileHandler($fileSystem);

        $handler->writeBatch(self::PARTIAL_FILE, 0, '<first/>');
        $handler->finalize(self::PARTIAL_FILE, self::FINAL_FILE, '<feed>', '</feed>');

        static::assertSame('<feed><first/></feed>', $fileSystem->read(self::FINAL_FILE));
        static::assertSame([self::FINAL_FILE], $this->listFiles($fileSystem));
    }

    public function testFinalizeAcceptsAnAdapterThatClosesTheWrittenStream(): void
    {
        $fileSystem = new Filesystem(new class extends InMemoryFilesystemAdapter {
            public function writeStream(string $path, $contents, Config $config): void
            {
                parent::writeStream($path, $contents, $config);
                fclose($contents);
            }
        });
        $handler = new ProductExportPartialFileHandler($fileSystem);
        $handler->writeBatch(self::PARTIAL_FILE, 0, '<first/>');

        $handler->finalize(self::PARTIAL_FILE, self::FINAL_FILE, '<feed>', '</feed>');

        static::assertSame('<feed><first/></feed>', $fileSystem->read(self::FINAL_FILE));
        static::assertSame([self::FINAL_FILE], $this->listFiles($fileSystem));
    }

    public function testFailedMoveRemovesTheTemporaryFileAndKeepsTheBatches(): void
    {
        $fileSystem = new Filesystem(new class extends InMemoryFilesystemAdapter {
            public function move(string $source, string $destination, Config $config): void
            {
                throw UnableToMoveFile::fromLocationTo($source, $destination);
            }
        });
        $fileSystem->write(self::FINAL_FILE, '<previous/>');
        $handler = new ProductExportPartialFileHandler($fileSystem);
        $handler->writeBatch(self::PARTIAL_FILE, 0, '<first/>');

        $this->expectException(UnableToMoveFile::class);

        try {
            $handler->finalize(self::PARTIAL_FILE, self::FINAL_FILE, '<feed>', '</feed>');
        } finally {
            static::assertSame('<previous/>', $fileSystem->read(self::FINAL_FILE));
            static::assertSame(
                [self::FINAL_FILE, self::PARTIAL_FILE . '.batches/00000000000000000000'],
                $this->listFiles($fileSystem)
            );
        }
    }

    public function testIncompleteBatchCopyKeepsTheFeedAndTheBatches(): void
    {
        $fileSystem = new Filesystem(new class extends InMemoryFilesystemAdapter {
            public function readStream(string $path)
            {
                $stream = fopen('php://memory', 'w+b');
                \assert(\is_resource($stream));
                fwrite($stream, substr($this->read($path), 0, 3));
                rewind($stream);

                return $stream;
            }
        });
        $fileSystem->write(self::FINAL_FILE, '<previous/>');
        $handler = new ProductExportPartialFileHandler($fileSystem);
        $handler->writeBatch(self::PARTIAL_FILE, 0, '<first/>');

        $this->expectException(UnableToReadFile::class);

        try {
            $handler->finalize(self::PARTIAL_FILE, self::FINAL_FILE, '<feed>', '</feed>');
        } finally {
            static::assertSame('<previous/>', $fileSystem->read(self::FINAL_FILE));
            static::assertSame(
                [self::FINAL_FILE, self::PARTIAL_FILE . '.batches/00000000000000000000'],
                $this->listFiles($fileSystem)
            );
        }
    }

    public function testFailedCleanupKeepsThePublishedFeed(): void
    {
        $fileSystem = new Filesystem(new class extends InMemoryFilesystemAdapter {
            public function deleteDirectory(string $path): void
            {
                throw UnableToDeleteDirectory::atLocation($path);
            }
        });
        $handler = new ProductExportPartialFileHandler($fileSystem);
        $handler->writeBatch(self::PARTIAL_FILE, 200, '<second/>');

        $handler->finalize(self::PARTIAL_FILE, self::FINAL_FILE, '<feed>', '</feed>');

        static::assertSame('<feed><second/></feed>', $fileSystem->read(self::FINAL_FILE));
    }

    /**
     * @return list<string>
     */
    private function listFiles(Filesystem $fileSystem): array
    {
        $files = $fileSystem->listContents('export', true)
            ->filter(static fn (StorageAttributes $attributes): bool => $attributes->isFile())
            ->map(static fn (StorageAttributes $attributes): string => $attributes->path())
            ->toArray();

        sort($files);

        return $files;
    }
}
