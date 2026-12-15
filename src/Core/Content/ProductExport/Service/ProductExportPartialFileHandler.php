<?php declare(strict_types=1);

namespace Shopware\Core\Content\ProductExport\Service;

use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToWriteFile;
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
            $this->append($content, $headerContent);

            foreach ($this->getBatchFiles($partialFilePath) as $batchFilePath => $fileSize) {
                $batch = $this->fileSystem->readStream($batchFilePath);
                $copied = stream_copy_to_stream($batch, $content);
                fclose($batch);

                if ($copied !== $fileSize) {
                    throw UnableToReadFile::fromLocation($batchFilePath, \sprintf('Copied %d of %d bytes', (int) $copied, $fileSize));
                }
            }

            $this->append($content, $footerContent);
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

        try {
            $this->removePartialExport($partialFilePath);
        } catch (FilesystemException) {
        }
    }

    /**
     * @param resource $content
     */
    private function append($content, string $data): void
    {
        if (fwrite($content, $data) !== \strlen($data)) {
            throw UnableToWriteFile::atLocation('php://temp', 'Short write');
        }
    }

    /**
     * @return array<string, int>
     */
    private function getBatchFiles(string $partialFilePath): array
    {
        $batchFiles = [];
        foreach ($this->fileSystem->listContents($this->getBatchDirectory($partialFilePath)) as $attributes) {
            if ($attributes instanceof FileAttributes) {
                $batchFiles[$attributes->path()] = $attributes->fileSize() ?? $this->fileSystem->fileSize($attributes->path());
            }
        }

        ksort($batchFiles, \SORT_STRING);

        if ($this->fileSystem->fileExists($partialFilePath)) {
            $batchFiles = [$partialFilePath => $this->fileSystem->fileSize($partialFilePath)] + $batchFiles;
        }

        return $batchFiles;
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
