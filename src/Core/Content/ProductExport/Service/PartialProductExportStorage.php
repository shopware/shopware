<?php declare(strict_types=1);

namespace Shopware\Core\Content\ProductExport\Service;

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToDeleteFile;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Stores the body of a scheduled product export as write-once chunks while it is generated,
 * and assembles them into the final feed once the last batch is rendered.
 *
 * Every chunk is written exactly once and only read back when the feed is assembled,
 * so the bytes written for a feed stay linear in its size instead of growing with every batch.
 *
 * @internal
 */
#[Package('inventory')]
final readonly class PartialProductExportStorage
{
    /**
     * Wide enough for any unsigned BIGINT cursor, so the lexicographic order of the chunk names equals their numeric order.
     */
    private const CURSOR_PAD_LENGTH = 20;

    private const CHUNK_DIRECTORY_SUFFIX = '.chunks';

    private const BUFFER_MAX_MEMORY = 2 * 1024 * 1024;

    public function __construct(
        private FilesystemOperator $fileSystem,
        private ProductExportFileHandlerInterface $productExportFileHandler,
    ) {
    }

    /**
     * Creates a local buffer for the content rendered in one work unit.
     * It keeps up to 2 MB in memory and spills the rest into a temporary file.
     *
     * @return resource
     */
    public function createBuffer()
    {
        $buffer = fopen('php://temp/maxmemory:' . self::BUFFER_MAX_MEMORY, 'w+b');
        \assert(\is_resource($buffer));

        return $buffer;
    }

    /**
     * Removes all state of a previous, possibly aborted, run of the export.
     */
    public function reset(ProductExportEntity $productExport): void
    {
        $this->fileSystem->deleteDirectory($this->getChunkDirectory($productExport));

        // @deprecated tag:v6.8.0 - Cumulative `.partial` files are no longer written. Remove the cleanup with the next major.
        $legacyPartialFilePath = $this->productExportFileHandler->getFilePath($productExport, true);
        if ($this->fileSystem->fileExists($legacyPartialFilePath)) {
            $this->fileSystem->delete($legacyPartialFilePath);
        }
    }

    /**
     * Stores the content rendered from the given start cursor.
     * Chunks are named after their start cursor, so a redelivered message overwrites its own chunk instead of duplicating it.
     *
     * @param resource $content
     */
    public function writeChunk(ProductExportEntity $productExport, int $startCursor, $content): void
    {
        rewind($content);

        $this->fileSystem->writeStream(
            \sprintf('%s/%s', $this->getChunkDirectory($productExport), str_pad((string) $startCursor, self::CURSOR_PAD_LENGTH, '0', \STR_PAD_LEFT)),
            $content
        );
    }

    /**
     * Assembles header, stored chunks, the content of the last work unit and footer into the final feed,
     * replaces the published feed with it and removes the chunks.
     *
     * @param resource $lastContent
     */
    public function finalize(ProductExportEntity $productExport, string $headerContent, $lastContent, string $footerContent): void
    {
        $finalFilePath = $this->productExportFileHandler->getFilePath($productExport);
        $chunkPaths = $this->getChunkPaths($productExport);

        // @deprecated tag:v6.8.0 - A run started before the update may still have written its first batches into a cumulative `.partial` file.
        $legacyPartialFilePath = $this->productExportFileHandler->getFilePath($productExport, true);
        if ($this->fileSystem->fileExists($legacyPartialFilePath)) {
            array_unshift($chunkPaths, $legacyPartialFilePath);
        }

        $feed = $this->createBuffer();

        try {
            fwrite($feed, $headerContent);

            foreach ($chunkPaths as $chunkPath) {
                $chunk = $this->fileSystem->readStream($chunkPath);
                stream_copy_to_stream($chunk, $feed);
                fclose($chunk);
            }

            rewind($lastContent);
            stream_copy_to_stream($lastContent, $feed);

            fwrite($feed, $footerContent);
            rewind($feed);

            $this->replaceFile($finalFilePath, $feed);
        } finally {
            if (\is_resource($feed)) {
                fclose($feed);
            }
        }

        // The feed is published at this point; leftovers are removed by the reset of the next run.
        try {
            $this->reset($productExport);
        } catch (FilesystemException) {
        }
    }

    private function getChunkDirectory(ProductExportEntity $productExport): string
    {
        return $this->productExportFileHandler->getFilePath($productExport) . self::CHUNK_DIRECTORY_SUFFIX;
    }

    /**
     * @return list<string>
     */
    private function getChunkPaths(ProductExportEntity $productExport): array
    {
        $chunkPaths = $this->fileSystem
            ->listContents($this->getChunkDirectory($productExport), false)
            ->filter(static fn (StorageAttributes $attributes): bool => $attributes->isFile())
            ->map(static fn (StorageAttributes $attributes): string => $attributes->path())
            ->toArray();

        sort($chunkPaths, \SORT_STRING);

        return $chunkPaths;
    }

    /**
     * Writes the new feed next to the published one first, so the feed stays available while it is uploaded.
     *
     * @param resource $content
     */
    private function replaceFile(string $filePath, $content): void
    {
        $temporaryFilePath = $filePath . '.' . Uuid::randomHex() . '.tmp';

        try {
            $this->fileSystem->writeStream($temporaryFilePath, $content);
            $this->fileSystem->move($temporaryFilePath, $filePath);
        } catch (FilesystemException $exception) {
            try {
                $this->fileSystem->delete($temporaryFilePath);
            } catch (UnableToDeleteFile) {
            }

            throw $exception;
        }
    }
}
