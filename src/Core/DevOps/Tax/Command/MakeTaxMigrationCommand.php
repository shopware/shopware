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

        $timestamp = time();
        $generated = $this->generator->generate(
            $this->datasetFile->decode($this->datasetFile->read()),
            $this->datasetFile->decode($baseDataset),
            $timestamp,
        );

        // a regeneration replaces what this branch generated before, files that exist on the base stay
        $replaced = array_diff(
            $this->generatedFiles->inWorkingTree($this->projectDir),
            $this->baseDatasetReader->listGeneratedFiles($this->projectDir, $base)
        );
        foreach ($replaced as $path) {
            $this->filesystem->remove($this->projectDir . '/' . $path);
            $io->writeln('Removed ' . $path);
        }

        if ($generated === null) {
            $io->writeln('No rate change, nothing generated.');

            return self::SUCCESS;
        }

        $migrationPath = GeneratedMigrationFiles::MIGRATION_DIRECTORY . '/' . $generated->className . '.php';
        $testPath = GeneratedMigrationFiles::TEST_DIRECTORY . '/' . $generated->className . 'Test.php';
        $this->filesystem->dumpFile($this->projectDir . '/' . $migrationPath, $generated->migration);
        $this->filesystem->dumpFile($this->projectDir . '/' . $testPath, $generated->test);

        $io->writeln([$migrationPath, $testPath]);

        return self::SUCCESS;
    }
}
