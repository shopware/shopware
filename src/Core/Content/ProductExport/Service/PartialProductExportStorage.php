<?php declare(strict_types=1);

namespace Shopware\Core\Content\ProductExport\Service;

use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToDeleteFile;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\ProductExportException;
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
     * Start and end cursor, wide enough for any unsigned BIGINT, so the lexicographic order of the chunk names equals their numeric order.
     */
    private const CHUNK_NAME_FORMAT = '%020d-%020d';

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
     * @param resource $buffer
     */
    public function append(ProductExportEntity $productExport, $buffer, string $content): void
    {
        if (fwrite($buffer, $content) !== \strlen($content)) {
            throw ProductExportException::incompleteFeed($productExport->getFileName());
        }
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
     * Stores the content rendered between the given cursors.
     *
     * @param resource $content
     */
    public function writeChunk(ProductExportEntity $productExport, int $startCursor, int $endCursor, $content): void
    {
        rewind($content);

        $this->fileSystem->writeStream(
            \sprintf('%s/' . self::CHUNK_NAME_FORMAT, $this->getChunkDirectory($productExport), $startCursor, $endCursor),
            $content
        );
    }

    /**
     * Assembles header, stored chunks, the content of the last work unit and footer into the final feed,
     * replaces the published feed with it and removes the chunks.
     * Throws when the chunks do not cover everything before the last work unit.
     *
     * @param resource $lastContent
     */
    public function finalize(ProductExportEntity $productExport, string $headerContent, int $lastStartCursor, $lastContent, string $footerContent): void
    {
        $finalFilePath = $this->productExportFileHandler->getFilePath($productExport);
        $chunks = $this->getChunkChain($productExport, $lastStartCursor);

        $feed = $this->createBuffer();

        try {
            $this->append($productExport, $feed, $headerContent);

            foreach ($chunks as $chunk) {
                $chunkContent = $this->fileSystem->readStream($chunk->path());
                $this->copy($productExport, $chunkContent, $feed, $chunk->fileSize());
                fclose($chunkContent);
            }

            rewind($lastContent);
            $this->copy($productExport, $lastContent, $feed);

            $this->append($productExport, $feed, $footerContent);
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
     * Returns the chunks that cover every cursor up to the given one exactly once.
     * A redelivered message can end at another cursor than its first delivery, which leaves overlapping chunks behind.
     *
     * @return list<FileAttributes>
     */
    private function getChunkChain(ProductExportEntity $productExport, int $endCursor): array
    {
        $chunks = $this->getChunks($productExport);
        $firstCursor = 0;
        $chain = [];

        // @deprecated tag:v6.8.0 - A run started before the update may still have written its first batches into a cumulative `.partial` file.
        $legacyPartialFilePath = $this->productExportFileHandler->getFilePath($productExport, true);
        if ($this->fileSystem->fileExists($legacyPartialFilePath)) {
            $firstCursor = $chunks === [] ? $endCursor : $this->getCursors($chunks[0])[0];
            $chain[] = new FileAttributes($legacyPartialFilePath, $this->fileSystem->fileSize($legacyPartialFilePath));
        }

        $chunksByEndCursor = [];
        foreach ($chunks as $chunk) {
            [$chunkStart, $chunkEnd] = $this->getCursors($chunk);
            if ($chunkStart === $firstCursor || isset($chunksByEndCursor[$chunkStart])) {
                $chunksByEndCursor[$chunkEnd] ??= $chunk;
            }
        }

        $covered = [];
        for ($cursor = $endCursor; $cursor !== $firstCursor; $cursor = $this->getCursors($chunk)[0]) {
            $chunk = $chunksByEndCursor[$cursor] ?? throw ProductExportException::incompleteFeed($productExport->getFileName());
            $covered[] = $chunk;
        }

        return [...$chain, ...array_reverse($covered)];
    }

    /**
     * @return array{int, int}
     */
    private function getCursors(FileAttributes $chunk): array
    {
        [$startCursor, $endCursor] = explode('-', basename($chunk->path()));

        return [(int) $startCursor, (int) $endCursor];
    }

    /**
     * @return list<FileAttributes>
     */
    private function getChunks(ProductExportEntity $productExport): array
    {
        $chunks = [];
        foreach ($this->fileSystem->listContents($this->getChunkDirectory($productExport), false) as $attributes) {
            if ($attributes instanceof FileAttributes) {
                $chunks[] = $attributes;
            }
        }

        usort($chunks, static fn (FileAttributes $a, FileAttributes $b): int => strcmp($a->path(), $b->path()));

        return $chunks;
    }

    /**
     * @param resource $source
     * @param resource $target
     */
    private function copy(ProductExportEntity $productExport, $source, $target, ?int $expectedSize = null): void
    {
        $copied = stream_copy_to_stream($source, $target);

        if ($copied === false || ($expectedSize !== null && $copied !== $expectedSize)) {
            throw ProductExportException::incompleteFeed($productExport->getFileName());
        }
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
