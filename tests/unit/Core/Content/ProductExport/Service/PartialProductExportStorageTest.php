<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ProductExport\Service;

use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToDeleteDirectory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\ProductExportException;
use Shopware\Core\Content\ProductExport\Service\PartialProductExportStorage;
use Shopware\Core\Content\ProductExport\Service\ProductExportFileHandler;
use Shopware\Core\Content\ProductExport\Service\ProductExportFileHandlerInterface;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(PartialProductExportStorage::class)]
class PartialProductExportStorageTest extends TestCase
{
    private const RUN_ID = '018f6f36d2a0413497b334c53c53cc6f';

    private const CHUNK_DIRECTORY = 'export/feed.xml.chunks/' . self::RUN_ID;

    private const OTHER_RUN_ID = '018f6f36d2a0413497b334c53c53cc70';

    private const OTHER_RUN_CHUNK = 'export/feed.xml.chunks/' . self::OTHER_RUN_ID . '/00000000000000000000-00000000000000000200-6';

    private Filesystem $fileSystem;

    private PartialProductExportStorage $storage;

    private ProductExportEntity $productExport;

    protected function setUp(): void
    {
        $this->createStorage(new InMemoryFilesystemAdapter());

        $this->productExport = new ProductExportEntity();
        $this->productExport->setFileName('feed.xml');
    }

    public function testChunksAreNamedByTheirZeroPaddedCursorsAndTheirSize(): void
    {
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 950, 10000, $this->createBuffer('b'));

        static::assertSame('b', $this->fileSystem->read(self::CHUNK_DIRECTORY . '/00000000000000000950-00000000000000010000-1'));
    }

    public function testFinalizeAssemblesChunksInCursorOrder(): void
    {
        // Written out of order and with cursors of different length, which sort wrongly without padding
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 10000, 10200, $this->createBuffer('<c/>'));
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 0, 950, $this->createBuffer('<a/>'));
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 950, 10000, $this->createBuffer('<b/>'));

        $this->storage->finalize($this->productExport, self::RUN_ID, '<feed>', 10200, $this->createBuffer('<d/>'), '</feed>', $this->activeRun());

        static::assertSame('<feed><a/><b/><c/><d/></feed>', $this->fileSystem->read('export/feed.xml'));
        static::assertSame(['export/feed.xml'], $this->listFiles());
    }

    public function testRedeliveredWorkUnitOverwritesItsOwnChunk(): void
    {
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 0, 200, $this->createBuffer('<a/>'));
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 0, 200, $this->createBuffer('<a/>'));

        $this->storage->finalize($this->productExport, self::RUN_ID, '<feed>', 200, $this->createBuffer(''), '</feed>', $this->activeRun());

        static::assertSame('<feed><a/></feed>', $this->fileSystem->read('export/feed.xml'));
    }

    #[DataProvider('redeliveredWorkUnitProvider')]
    public function testRedeliveredWorkUnitWithAnotherEndDoesNotDuplicateProducts(int $lastStartCursor, string $lastContent): void
    {
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 0, 200, $this->createBuffer('<a/>'));

        // The first delivery renders two batches, its redelivery one, and both continue
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 200, 600, $this->createBuffer('<b/><c/>'));
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 200, 400, $this->createBuffer('<b/>'));
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 600, 800, $this->createBuffer('<d/>'));
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 400, 700, $this->createBuffer('<c/><d1/>'));

        $this->storage->finalize($this->productExport, self::RUN_ID, '<feed>', $lastStartCursor, $this->createBuffer($lastContent), '</feed>', $this->activeRun());

        static::assertSame('<feed><a/><b/><c/><d/><e/></feed>', str_replace('<d1/><d2/>', '<d/>', $this->fileSystem->read('export/feed.xml')));
        static::assertSame(['export/feed.xml'], $this->listFiles());
    }

    public static function redeliveredWorkUnitProvider(): \Generator
    {
        yield 'first delivery finishes the export' => [800, '<e/>'];
        yield 'redelivery finishes the export' => [700, '<d2/><e/>'];
    }

    public function testFinalizeKeepsThePublishedFeedWhenChunksAreMissing(): void
    {
        $this->fileSystem->write('export/feed.xml', '<feed><old/></feed>');
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 200, 400, $this->createBuffer('<b/>'));

        try {
            $this->storage->finalize($this->productExport, self::RUN_ID, '<feed>', 400, $this->createBuffer('<c/>'), '</feed>', $this->activeRun());
            static::fail('An incomplete feed was published');
        } catch (ProductExportException $exception) {
            static::assertSame(ProductExportException::INCOMPLETE_FEED_EXCEPTION, $exception->getErrorCode());
        }

        static::assertSame('<feed><old/></feed>', $this->fileSystem->read('export/feed.xml'));
    }

    public function testFinalizeReplacesThePublishedFeed(): void
    {
        $this->fileSystem->write('export/feed.xml', '<feed><old/></feed>');

        $this->storage->finalize($this->productExport, self::RUN_ID, '<feed>', 0, $this->createBuffer('<new/>'), '</feed>', $this->activeRun());

        static::assertSame('<feed><new/></feed>', $this->fileSystem->read('export/feed.xml'));
        static::assertSame(['export/feed.xml'], $this->listFiles());
    }

    public function testFinalizeSupportsFilesystemsThatCloseTheStream(): void
    {
        $this->createStorage(new StreamClosingFilesystemAdapter());
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 0, 200, $this->createBuffer('<a/>'));

        $this->storage->finalize($this->productExport, self::RUN_ID, '<feed>', 200, $this->createBuffer('<b/>'), '</feed>', $this->activeRun());

        static::assertSame('<feed><a/><b/></feed>', $this->fileSystem->read('export/feed.xml'));
        static::assertSame(['export/feed.xml'], $this->listFiles());
    }

    public function testFinalizePublishesThroughTheFileHandler(): void
    {
        $this->fileSystem->write('export/feed.xml', '<feed><old/></feed>');
        $storage = $this->createStorageWithFinalize(function (string $partialFilePath, string $finalFilePath, string $header, string $footer): bool {
            static::assertSame('export/feed.xml', $finalFilePath);
            static::assertSame('<feed><a/><b/></feed>', $header . $this->fileSystem->read($partialFilePath) . $footer);
            $this->fileSystem->delete($partialFilePath);

            return true;
        });
        $storage->writeChunk($this->productExport, self::RUN_ID, 0, 200, $this->createBuffer('<a/>'));

        static::assertTrue($storage->finalize($this->productExport, self::RUN_ID, '<feed>', 200, $this->createBuffer('<b/>'), '</feed>', $this->activeRun()));

        static::assertSame('<feed><old/></feed>', $this->fileSystem->read('export/feed.xml'));
        static::assertSame(['export/feed.xml'], $this->listFiles());
    }

    public function testFinalizeKeepsTheChunksWhenTheFileHandlerDoesNotFinalize(): void
    {
        $storage = $this->createStorageWithFinalize(static fn (): bool => false);
        $storage->writeChunk($this->productExport, self::RUN_ID, 0, 200, $this->createBuffer('<a/>'));

        static::assertFalse($storage->finalize($this->productExport, self::RUN_ID, '<feed>', 200, $this->createBuffer('<b/>'), '</feed>', $this->activeRun()));

        static::assertContains(self::CHUNK_DIRECTORY . '/00000000000000000000-00000000000000000200-4', $this->listFiles());
    }

    #[DataProvider('retriedRunProvider')]
    public function testRetryAfterAFailedPublicationDoesNotDuplicateProducts(?string $legacyPartialContent, int $chunkStart, string $expectedFeed): void
    {
        $runId = $legacyPartialContent === null ? self::RUN_ID : null;
        if ($legacyPartialContent !== null) {
            $this->fileSystem->write('export/feed.xml.partial', $legacyPartialContent);
        }
        $this->storage->writeChunk($this->productExport, $runId, $chunkStart, 1200, $this->createBuffer('<b/>'));

        $failingStorage = $this->createStorageWithFinalize(static fn (): bool => throw new \RuntimeException('publication failed'));

        try {
            $failingStorage->finalize($this->productExport, $runId, '<feed>', 1200, $this->createBuffer('<c/>'), '</feed>', $this->activeRun());
            static::fail('The failure was swallowed');
        } catch (\RuntimeException $exception) {
            static::assertSame('publication failed', $exception->getMessage());
        }

        $this->storage->finalize($this->productExport, $runId, '<feed>', 1200, $this->createBuffer('<c/>'), '</feed>', $this->activeRun());

        static::assertSame($expectedFeed, $this->fileSystem->read('export/feed.xml'));
        static::assertSame(['export/feed.xml'], $this->listFiles());
    }

    public static function retriedRunProvider(): \Generator
    {
        yield 'run with chunks only' => [null, 0, '<feed><b/><c/></feed>'];
        yield 'run started before the update' => ['<a/>', 950, '<feed><a/><b/><c/></feed>'];
    }

    public function testFinalizeKeepsThePublishedFeedWhenAChunkIsReadIncompletely(): void
    {
        $this->createStorage(new class extends InMemoryFilesystemAdapter {
            public function readStream(string $path)
            {
                $stream = fopen('php://memory', 'w+b');
                TestCase::assertIsResource($stream);
                fwrite($stream, substr($this->read($path), 0, -1));
                rewind($stream);

                return $stream;
            }
        });
        $this->fileSystem->write('export/feed.xml', '<feed><old/></feed>');
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 0, 200, $this->createBuffer('<a/>'));

        try {
            $this->storage->finalize($this->productExport, self::RUN_ID, '<feed>', 200, $this->createBuffer('<b/>'), '</feed>', $this->activeRun());
            static::fail('An incomplete feed was published');
        } catch (ProductExportException $exception) {
            static::assertSame(ProductExportException::INCOMPLETE_FEED_EXCEPTION, $exception->getErrorCode());
        }

        static::assertSame('<feed><old/></feed>', $this->fileSystem->read('export/feed.xml'));
        static::assertSame('<a/>', $this->fileSystem->read(self::CHUNK_DIRECTORY . '/00000000000000000000-00000000000000000200-4'));
    }

    public function testInterruptedChunkWriteIsIgnoredWhenTheRedeliveryEndsElsewhere(): void
    {
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 0, 200, $this->createBuffer('<a/>'));
        $this->fileSystem->write(self::CHUNK_DIRECTORY . '/00000000000000000200-00000000000000000600-8', '<b/><');
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 200, 400, $this->createBuffer('<b/>'));
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 400, 600, $this->createBuffer('<c/>'));

        $this->storage->finalize($this->productExport, self::RUN_ID, '<feed>', 600, $this->createBuffer('<d/>'), '</feed>', $this->activeRun());

        static::assertSame('<feed><a/><b/><c/><d/></feed>', $this->fileSystem->read('export/feed.xml'));
    }

    #[DataProvider('endedRunProvider')]
    public function testFinalizeDoesNotPublishARunThatEndsWhileTheFeedIsAssembled(int $activeChecks): void
    {
        $this->fileSystem->write('export/feed.xml', '<feed><old/></feed>');
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 0, 200, $this->createBuffer('<a/>'));
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 200, 400, $this->createBuffer('<b/>'));

        $checks = 0;
        $isRunActive = static function () use (&$checks, $activeChecks): bool {
            return ++$checks <= $activeChecks;
        };

        static::assertFalse($this->storage->finalize($this->productExport, self::RUN_ID, '<feed>', 400, $this->createBuffer('<c/>'), '</feed>', $isRunActive));

        static::assertSame($activeChecks + 1, $checks);
        static::assertSame('<feed><old/></feed>', $this->fileSystem->read('export/feed.xml'));
        static::assertSame(['export/feed.xml'], $this->listFiles());
    }

    public static function endedRunProvider(): \Generator
    {
        yield 'before the first chunk is read' => [0];
        yield 'before the second chunk is read' => [1];
        yield 'before the feed is published' => [2];
    }

    public function testFinalizeKeepsTheChunksOfAnotherRun(): void
    {
        $this->storage->writeChunk($this->productExport, self::OTHER_RUN_ID, 0, 200, $this->createBuffer('<new/>'));

        $this->storage->finalize($this->productExport, self::RUN_ID, '<feed>', 0, $this->createBuffer('<a/>'), '</feed>', $this->activeRun());

        static::assertSame('<feed><a/></feed>', $this->fileSystem->read('export/feed.xml'));
        static::assertEqualsCanonicalizing([
            'export/feed.xml',
            self::OTHER_RUN_CHUNK,
        ], array_values($this->listFiles()));
    }

    public function testDiscardRemovesOnlyTheChunksOfTheGivenRun(): void
    {
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 0, 200, $this->createBuffer('<old/>'));
        $this->storage->writeChunk($this->productExport, self::OTHER_RUN_ID, 0, 200, $this->createBuffer('<new/>'));

        $this->storage->discard($this->productExport, self::RUN_ID);

        static::assertSame([self::OTHER_RUN_CHUNK], array_values($this->listFiles()));
    }

    public function testDiscardOfARunWithoutAnIdKeepsTheChunksOfOtherRuns(): void
    {
        $this->storage->writeChunk($this->productExport, self::OTHER_RUN_ID, 0, 200, $this->createBuffer('<new/>'));

        $this->storage->discard($this->productExport, null);

        static::assertSame([self::OTHER_RUN_CHUNK], $this->listFiles());
    }

    #[DataProvider('concurrentDeletionProvider')]
    public function testCleanupToleratesThatAnotherWorkerDeletesTheSameChunks(\Throwable $exception): void
    {
        $this->createStorage(new class($exception) extends InMemoryFilesystemAdapter {
            public function __construct(private readonly \Throwable $exception)
            {
                parent::__construct();
            }

            public function deleteDirectory(string $path): void
            {
                throw $this->exception;
            }
        });
        $this->fileSystem->write('export/feed.xml.partial', '<a/>');

        $this->storage->discard($this->productExport, self::RUN_ID);
        $this->storage->reset($this->productExport);

        static::assertSame([], $this->listFiles());
    }

    public static function concurrentDeletionProvider(): \Generator
    {
        yield 'file is already gone' => [UnableToDeleteDirectory::atLocation('export/feed.xml.chunks')];
        yield 'directory disappears while it is listed' => [new \UnexpectedValueException('Failed to open directory')];
        yield 'file disappears while it is inspected' => [new \RuntimeException('Lstat failed')];
    }

    public function testAppendFailsWhenTheContentIsNotWritten(): void
    {
        $readOnlyBuffer = fopen('php://temp', 'r');
        static::assertIsResource($readOnlyBuffer);

        $this->expectExceptionObject(ProductExportException::incompleteFeed('feed.xml'));

        $this->storage->append($this->productExport, $readOnlyBuffer, '<a/>');
    }

    public function testResetRemovesTheChunksOfAllRunsAndLegacyPartialFile(): void
    {
        $this->fileSystem->write('export/feed.xml', '<feed/>');
        $this->fileSystem->write('export/feed.xml.partial', '<a/>');
        $this->storage->writeChunk($this->productExport, self::RUN_ID, 0, 200, $this->createBuffer('<b/>'));

        $this->storage->reset($this->productExport);

        static::assertSame(['export/feed.xml'], $this->listFiles());
    }

    public function testResetWithoutStoredStateDoesNothing(): void
    {
        $this->storage->reset($this->productExport);

        static::assertSame([], $this->listFiles());
    }

    /**
     * @deprecated tag:v6.8.0 - Remove together with the cleanup of cumulative `.partial` files
     */
    public function testFinalizePrependsLegacyPartialFileOfARunStartedBeforeTheUpdate(): void
    {
        $this->fileSystem->write('export/feed.xml.partial', '<a/>');
        $this->storage->writeChunk($this->productExport, null, 950, 1200, $this->createBuffer('<b/>'));

        $this->storage->finalize($this->productExport, null, '<feed>', 1200, $this->createBuffer('<c/>'), '</feed>', $this->activeRun());

        static::assertSame('<feed><a/><b/><c/></feed>', $this->fileSystem->read('export/feed.xml'));
        static::assertSame(['export/feed.xml'], $this->listFiles());
    }

    /**
     * @deprecated tag:v6.8.0 - Remove together with the cleanup of cumulative `.partial` files
     */
    public function testFinalizePrependsLegacyPartialFileToTheOnlyWorkUnitAfterTheUpdate(): void
    {
        $this->fileSystem->write('export/feed.xml.partial', '<a/>');

        $this->storage->finalize($this->productExport, null, '<feed>', 950, $this->createBuffer('<b/>'), '</feed>', $this->activeRun());

        static::assertSame('<feed><a/><b/></feed>', $this->fileSystem->read('export/feed.xml'));
        static::assertSame(['export/feed.xml'], $this->listFiles());
    }

    public function testCreatedBufferIsWritableAndReadable(): void
    {
        $buffer = $this->storage->createBuffer();
        fwrite($buffer, 'content');
        rewind($buffer);

        static::assertSame('content', stream_get_contents($buffer));
    }

    private function createStorage(FilesystemAdapter $adapter): void
    {
        $this->fileSystem = new Filesystem($adapter);
        $this->storage = new PartialProductExportStorage(
            $this->fileSystem,
            new ProductExportFileHandler($this->fileSystem, 'export', new MockClock())
        );
    }

    /**
     * @param \Closure(string, string, string, string): bool $finalize
     */
    private function createStorageWithFinalize(\Closure $finalize): PartialProductExportStorage
    {
        $fileHandler = static::createStub(ProductExportFileHandlerInterface::class);
        $fileHandler->method('getFilePath')->willReturnCallback(
            static fn (ProductExportEntity $productExport, bool $partialGeneration = false): string => $partialGeneration ? 'export/feed.xml.partial' : 'export/feed.xml'
        );
        $fileHandler->method('finalizePartialProductExport')->willReturnCallback($finalize);

        return new PartialProductExportStorage($this->fileSystem, $fileHandler);
    }

    /**
     * @return \Closure(): bool
     */
    private function activeRun(): \Closure
    {
        return static fn (): bool => true;
    }

    /**
     * @return resource
     */
    private function createBuffer(string $content)
    {
        $buffer = $this->storage->createBuffer();
        fwrite($buffer, $content);

        return $buffer;
    }

    /**
     * @return array<string>
     */
    private function listFiles(): array
    {
        return $this->fileSystem
            ->listContents('export', true)
            ->filter(static fn (StorageAttributes $attributes): bool => $attributes->isFile())
            ->map(static fn (StorageAttributes $attributes): string => $attributes->path())
            ->toArray();
    }
}

/**
 * Closes the stream after the upload, like the Google Cloud Storage adapter.
 *
 * @internal
 */
class StreamClosingFilesystemAdapter extends InMemoryFilesystemAdapter
{
    public function writeStream(string $path, $contents, Config $config): void
    {
        parent::writeStream($path, $contents, $config);

        fclose($contents);
    }
}
