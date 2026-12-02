<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Plugin\Util;

use League\Flysystem\FilesystemOperator;
use League\Flysystem\Visibility;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\Adapter\Filesystem\Plugin\CopyBatch;
use Shopware\Core\Framework\Adapter\Filesystem\Plugin\CopyBatchInput;
use Shopware\Core\Framework\App\AppAssetFileFilter;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\App\Source\SourceResolver;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Parameter\AdditionalBundleParameters;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Exception\PluginNotFoundException;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\KernelPluginLoader;
use Shopware\Core\Framework\Plugin\PluginException;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Installer\Installer;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\HttpKernel\KernelInterface;

#[Package('framework')]
class AssetService
{
    /**
     * @internal
     */
    public function __construct(
        private readonly FilesystemOperator $filesystem,
        private readonly FilesystemOperator $privateFilesystem,
        private readonly KernelInterface $kernel,
        private readonly KernelPluginLoader $pluginLoader,
        private readonly CacheInvalidator $cacheInvalidator,
        private readonly SourceResolver $sourceResolver,
        private readonly ParameterBagInterface $parameterBag,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly AppAssetFileFilter $appAssetFileFilter = new AppAssetFileFilter(),
    ) {
    }

    /**
     * @throws PluginNotFoundException
     */
    public function copyAssetsFromBundle(string $bundleName, bool $force = false): void
    {
        $bundle = $this->getBundle($bundleName);

        $this->copyAssets($bundle, $force);

        if ($bundle instanceof Plugin) {
            foreach ($this->getAdditionalBundles($bundle) as $bundle) {
                $this->copyAssets($bundle, $force);
            }
        }
    }

    public function copyAssets(BundleInterface $bundle, bool $force = false): void
    {
        $this->copyAssetsFromBundleOrApp(
            $bundle->getPath() . '/Resources/public',
            $bundle->getName(),
            $force
        );
    }

    /**
     * @throws AdapterException if the app has no asset directory of its own, a bundle or plugin owns it, or a file path resolves outside of it
     */
    public function copyAssetsFromApp(string $appName, string $appPath, bool $force = false): void
    {
        $this->getAppAssetDirectory($appName);

        $fs = $this->sourceResolver->filesystemForAppName($appName);
        $publicDirectory = $fs->path('Resources/public');

        if (!$fs->has('Resources/public') || !\is_dir($publicDirectory)) {
            // Files published by a previous version may include unsafe ones, which must not stay public.
            $this->removeObsoleteAppAssets($appName);

            return;
        }

        $this->copyAssetsFromBundleOrApp(
            $publicDirectory,
            $appName,
            $force,
            isApp: true
        );
    }

    public function removeAssetsOfBundle(string $bundleName): void
    {
        $this->removeAssets($bundleName);

        try {
            $bundle = $this->getBundle($bundleName);

            if ($bundle instanceof Plugin) {
                foreach ($this->getAdditionalBundles($bundle) as $bundle) {
                    $this->removeAssets($bundle->getName());
                }
            }
        } catch (PluginNotFoundException) {
            // plugin is already unloaded, we cannot find it. Ignore it
        }
    }

    public function removeAssets(string $name): void
    {
        if ($this->getAssetDirectory($name) !== null) {
            $this->filesystem->deleteDirectory($this->getTargetDirectory($name));
        }

        $manifest = $this->getManifest();

        unset($manifest[mb_strtolower($name)]);
        $this->writeManifest($manifest);
    }

    /**
     * @internal
     *
     * @param list<string> $allAppNames
     */
    public function removeAssetsOfApp(string $appName, array $allAppNames): void
    {
        $assetDirectory = $this->getAssetDirectory($appName);

        if ($assetDirectory === null
            || $this->findBundleByAssetDirectory($assetDirectory) !== null
            || $this->findOtherAppByAssetDirectory($appName, $assetDirectory, $allAppNames) !== null
        ) {
            return;
        }

        $this->removeAssets($appName);
    }

    /**
     * @internal
     *
     * @param list<string> $allAppNames
     *
     * @throws AdapterException if the app has no asset directory of its own below "bundles" or a file in "Resources/public" lies outside of it
     */
    public function validateAppAssetDirectory(Manifest $manifest, array $allAppNames): void
    {
        $appName = $manifest->getMetadata()->getName();
        $assetDirectory = $this->getAppAssetDirectory($appName);
        $otherAppName = $this->findOtherAppByAssetDirectory($appName, $assetDirectory, $allAppNames);

        if ($otherAppName !== null) {
            throw AdapterException::assetDirectoryInUse($appName, $otherAppName); // @phpstan-ignore shopware.domainException (The same exception class and error codes as the fix in the 6.7 AssetService, which lives in Adapter\Asset)
        }

        $publicDirectory = $this->sourceResolver->filesystemForManifest($manifest)->path('Resources/public');

        if (!is_dir($publicDirectory)) {
            return;
        }

        foreach ($this->getBundleFiles($publicDirectory, isApp: false) as $file) {
            if (!$this->isInsideAssetDirectory($file->getRelativePathname())) {
                throw AdapterException::invalidAssetPath($this->getTargetDirectory($appName), $file->getRelativePathname()); // @phpstan-ignore shopware.domainException (The same exception class and error codes as the fix in the 6.7 AssetService, which lives in Adapter\Asset)
            }
        }
    }

    private function removeObsoleteAppAssets(string $appName): void
    {
        $appName = mb_strtolower($appName);

        if (!isset($this->getManifest()[$appName]) && !$this->filesystem->directoryExists($this->getTargetDirectory($appName))) {
            return;
        }

        $this->removeAssetsOfApp($appName, []);

        if (!EnvironmentHelper::getVariable('SHOPWARE_SKIP_ASSET_INSTALL_CACHE_INVALIDATION', false)) {
            $this->cacheInvalidator->invalidate(['asset-metaData'], true);
        }
    }

    private function copyAssetsFromBundleOrApp(string $originDirectory, string $bundleOrAppName, bool $force, bool $isApp = false): void
    {
        $bundleOrAppName = mb_strtolower($bundleOrAppName);

        if (!is_dir($originDirectory)) {
            return;
        }

        $manifest = $this->getManifest();

        if ($force) {
            unset($manifest[$bundleOrAppName]);
        }

        $targetDirectory = $this->getTargetDirectory($bundleOrAppName);

        if (empty($manifest) || !isset($manifest[$bundleOrAppName])) {
            // if there is no manifest file or no entry for the current bundle, we need to remove all assets and start fresh
            $this->filesystem->deleteDirectory($targetDirectory);
        }

        if (!$this->filesystem->directoryExists($targetDirectory)) {
            $this->filesystem->createDirectory($targetDirectory);
        }

        $remoteBundleManifest = $manifest[$bundleOrAppName] ?? [];
        $localBundleManifest = $this->buildBundleManifest(
            $this->getBundleFiles($originDirectory, $isApp)
        );

        if ($remoteBundleManifest === $localBundleManifest) {
            return;
        }

        $this->sync($originDirectory, $targetDirectory, $localBundleManifest, $remoteBundleManifest);

        $manifest[$bundleOrAppName] = $localBundleManifest;
        $this->writeManifest($manifest);

        if (!EnvironmentHelper::getVariable('SHOPWARE_SKIP_ASSET_INSTALL_CACHE_INVALIDATION', false)) {
            $this->cacheInvalidator->invalidate(['asset-metaData'], true);
        }
    }

    /**
     * @return array<SplFileInfo>
     */
    private function getBundleFiles(string $directory, bool $isApp): array
    {
        $files = Finder::create()
            ->ignoreDotFiles(false)
            ->files()
            ->in($directory)
            ->filter(function (SplFileInfo $file) use ($isApp): bool {
                if (!$isApp || $this->appAssetFileFilter->isPublishable($file->getRelativePathname())) {
                    return true;
                }

                $this->logger->warning('Skipped unsafe public app asset.', ['path' => $file->getPathname()]);

                return false;
            })
            ->getIterator();

        return array_values(iterator_to_array($files));
    }

    /**
     * @param array<SplFileInfo> $files
     *
     * @return array<string, string>
     */
    private function buildBundleManifest(array $files): array
    {
        $localManifest = array_combine(
            array_map(fn (SplFileInfo $file) => $file->getRelativePathname(), $files),
            array_map(fn (SplFileInfo $file) => Hasher::hashFile($file->getPathname()), $files)
        );

        ksort($localManifest);

        return $localManifest;
    }

    /**
     * Adopted from symfony, as they also strip the bundle suffix:
     * https://github.com/symfony/symfony/blob/7.2/src/Symfony/Bundle/FrameworkBundle/Command/AssetsInstallCommand.php#L128
     */
    private function getAssetDirectory(string $name): ?string
    {
        if ($this->filesystemRefusesPath($name)) {
            return null;
        }

        $assetDir = (string) preg_replace('/bundle$/', '', mb_strtolower($name));

        if ($assetDir === '' || str_starts_with($assetDir, '.') || strpbrk($assetDir, '/\\') !== false) {
            return null;
        }

        return $assetDir;
    }

    /**
     * @throws AdapterException
     */
    private function getTargetDirectory(string $name): string
    {
        $assetDir = $this->getAssetDirectory($name);

        if ($assetDir === null) {
            throw AdapterException::invalidAssetDirectory($name); // @phpstan-ignore shopware.domainException (The same exception class and error codes as the fix in the 6.7 AssetService, which lives in Adapter\Asset)
        }

        return 'bundles/' . $assetDir;
    }

    /**
     * @throws AdapterException if the name has no asset directory of its own or a kernel bundle or plugin owns it
     */
    private function getAppAssetDirectory(string $appName): string
    {
        $assetDirectory = $this->getAssetDirectory($appName);

        if ($assetDirectory === null) {
            throw AdapterException::invalidAssetDirectory($appName); // @phpstan-ignore shopware.domainException (The same exception class and error codes as the fix in the 6.7 AssetService, which lives in Adapter\Asset)
        }

        $bundleName = $this->findBundleByAssetDirectory($assetDirectory);

        if ($bundleName !== null) {
            throw AdapterException::assetDirectoryInUse($appName, $bundleName); // @phpstan-ignore shopware.domainException (The same exception class and error codes as the fix in the 6.7 AssetService, which lives in Adapter\Asset)
        }

        return $assetDirectory;
    }

    /**
     * The owner of an asset directory is found by name and not by reading the directories below "bundles":
     * a directory exists only after its owner published files, and the directory of the app itself exists on every update and removal.
     *
     * `assets:install` publishes the Installer without it being a kernel bundle.
     * The additional bundles of inactive plugins stay out, as their classes may not load on this Shopware version.
     */
    private function findBundleByAssetDirectory(string $assetDirectory): ?string
    {
        $bundles = [
            ...array_values($this->kernel->getBundles()),
            new Installer(),
            ...array_values($this->pluginLoader->getPluginInstances()->all()),
        ];

        foreach ($bundles as $bundle) {
            if ($this->getAssetDirectory($bundle->getName()) === $assetDirectory) {
                return $bundle->getName();
            }
        }

        return null;
    }

    /**
     * @param list<string> $allAppNames
     */
    private function findOtherAppByAssetDirectory(string $appName, string $assetDirectory, array $allAppNames): ?string
    {
        foreach ($allAppNames as $otherAppName) {
            // App names are unique regardless of case, so a different spelling of the same name is the app itself.
            if (mb_strtolower($otherAppName) !== mb_strtolower($appName)
                && $this->getAssetDirectory($otherAppName) === $assetDirectory
            ) {
                return $otherAppName;
            }
        }

        return null;
    }

    /**
     * The filesystem treats backslashes as directory separators.
     */
    private function isInsideAssetDirectory(string $relativePath): bool
    {
        if ($this->filesystemRefusesPath($relativePath)) {
            return false;
        }

        return !\in_array('..', explode('/', str_replace('\\', '/', $relativePath)), true);
    }

    /**
     * The filesystem throws on control and format characters and on invalid UTF-8, for which the match fails.
     */
    private function filesystemRefusesPath(string $path): bool
    {
        return preg_match('#\p{C}#u', $path) !== 0;
    }

    /**
     * Each manifest is a hashmap of file names and their content hash, eg:
     * [
     *     'file1' => 'a1b2c3',
     *     'file2' => 'a2b4c6',
     * ]
     *
     * @param array<string, string> $localManifest
     * @param array<string, string> $remoteManifest
     */
    private function sync(string $originDir, string $targetDirectory, array $localManifest, array $remoteManifest): void
    {
        // compare the file names and hashes: will return a list of files not present in remote as well
        // as files with changed hashes
        $uploads = array_keys(array_diff_assoc($localManifest, $remoteManifest));

        // diff the opposite way to find files which are present remote, but not locally.
        // we use array_diff_key because we don't care about the hash, just the file names
        $removes = array_keys(array_diff_key($remoteManifest, $localManifest));

        foreach ($uploads as $file) {
            if (!$this->isInsideAssetDirectory($file)) {
                throw AdapterException::invalidAssetPath($targetDirectory, $file); // @phpstan-ignore shopware.domainException (The same exception class and error codes as the fix in the 6.7 AssetService, which lives in Adapter\Asset)
            }
        }

        foreach ($removes as $file) {
            if ($this->isInsideAssetDirectory($file)) {
                $this->filesystem->delete($targetDirectory . '/' . $file);
            }
        }

        $batches = [];

        foreach ($uploads as $file) {
            $batches[] = new CopyBatchInput(
                $originDir . '/' . $file,
                [$targetDirectory . '/' . $file],
                $this->parameterBag->get('shopware.filesystem.asset.config')['visibility'] ?? Visibility::PUBLIC,
            );
        }

        CopyBatch::copy($this->filesystem, ...$batches);
    }

    /**
     * @throws PluginNotFoundException
     */
    private function getBundle(string $bundleName): BundleInterface
    {
        try {
            $bundle = $this->kernel->getBundle($bundleName);
        } catch (\InvalidArgumentException) {
            $bundle = $this->pluginLoader->getPluginInstances()->get($bundleName);
        }

        if ($bundle === null) {
            throw PluginException::notFound($bundleName);
        }

        return $bundle;
    }

    /**
     * @return array<BundleInterface>
     */
    private function getAdditionalBundles(Plugin $bundle): array
    {
        $params = new AdditionalBundleParameters(
            $this->pluginLoader->getClassLoader(),
            $this->pluginLoader->getPluginInstances(),
            $this->parameterBag->all()
        );

        return $bundle->getAdditionalBundles($params);
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function getManifest(): array
    {
        if ($this->areAssetsStoredLocally()) {
            return [];
        }

        $hashes = [];
        if ($this->privateFilesystem->fileExists('asset-manifest.json')) {
            $hashes = json_decode(
                $this->privateFilesystem->read('asset-manifest.json'),
                true,
                \JSON_THROW_ON_ERROR
            );
        }

        return $hashes;
    }

    /**
     * @param array<string, array<string, string>> $manifest
     */
    private function writeManifest(array $manifest): void
    {
        if ($this->areAssetsStoredLocally()) {
            return;
        }

        $this->privateFilesystem->write(
            'asset-manifest.json',
            json_encode($manifest, \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR)
        );
    }

    private function areAssetsStoredLocally(): bool
    {
        return $this->parameterBag->get('shopware.filesystem.asset.type') === 'local';
    }
}
