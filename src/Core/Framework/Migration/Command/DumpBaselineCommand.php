<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Migration\Command;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\Baseline\Baseline;
use Shopware\Core\Framework\Migration\Baseline\BaselineDumper;
use Shopware\Core\Framework\Migration\Baseline\BaselineLocator;
use Shopware\Core\Framework\Migration\MigrationException;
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
#[Package('framework')]
#[AsCommand(
    name: 'database:dump-baseline',
    description: 'Dumps the schema and the executed migrations of the current database as the installation baseline of a major version',
)]
class DumpBaselineCommand extends Command
{
    /**
     * @internal
     */
    public function __construct(
        private readonly BaselineDumper $dumper,
        private readonly string $projectDir,
        private readonly Filesystem $filesystem,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('major', null, InputOption::VALUE_REQUIRED, 'The major version the baseline is created for, e.g. "8" for 6.8')
            ->addOption('data-dir', null, InputOption::VALUE_REQUIRED, 'Additionally writes the content of every table as JSON into this directory, as a reference for the seeders');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $major = (int) $input->getOption('major');
        if ($major < 1) {
            throw MigrationException::invalidArgument('The option --major is required and has to be the number of a major version, e.g. "8" for 6.8.');
        }

        // the baselines are part of the bundles, which only lie at this place in the repository of the platform
        if (!$this->filesystem->exists($this->projectDir . '/src/' . BaselineDumper::CORE . '/Migration')) {
            throw MigrationException::baselineDumpFailed('The baseline can only be dumped in the repository of the Shopware platform.');
        }

        $this->dumper->assertDumpable();

        $written = [];
        foreach ($this->dumper->getBundles() as $bundle) {
            $baseline = new Baseline(\sprintf('%s/src/%s/Migration/%s/V6_%d', $this->projectDir, $bundle, BaselineLocator::DIRECTORY, $major));

            $schema = $this->dumper->dumpSchema($bundle);
            $manifest = $this->dumper->dumpManifest($bundle);

            $this->filesystem->dumpFile($baseline->getPath(Baseline::SCHEMA_FILE), $schema);
            $this->filesystem->dumpFile($baseline->getPath(Baseline::MANIFEST_FILE), $manifest);

            $written[] = [
                $bundle,
                substr_count($schema, 'CREATE TABLE '),
                substr_count($manifest, ' => '),
                $this->filesystem->makePathRelative($baseline->directory, $this->projectDir),
            ];
        }

        $io->table(['Bundle', 'Tables', 'Migrations', 'Directory'], $written);

        $dataDir = $input->getOption('data-dir');
        if (\is_string($dataDir) && $dataDir !== '') {
            $tables = 0;
            foreach ($this->dumper->dumpData() as $table => $rows) {
                $this->filesystem->dumpFile(
                    $dataDir . '/' . $table . '.json',
                    json_encode($rows, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR) . "\n"
                );
                ++$tables;
            }

            $io->writeln(\sprintf('Wrote the content of %d tables to %s', $tables, $dataDir));
        }

        $io->success('Baseline dumped. A bundle uses it for installations as soon as it also has a ' . Baseline::SEEDER_FILE . '.');

        return self::SUCCESS;
    }
}
