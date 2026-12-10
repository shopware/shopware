<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[Package('discovery')]
#[AsCommand(name: 'cms:page:migrate-to-content-system', description: 'Rebuilds a CMS layout as an Experience Studio content layout')]
class MigrateCmsPageCommand extends Command
{
    public function __construct(private readonly CmsPageMigrator $migrator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('cmsPageId', InputArgument::REQUIRED, 'The id of the CMS page to migrate')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the migrated elements instead of saving them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $result = $this->migrator->migrate(
            (string) $input->getArgument('cmsPageId'),
            Context::createCLIContext(),
            (bool) $input->getOption('dry-run'),
        );

        if ($result->notes !== []) {
            $io->section('Migration notes');
            $io->listing($result->notes);
        }

        if ($result->layoutId === null) {
            $io->writeln((string) json_encode($result->payload, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
            $io->success(\sprintf('Dry run for root source "%s", nothing was saved.', $result->rootSource));

            return self::SUCCESS;
        }

        $io->success(\sprintf('Saved content layout %s with root source "%s".', $result->layoutId, $result->rootSource));

        return self::SUCCESS;
    }
}
