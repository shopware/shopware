<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax\Command;

use Shopware\Core\DevOps\Tax\BaseDatasetReader;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesDatasetFile;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesMigrationGenerator;
use Shopware\Core\DevOps\Tax\GeneratedMigrationFiles;
use Shopware\Core\DevOps\Tax\MonorepoCheck;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[Package('checkout')]
#[AsCommand(
    name: 'make:tax-migration',
    description: 'Generate the default tax rates migration and its test from the dataset',
)]
class MakeTaxMigrationCommand extends Command
{
    public function __construct(
        private readonly string $projectDir,
        private readonly BaseDatasetReader $baseDatasetReader,
        private readonly GeneratedMigrationFiles $generatedFiles,
        private readonly DefaultTaxRatesMigrationGenerator $generator,
        private readonly Filesystem $filesystem,
        private readonly MonorepoCheck $monorepoCheck,
        private readonly DefaultTaxRatesDatasetFile $datasetFile,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('base', null, InputOption::VALUE_REQUIRED, 'Branch or ref the dataset is compared against, read locally without fetching', 'trunk');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->monorepoCheck->isMonorepo()) {
            $io->error('This command only runs inside a shopware/platform checkout.');

            return self::FAILURE;
        }

        /** @var string $base */
        $base = $input->getOption('base');
        $baseDataset = $this->baseDatasetReader->read($this->projectDir, $base);
        if ($baseDataset === null) {
            $io->error(\sprintf('The base "%s" has no default tax rates dataset (%s).', $base, DefaultTaxRatesMigrationGenerator::DATASET_PATH));

            return self::FAILURE;
        }

        $workingDataset = $this->datasetFile->decode($this->datasetFile->read());
        $baseDatasetArray = $this->datasetFile->decode($baseDataset);

        // a regeneration replaces what this branch generated before, files that exist on the base stay
        $replaced = array_diff(
            $this->generatedFiles->inWorkingTree($this->projectDir),
            $this->baseDatasetReader->listGeneratedFiles($this->projectDir, $base)
        );

        $unchanged = $this->findUnchanged($replaced, $workingDataset, $baseDatasetArray);
        foreach (array_diff($replaced, $unchanged) as $path) {
            $this->filesystem->remove($this->projectDir . '/' . $path);
            $io->writeln('Removed ' . $path);
        }

        if ($unchanged !== []) {
            $io->writeln(array_map(static fn (string $path): string => 'Unchanged ' . $path, $unchanged));

            return self::SUCCESS;
        }

        $generated = $this->generator->generate($workingDataset, $baseDatasetArray, time());
        if ($generated === null) {
            $io->writeln('No rate change, nothing generated.');

            return self::SUCCESS;
        }

        $migrationPath = $this->migrationPath($generated->className);
        $testPath = $this->testPath($generated->className);
        $this->filesystem->dumpFile($this->projectDir . '/' . $migrationPath, $generated->migration);
        $this->filesystem->dumpFile($this->projectDir . '/' . $testPath, $generated->test);

        $io->writeln([$migrationPath, $testPath]);

        return self::SUCCESS;
    }

    /**
     * Regenerating with the timestamp of a file this branch generated before reproduces it byte for byte as long as
     * the rates did not move, and then neither the file nor its timestamp has to change.
     *
     * @param array<string> $branchFiles
     * @param array<mixed> $workingDataset
     * @param array<mixed> $baseDataset
     *
     * @return list<string> the migration and its test, empty if nothing can be kept
     */
    private function findUnchanged(array $branchFiles, array $workingDataset, array $baseDataset): array
    {
        foreach ($branchFiles as $path) {
            if (preg_match('#/Migration(\d+)DefaultTaxRates\.php\z#', $path, $matches) !== 1) {
                continue;
            }

            $candidate = $this->generator->generate($workingDataset, $baseDataset, (int) $matches[1]);
            if ($candidate === null) {
                continue;
            }

            $migrationPath = $this->migrationPath($candidate->className);
            $testPath = $this->testPath($candidate->className);
            if ($path === $migrationPath
                && $this->hasContent($migrationPath, $candidate->migration)
                && $this->hasContent($testPath, $candidate->test)
            ) {
                return [$migrationPath, $testPath];
            }
        }

        return [];
    }

    private function hasContent(string $relativePath, string $content): bool
    {
        $path = $this->projectDir . '/' . $relativePath;

        return $this->filesystem->exists($path) && $this->filesystem->readFile($path) === $content;
    }

    private function migrationPath(string $className): string
    {
        return GeneratedMigrationFiles::MIGRATION_DIRECTORY . '/' . $className . '.php';
    }

    private function testPath(string $className): string
    {
        return GeneratedMigrationFiles::TEST_DIRECTORY . '/' . $className . 'Test.php';
    }
}
