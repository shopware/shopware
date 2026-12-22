<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Process\Process;

/**
 * Reads from a base ref with git, without fetching anything.
 *
 * @internal
 */
#[Package('checkout')]
class BaseDatasetReader
{
    /**
     * @throws TaxException if git cannot read the base at all
     *
     * @return string|null the raw dataset, null if the dataset does not exist on the base
     */
    public function read(string $projectDir, string $base): ?string
    {
        $process = $this->run($projectDir, $base, ['show', $base . ':' . DefaultTaxRatesMigrationGenerator::DATASET_PATH]);
        if ($process->isSuccessful()) {
            return $process->getOutput();
        }

        $error = trim($process->getErrorOutput());
        if (str_contains($error, 'does not exist in') || str_contains($error, 'exists on disk, but not in')) {
            return null;
        }

        throw TaxException::baseUnreadable($base, $error !== '' ? $error : 'git exited with ' . $process->getExitCode());
    }

    /**
     * @return list<string> generated migrations and tests that exist on the base, relative to the project directory
     */
    public function listGeneratedFiles(string $projectDir, string $base): array
    {
        $process = $this->run($projectDir, $base, ['ls-tree', '--name-only', $base, '--', GeneratedMigrationFiles::MIGRATION_DIRECTORY . '/', GeneratedMigrationFiles::TEST_DIRECTORY . '/']);
        if (!$process->isSuccessful()) {
            throw TaxException::baseUnreadable($base, trim($process->getErrorOutput()));
        }

        return array_values(array_filter(
            explode("\n", trim($process->getOutput())),
            GeneratedMigrationFiles::isGenerated(...)
        ));
    }

    /**
     * @param list<string> $arguments
     */
    private function run(string $projectDir, string $base, array $arguments): Process
    {
        if ($base === '' || str_starts_with($base, '-')) {
            throw TaxException::baseUnreadable($base, 'not a valid ref.');
        }

        $process = new Process(['git', ...$arguments], $projectDir);
        $process->run();

        return $process;
    }
}
