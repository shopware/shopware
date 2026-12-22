<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[Package('checkout')]
class DefaultTaxRatesDatasetFile
{
    public function __construct(
        private readonly string $projectDir,
        private readonly Filesystem $filesystem,
    ) {
    }

    public function read(): string
    {
        $path = $this->projectDir . '/' . DefaultTaxRatesMigrationGenerator::DATASET_PATH;
        if (!$this->filesystem->exists($path)) {
            throw TaxException::datasetNotFound(DefaultTaxRatesMigrationGenerator::DATASET_PATH);
        }

        return $this->filesystem->readFile($path);
    }

    public function write(string $json): void
    {
        $this->filesystem->dumpFile($this->projectDir . '/' . DefaultTaxRatesMigrationGenerator::DATASET_PATH, $json);
    }

    /**
     * @return array<mixed>
     */
    public function decode(string $json): array
    {
        try {
            $dataset = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw TaxException::datasetInvalid($e->getMessage());
        }

        if (!\is_array($dataset)) {
            throw TaxException::datasetInvalid('The dataset is not a JSON object.');
        }

        return $dataset;
    }
}
