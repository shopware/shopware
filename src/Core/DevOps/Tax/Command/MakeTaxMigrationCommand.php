<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax\Command;

use Shopware\Core\DevOps\Tax\BaseDatasetReader;
use Shopware\Core\DevOps\Tax\DefaultTaxRatesMigrationGenerator;
use Shopware\Core\DevOps\Tax\GeneratedMigrationFiles;
use Shopware\Core\DevOps\Tax\TaxException;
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

        if (!$this->isMonorepo()) {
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
            $this->decode($this->readWorkingDataset()),
            $this->decode($baseDataset),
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

    private function isMonorepo(): bool
    {
        $composerPath = $this->projectDir . '/composer.json';
        if (!$this->filesystem->exists($composerPath)) {
            return false;
        }

        $composer = json_decode($this->filesystem->readFile($composerPath), true);

        return \is_array($composer) && ($composer['name'] ?? null) === 'shopware/platform';
    }

    private function readWorkingDataset(): string
    {
        $path = $this->projectDir . '/' . DefaultTaxRatesMigrationGenerator::DATASET_PATH;
        if (!$this->filesystem->exists($path)) {
            throw TaxException::datasetNotFound(DefaultTaxRatesMigrationGenerator::DATASET_PATH);
        }

        return $this->filesystem->readFile($path);
    }

    /**
     * @return array<mixed>
     */
    private function decode(string $json): array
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
