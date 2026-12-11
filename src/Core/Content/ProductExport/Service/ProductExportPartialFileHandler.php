<?php declare(strict_types=1);

namespace Shopware\Core\Content\ProductExport\Service;

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToDeleteFile;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('inventory')]
final readonly class ProductExportPartialFileHandler
{
    public function __construct(
        private FilesystemOperator $fileSystem,
    ) {
    }

    public function writeBatch(string $partialFilePath, int $offset, string $content): void
    {
        if ($offset === 0) {
            $this->removePartialExport($partialFilePath);
        }

        $this->fileSystem->write(\sprintf('%s/%020d', $this->getBatchDirectory($partialFilePath), $offset), $content);
    }

    public function finalize(string $partialFilePath, string $finalFilePath, string $headerContent, string $footerContent): void
    {
        $content = fopen('php://temp', 'w+b');
        \assert(\is_resource($content));

        $temporaryFilePath = $finalFilePath . '.' . Uuid::randomHex() . '.tmp';

        try {
            fwrite($content, $headerContent);

            foreach ($this->getBatchFilePaths($partialFilePath) as $batchFilePath) {
                $batch = $this->fileSystem->readStream($batchFilePath);
                stream_copy_to_stream($batch, $content);
                fclose($batch);
            }

            fwrite($content, $footerContent);
            rewind($content);

            $this->fileSystem->writeStream($temporaryFilePath, $content);
            $this->fileSystem->move($temporaryFilePath, $finalFilePath);
        } catch (FilesystemException $exception) {
            try {
                $this->fileSystem->delete($temporaryFilePath);
            } catch (UnableToDeleteFile) {
            }

            throw $exception;
        } finally {
            if (\is_resource($content)) {
                fclose($content);
            }
        }

        $this->removePartialExport($partialFilePath);
    }

    /**
     * @return list<string>
     */
    private function getBatchFilePaths(string $partialFilePath): array
    {
        $batchFilePaths = $this->fileSystem->listContents($this->getBatchDirectory($partialFilePath))
            ->filter(static fn (StorageAttributes $attributes): bool => $attributes->isFile())
            ->map(static fn (StorageAttributes $attributes): string => $attributes->path())
            ->toArray();

        sort($batchFilePaths, \SORT_STRING);

        if ($this->fileSystem->fileExists($partialFilePath)) {
            array_unshift($batchFilePaths, $partialFilePath);
        }

        return $batchFilePaths;
    }

    private function removePartialExport(string $partialFilePath): void
    {
        $this->fileSystem->delete($partialFilePath);
        $this->fileSystem->deleteDirectory($this->getBatchDirectory($partialFilePath));
    }

    private function getBatchDirectory(string $partialFilePath): string
    {
        return $partialFilePath . '.batches';
    }
}
