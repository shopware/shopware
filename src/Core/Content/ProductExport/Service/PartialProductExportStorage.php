<?php declare(strict_types=1);

namespace Shopware\Core\Content\ProductExport\Service;

use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Shopware\Core\Content\ProductExport\ProductExportEntity;
use Shopware\Core\Content\ProductExport\ProductExportException;
use Shopware\Core\Framework\Log\Package;

/**
 * Stores the body of a scheduled product export as write-once chunks while it is generated,
 * and assembles them once the last batch is rendered, so the file handler can publish the feed.
 *
 * Every chunk is written exactly once and only read back when the body is assembled,
 * so the bytes written for a feed stay linear in its size instead of growing with every batch.
 *
 * @internal
 */
#[Package('inventory')]
final readonly class PartialProductExportStorage
{
    /**
     * Start and end cursor, wide enough for any unsigned BIGINT, so the lexicographic order of the chunk names equals their numeric order,
     * followed by the size in bytes, which tells a complete chunk from one whose write was interrupted.
     */
    private const CHUNK_NAME_FORMAT = '%020d-%020d-%d';

    private const CHUNK_DIRECTORY_SUFFIX = '.chunks';

    private const ASSEMBLED_BODY_PATH = 'assembled/body.partial';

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
     * Removes the state of the given run, or of all previous, possibly aborted, runs of the export.
     */
    public function reset(ProductExportEntity $productExport, ?string $runId = null): void
    {
        $this->deleteChunks($productExport, $runId);

        // @deprecated tag:v6.8.0 - Cumulative `.partial` files are no longer written. Remove the cleanup with the next major.
        $legacyPartialFilePath = $this->productExportFileHandler->getFilePath($productExport, true);
        if ($this->fileSystem->fileExists($legacyPartialFilePath)) {
            $this->fileSystem->delete($legacyPartialFilePath);
        }
    }

    public function discard(ProductExportEntity $productExport, ?string $runId): void
    {
        if ($runId !== null) {
            $this->deleteChunks($productExport, $runId);
        }
    }

    /**
     * Stores the content rendered between the given cursors.
     *
     * @param resource $content
     */
    public function writeChunk(ProductExportEntity $productExport, ?string $runId, int $startCursor, int $endCursor, $content): void
    {
        $size = fstat($content)['size'] ?? 0;
        rewind($content);

        $this->fileSystem->writeStream(
            \sprintf('%s/' . self::CHUNK_NAME_FORMAT, $this->getChunkDirectory($productExport, $runId), $startCursor, $endCursor, $size),
            $content
        );
    }

    /**
     * Assembles the stored chunks and the content of the last work unit, publishes them through the file handler
     * and removes the chunks.
     * Throws when the chunks do not cover everything before the last work unit.
     *
     * @param resource $lastContent
     * @param \Closure(): bool $isRunActive called before every chunk and before the feed is published
     *
     * @return bool false when the run has ended or the file handler did not finalize the export
     */
    public function finalize(
        ProductExportEntity $productExport,
        ?string $runId,
        string $headerContent,
        int $lastStartCursor,
        $lastContent,
        string $footerContent,
        \Closure $isRunActive
    ): bool {
        $bodyPath = \sprintf('%s/%s', $this->getChunkDirectory($productExport, $runId), self::ASSEMBLED_BODY_PATH);
        $chunks = $this->getChunkChain($productExport, $runId, $lastStartCursor);

        $body = $this->createBuffer();

        try {
            foreach ($chunks as $chunk) {
                if (!$isRunActive()) {
                    $this->discard($productExport, $runId);

                    return false;
                }

                $chunkContent = $this->fileSystem->readStream($chunk->path());
                $this->copy($productExport, $chunkContent, $body, $chunk->fileSize());
                fclose($chunkContent);
            }

            rewind($lastContent);
            $this->copy($productExport, $lastContent, $body);

            rewind($body);
            $this->fileSystem->writeStream($bodyPath, $body);
        } finally {
            if (\is_resource($body)) {
                fclose($body);
            }
        }

        if (!$isRunActive()) {
            $this->discard($productExport, $runId);

            return false;
        }

        $finalFilePath = $this->productExportFileHandler->getFilePath($productExport);
        if (!$this->productExportFileHandler->finalizePartialProductExport($bodyPath, $finalFilePath, $headerContent, $footerContent)) {
            return false;
        }

        // The feed is published at this point; leftovers are removed by the reset of the next run.
        try {
            $this->reset($productExport, $runId);
        } catch (FilesystemException) {
        }

        return true;
    }

    private function deleteChunks(ProductExportEntity $productExport, ?string $runId): void
    {
        try {
            $this->fileSystem->deleteDirectory($this->getChunkDirectory($productExport, $runId));
        } catch (\RuntimeException) {
        }
    }

    private function getChunkDirectory(ProductExportEntity $productExport, ?string $runId): string
    {
        $directory = $this->productExportFileHandler->getFilePath($productExport) . self::CHUNK_DIRECTORY_SUFFIX;

        return $runId === null ? $directory : $directory . '/' . $runId;
    }

    /**
     * Returns the chunks that cover every cursor up to the given one exactly once.
     * A redelivered message can end at another cursor than its first delivery, which leaves overlapping chunks behind.
     *
     * @return list<FileAttributes>
     */
    private function getChunkChain(ProductExportEntity $productExport, ?string $runId, int $endCursor): array
    {
        $chunks = $this->getChunks($productExport, $runId);
        $firstCursor = 0;
        $chain = [];

        // @deprecated tag:v6.8.0 - A run started before the update may still have written its first batches into a cumulative `.partial` file.
        $legacyPartialFilePath = $this->productExportFileHandler->getFilePath($productExport, true);
        if ($this->fileSystem->fileExists($legacyPartialFilePath)) {
            $firstCursor = $chunks === [] ? $endCursor : $this->parseName($chunks[0])[0];
            $chain[] = new FileAttributes($legacyPartialFilePath, $this->fileSystem->fileSize($legacyPartialFilePath));
        }

        $chunksByEndCursor = [];
        foreach ($chunks as $chunk) {
            [$chunkStart, $chunkEnd] = $this->parseName($chunk);
            if ($chunkStart === $firstCursor || isset($chunksByEndCursor[$chunkStart])) {
                $chunksByEndCursor[$chunkEnd] ??= $chunk;
            }
        }

        $covered = [];
        for ($cursor = $endCursor; $cursor !== $firstCursor; $cursor = $this->parseName($chunk)[0]) {
            $chunk = $chunksByEndCursor[$cursor] ?? throw ProductExportException::incompleteFeed($productExport->getFileName());
            $covered[] = $chunk;
        }

        return [...$chain, ...array_reverse($covered)];
    }

    /**
     * @return array{int, int, int} start cursor, end cursor and size
     */
    private function parseName(FileAttributes $chunk): array
    {
        [$startCursor, $endCursor, $size] = explode('-', basename($chunk->path()));

        return [(int) $startCursor, (int) $endCursor, (int) $size];
    }

    /**
     * @return list<FileAttributes> the completely written chunks with the size they must have
     */
    private function getChunks(ProductExportEntity $productExport, ?string $runId): array
    {
        $chunks = [];
        foreach ($this->fileSystem->listContents($this->getChunkDirectory($productExport, $runId), false) as $attributes) {
            if (!$attributes instanceof FileAttributes) {
                continue;
            }

            $size = $this->parseName($attributes)[2];
            if (\in_array($attributes->fileSize(), [$size, null], true)) {
                $chunks[] = new FileAttributes($attributes->path(), $size);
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
}
