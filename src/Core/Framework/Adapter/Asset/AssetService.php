<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Asset;

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToReadFile;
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
use Shopware\Core\Framework\Deprecation\BCChange\BecomesInternal;
use Shopware\Core\Framework\Deprecation\BCChange\ClassMoved;
use Shopware\Core\Framework\Deprecation\BCChange\NewOptionalParameter;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Parameter\AdditionalBundleParameters;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Event\AssetUploadEvent;
use Shopware\Core\Framework\Plugin\Exception\PluginNotFoundException;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\KernelPluginLoader;
use Shopware\Core\Framework\Plugin\PluginException;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Installer\Installer;
use Symfony\Component\DependencyInjection\Exception\ParameterNotFoundException;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Package('framework')]
#[ClassMoved(version: 'v6.8.0', previousClassName: 'Shopware\Core\Framework\Plugin\Util\AssetService')]
#[BecomesInternal(version: 'v6.8.0')]
class AssetService
{
    private const EXTENSION_RESOURCES_DIRECTORY = 'Resources/public';
    private const ASSET_MANIFEST_FILENAME = 'asset-manifest.json';

    /**
     * @internal
     */
    public function __construct(
        private readonly FilesystemOperator $assetFilesystem,
        private readonly FilesystemOperator $privateFilesystem,
        private readonly KernelInterface $kernel,
        private readonly KernelPluginLoader $pluginLoader,
        private readonly CacheInvalidator $cacheInvalidator,
        private readonly SourceResolver $sourceResolver,
        private readonly ParameterBagInterface $parameterBag,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly AppAssetFileFilter $appAssetFileFilter = new AppAssetFileFilter(),
    ) {
    }

    /**
     * @throws \JsonException
     * @throws FilesystemException
     * @throws PluginNotFoundException
     * @throws UnableToCheckExistence
     * @throws UnableToCreateDirectory
     * @throws UnableToDeleteDirectory
     * @throws AdapterException if the bundle name resolves to no asset directory of its own or a file path resolves outside of it
     */
    public function copyAssetsFromBundle(string $bundleName, bool $force = false): void
    {
        $this->copyAssets($this->getBundle($bundleName), $force);
    }

    /**
     * @throws \JsonException
     * @throws UnableToDeleteDirectory
     * @throws UnableToCreateDirectory
     * @throws UnableToCheckExistence
     * @throws FilesystemException
     * @throws AdapterException if the bundle name resolves to no asset directory of its own or a file path resolves outside of it
     */
    public function copyAssets(BundleInterface $bundle, bool $force = false): void
    {
        if ($bundle instanceof Plugin) {
            foreach ($this->getAdditionalBundles($bundle) as $additionalBundle) {
                $this->copyAssets($additionalBundle, $force);
            }
        }

        $this->copyAssetsFromBundleOrApp(
            Path::join($bundle->getPath(), self::EXTENSION_RESOURCES_DIRECTORY),
            $bundle->getName(),
            $force,
        );
    }

    /**
     * @throws \JsonException
     * @throws FilesystemException
     * @throws UnableToCheckExistence
     * @throws UnableToCreateDirectory
     * @throws UnableToDeleteDirectory
     * @throws AdapterException
     */
    public function copyAssetsFromApp(string $appName, string $appPath, bool $force = false): void
    {
        $this->getAppAssetDirectory($appName);

        $fs = $this->sourceResolver->filesystemForAppName($appName);
        $publicDirectory = $fs->path(self::EXTENSION_RESOURCES_DIRECTORY);

        if (!$fs->has(self::EXTENSION_RESOURCES_DIRECTORY) || !\is_dir($publicDirectory)) {
            // Files published by a previous version may include unsafe ones, which must not stay public.
            $this->removeObsoleteAppAssets($appName);

            return;
        }

        $this->copyAssetsFromBundleOrApp(
            $publicDirectory,
            $appName,
            $force,
            isApp: true,
        );
    }

    /**
     * @throws \JsonException
     * @throws FilesystemException
     * @throws UnableToDeleteDirectory
     */
    #[NewOptionalParameter(version: 'v6.8.0', parameterName: 'deleteFiles', parameterType: 'bool', defaultValue: true)]
    public function removeAssetsOfBundle(string $bundleName /* , bool $deleteFiles = true */): void
    {
        $deleteFiles = \func_num_args() > 1 ? (bool) \func_get_arg(1) : true;

        $this->removeAssets($bundleName, $deleteFiles);

        $bundle = null;
        try {
            $bundle = $this->getBundle($bundleName);
        } catch (PluginNotFoundException) {
            // plugin is already unloaded, we cannot find it. Ignore it
        }

        if ($bundle instanceof Plugin) {
            foreach ($this->getAdditionalBundles($bundle) as $additionalBundle) {
                $this->removeAssets($additionalBundle->getName(), $deleteFiles);
            }
        }
    }

    /**
     * @throws \JsonException
     * @throws FilesystemException
     * @throws UnableToDeleteDirectory
     */
    #[NewOptionalParameter(version: 'v6.8.0', parameterName: 'deleteFiles', parameterType: 'bool', defaultValue: true)]
    public function removeAssets(string $name /* , bool $deleteFiles = true */): void
    {
        $deleteFiles = \func_num_args() > 1 ? (bool) \func_get_arg(1) : true;

        if ($deleteFiles && $this->getAssetDirectory($name) !== null) {
            $this->assetFilesystem->deleteDirectory($this->getTargetDirectory($name));
        }

        $manifest = $this->getManifest();

        unset($manifest[mb_strtolower($name)]);
        $this->writeManifest($manifest);
    }

    /**
     * @internal
     *
     * @param list<string> $allAppNames
     *
     * @throws \JsonException
     * @throws FilesystemException
     * @throws UnableToDeleteDirectory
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
            throw AdapterException::assetDirectoryInUse($appName, $otherAppName);
        }

        $publicDirectory = $this->sourceResolver->filesystemForManifest($manifest)->path(self::EXTENSION_RESOURCES_DIRECTORY);

        if (!is_dir($publicDirectory)) {
            return;
        }

        foreach ($this->getBundleFiles($publicDirectory, isApp: false) as $file) {
            if (!$this->isInsideAssetDirectory($file->getRelativePathname())) {
                throw AdapterException::invalidAssetPath($this->getTargetDirectory($appName), $file->getRelativePathname());
            }
        }
    }

    /**
     * @throws \JsonException
     * @throws FilesystemException
     */
    private function removeObsoleteAppAssets(string $appName): void
    {
        $appName = mb_strtolower($appName);

        if (!isset($this->getManifest()[$appName]) && !$this->assetFilesystem->directoryExists($this->getTargetDirectory($appName))) {
            return;
        }

        $this->removeAssetsOfApp($appName, []);

        if (!EnvironmentHelper::getVariable('SHOPWARE_SKIP_ASSET_INSTALL_CACHE_INVALIDATION', false)) {
            $this->cacheInvalidator->invalidate(['asset-metaData'], true);
        }
    }

    /**
     * @throws \JsonException
     * @throws FilesystemException
     * @throws UnableToCheckExistence
     * @throws UnableToCreateDirectory
     * @throws UnableToDeleteDirectory
     */
    private function copyAssetsFromBundleOrApp(
        string $originDirectory,
        string $bundleOrAppName,
        bool $force,
        bool $isApp = false,
    ): void {
        if (!is_dir($originDirectory)) {
            return;
        }

        $bundleOrAppName = mb_strtolower($bundleOrAppName);

        $manifest = $this->getManifest();

        if ($force) {
            unset($manifest[$bundleOrAppName]);
        }

        $targetDirectory = $this->getTargetDirectory($bundleOrAppName);

        $remoteBundleManifest = $manifest[$bundleOrAppName] ?? null;

        if ($remoteBundleManifest === null) {
            // Delayed directory deletes can remove files uploaded under the same keys afterwards.
            // Unknown hashes force an overwrite while sync() deletes only obsolete files.
            $remoteBundleManifest = [];
            foreach ($this->assetFilesystem->listContents($targetDirectory, true) as $item) {
                if ($item->isFile()) {
                    $remoteBundleManifest[substr($item->path(), \strlen($targetDirectory) + 1)] = '';
                }
            }
        }

        if (!$this->assetFilesystem->directoryExists($targetDirectory)) {
            $this->assetFilesystem->createDirectory($targetDirectory);
        }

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

        return array_values(iterator_to_array($files, false));
    }

    /**
     * @param array<SplFileInfo> $files
     *
     * @return array<string, string>
     */
    private function buildBundleManifest(array $files): array
    {
        $localManifest = array_combine(
            array_map(static fn (SplFileInfo $file): string => $file->getRelativePathname(), $files),
            array_map(static fn (SplFileInfo $file): string => Hasher::hashFile($file->getPathname()), $files)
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

        $assetDir = (string) preg_replace('/bundle$/D', '', mb_strtolower($name));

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
            throw AdapterException::invalidAssetDirectory($name);
        }

        return Path::join('bundles', $assetDir);
    }

    /**
     * @throws AdapterException if the name has no asset directory of its own or a kernel bundle or plugin owns it
     */
    private function getAppAssetDirectory(string $appName): string
    {
        $assetDirectory = $this->getAssetDirectory($appName);

        if ($assetDirectory === null) {
            throw AdapterException::invalidAssetDirectory($appName);
        }

        $bundleName = $this->findBundleByAssetDirectory($assetDirectory);

        if ($bundleName !== null) {
            throw AdapterException::assetDirectoryInUse($appName, $bundleName);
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

        // diff the opposite way to find files which are present remotely, but not locally.
        // we use array_diff_key because we don't care about the hash, just the file names
        $filesToDelete = array_keys(array_diff_key($remoteManifest, $localManifest));

        $uploadEvent = $this->eventDispatcher->dispatch(new AssetUploadEvent(
            $uploads,
            $filesToDelete,
        ));

        foreach ($uploadEvent->filesToUpload as $file) {
            if (!$this->isInsideAssetDirectory($file)) {
                throw AdapterException::invalidAssetPath($targetDirectory, $file);
            }
        }

        $batches = [];
        foreach ($uploadEvent->filesToUpload as $file) {
            $batches[] = new CopyBatchInput(
                Path::join($originDir, $file),
                [Path::join($targetDirectory, $file)],
                $this->getAssetVisibility(),
            );
        }

        CopyBatch::copy($this->assetFilesystem, ...$batches);

        // Delete remote files, that are not present locally
        foreach ($uploadEvent->filesToDelete as $file) {
            if ($this->isInsideAssetDirectory($file)) {
                $this->assetFilesystem->delete(Path::join($targetDirectory, $file));
            }
        }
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
            throw PluginException::notFound($bundleName); // @phpstan-ignore shopware.domainException (Keep the existing exception until AssetService becomes internal in v6.8.0.)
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
     * @throws \JsonException
     * @throws FilesystemException
     *
     * @return array<string, array<string, string>>
     */
    private function getManifest(): array
    {
        if ($this->areAssetsStoredLocally()) {
            return [];
        }

        $hashes = [];
        try {
            $hashes = json_decode($this->privateFilesystem->read(self::ASSET_MANIFEST_FILENAME), true, flags: \JSON_THROW_ON_ERROR);
        } catch (UnableToReadFile) {
        }

        return $hashes;
    }

    /**
     * Manifest file is saved in private file system and not in asset file system itself to ensure,
     * that no information about installed apps and plugins are exposed
     *
     * @param array<string, array<string, string>> $manifest
     *
     * @throws \JsonException
     * @throws FilesystemException
     */
    private function writeManifest(array $manifest): void
    {
        if ($this->areAssetsStoredLocally()) {
            return;
        }

        $this->privateFilesystem->write(
            self::ASSET_MANIFEST_FILENAME,
            json_encode($manifest, \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR)
        );
    }

    /**
     * If the private file system is remotely, but the assets are stored locally, it could lead to problems.
     * Therefore, we do not save a manifest file at all.
     */
    private function areAssetsStoredLocally(): bool
    {
        return $this->parameterBag->get('shopware.filesystem.asset.type') === 'local';
    }

    private function getAssetVisibility(): string
    {
        $legacyVisibility = null;

        if (!Feature::isActive('v6.8.0.0')) {
            // Remove the whole $legacyVisibility block when removing the v6.8.0.0 feature flag.
            try {
                $assetConfig = $this->parameterBag->get('shopware.filesystem.asset.config');
            } catch (ParameterNotFoundException) {
                $assetConfig = null;
            }

            $legacyVisibility = \is_array($assetConfig) ? $assetConfig['visibility'] ?? null : null;
        }

        try {
            return (string) ($legacyVisibility ?? $this->parameterBag->get('shopware.filesystem.asset.visibility') ?? Visibility::PUBLIC);
        } catch (ParameterNotFoundException) {
            return Visibility::PUBLIC;
        }
    }
}
