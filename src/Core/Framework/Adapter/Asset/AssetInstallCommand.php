<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Asset;

use Composer\Console\Input\InputOption;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\Console\ShopwareStyle;
use Shopware\Core\Framework\App\ActiveAppsLoader;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Util\AssetService;
use Shopware\Core\Installer\Installer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpKernel\KernelInterface;

#[AsCommand(
    name: 'assets:install',
    description: 'Installs bundles web assets under a public web directory',
)]
#[Package('framework')]
class AssetInstallCommand extends Command
{
    /**
     * @internal
     */
    public function __construct(
        private readonly KernelInterface $kernel,
        private readonly AssetService $assetService,
        private readonly ActiveAppsLoader $activeAppsLoader
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', 'f', InputOption::VALUE_NONE, 'Force the install of assets regardless of the manifest state');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new ShopwareStyle($input, $output);

        foreach ($this->kernel->getBundles() as $bundle) {
            $io->writeln(\sprintf('Copying files for bundle: %s', $bundle->getName()));
            $this->assetService->copyAssetsFromBundle($bundle->getName(), $input->getOption('force'));
        }

        $skippedApps = [];
        foreach ($this->activeAppsLoader->getActiveApps() as $app) {
            $io->writeln(\sprintf('Copying files for app: %s', $app['name']));

            try {
                $this->assetService->copyAssetsFromApp($app['name'], $app['path'], $input->getOption('force'));
            } catch (AdapterException $e) {
                $skippedApps[] = $app['name'];
                $io->warning(\sprintf('Skipped the files of app %s: %s', $app['name'], $e->getMessage()));
            }
        }

        $io->writeln('Copying files for bundle: Installer');
        $this->assetService->copyAssets(new Installer(), $input->getOption('force'));

        $publicDir = $this->kernel->getProjectDir() . '/public/';

        if (!file_exists($publicDir . '/.htaccess') && file_exists($publicDir . '/.htaccess.dist')) {
            $io->writeln('Copying .htaccess.dist to .htaccess');
            copy($publicDir . '/.htaccess.dist', $publicDir . '/.htaccess');
        }

        if ($skippedApps !== []) {
            $io->warning(\sprintf('Copied the files of all bundles, but skipped the files of these apps: %s', implode(', ', $skippedApps)));

            return self::SUCCESS;
        }

        $io->success('Successfully copied all bundle files');

        return self::SUCCESS;
    }
}
