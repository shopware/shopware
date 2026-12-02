<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Asset;

use League\Flysystem\FilesystemException;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\App\ActiveAppsLoader;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Installer\Installer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpKernel\KernelInterface;

#[Package('framework')]
#[AsCommand(
    name: 'assets:install',
    description: 'Installs bundles web assets under a public web directory',
)]
class AssetInstallCommand extends Command
{
    private const ASSET_REFUSAL_CODES = [
        AdapterException::INVALID_ASSET_DIRECTORY,
        AdapterException::ASSET_DIRECTORY_IN_USE,
        AdapterException::INVALID_ASSET_PATH,
    ];

    /**
     * @internal
     */
    public function __construct(
        private readonly KernelInterface $kernel,
        private readonly AssetService $assetService,
        private readonly ActiveAppsLoader $activeAppsLoader,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', 'f', InputOption::VALUE_NONE, 'Force the install of assets regardless of the manifest state');
    }

    /**
     * @throws \JsonException
     * @throws UnableToDeleteDirectory
     * @throws UnableToCreateDirectory
     * @throws UnableToCheckExistence
     * @throws FilesystemException
     * @throws AdapterException if a bundle resolves to no asset directory of its own or one of its asset file paths escapes it
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Copying assets');

        foreach ($this->kernel->getBundles() as $bundle) {
            $io->writeln(\sprintf('Copying files for bundle: %s', $bundle->getName()));
            $this->assetService->copyAssets($bundle, $input->getOption('force'));
        }

        foreach ($this->activeAppsLoader->getActiveApps() as $app) {
            $io->writeln(\sprintf('Copying files for app: %s', $app['name']));

            try {
                $this->assetService->copyAssetsFromApp($app['name'], $app['path'], $input->getOption('force'));
            } catch (AdapterException $e) {
                if (!\in_array($e->getErrorCode(), self::ASSET_REFUSAL_CODES, true)) {
                    throw $e;
                }

                $io->warning(\sprintf('Skipped the files of app %s: %s', $app['name'], $e->getMessage()));
            }
        }

        $io->writeln('Copying files for bundle: Installer');
        $this->assetService->copyAssets(new Installer(), $input->getOption('force'));

        $publicDir = $this->kernel->getProjectDir() . '/public/';
        if (!\is_file($publicDir . '/.htaccess') && \is_file($publicDir . '/.htaccess.dist')) {
            $io->writeln('Copying .htaccess.dist to .htaccess');
            copy($publicDir . '/.htaccess.dist', $publicDir . '/.htaccess');
        }

        $io->success('Successfully copied all bundle files');

        return self::SUCCESS;
    }
}
