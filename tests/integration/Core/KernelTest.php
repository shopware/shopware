<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Covers the artifacts `Shopware\Core\Kernel::dumpContainer()` writes next to the generated cache
 * folder. Both tests compile a real container, so they redirect the cache root away from the
 * project's `var/cache` via `APP_CACHE_DIR` and boot their own kernel.
 *
 * @internal
 */
#[Package('framework')]
class KernelTest extends TestCase
{
    use EnvTestBehaviour;

    private string $appCacheDir;

    /**
     * `Kernel` derives this from `APP_CACHE_DIR` and writes both artifacts directly into it.
     */
    private string $cacheRootDir;

    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->appCacheDir = sys_get_temp_dir() . '/shopware-kernel-test-' . bin2hex(random_bytes(8));
        $this->cacheRootDir = $this->appCacheDir . '/var/cache';

        $this->setEnvVars(['APP_CACHE_DIR' => $this->appCacheDir]);
    }

    protected function tearDown(): void
    {
        // without this the redirected APP_CACHE_DIR leaks into every later test in the same process
        $this->resetEnvVars();
        $this->filesystem->remove($this->appCacheDir);
    }

    public function testBootDumpsCacheDirTagAndOpcachePreloadFile(): void
    {
        $kernel = KernelLifecycleManager::createKernel();

        try {
            $kernel->boot();

            static::assertFileExists($this->cacheRootDir . '/CACHEDIR.TAG');

            // the dumped container lives in a `ContainerXXXXXXX` sub namespace, its short name is the container class
            $containerClass = basename(str_replace('\\', '/', $kernel->getContainer()::class));
            $preloadedFile = basename($kernel->getCacheDir()) . '/' . $containerClass . '.preload.php';

            static::assertSame(
                "<?php\n\nrequire_once __DIR__ . '/" . $preloadedFile . '\';',
                (string) file_get_contents($this->cacheRootDir . '/opcache-preload.php')
            );

            // `__DIR__` of the preload file is the cache root, so the relative require must resolve
            static::assertFileExists($this->cacheRootDir . '/' . $preloadedFile);
        } finally {
            $kernel->shutdown();
        }
    }

    public function testBootIntoAWarmupCacheDirSkipsTheOpcachePreloadFile(): void
    {
        $kernel = KernelLifecycleManager::createKernel();

        try {
            // `reboot()` is how `cache:clear` warms up a container: the trailing underscore marks the
            // build directory as a warmup directory and becomes the `kernel.cache_dir` parameter
            $kernel->reboot($kernel->getCacheDir() . '_');

            static::assertFileExists($this->cacheRootDir . '/CACHEDIR.TAG');
            static::assertFileDoesNotExist($this->cacheRootDir . '/opcache-preload.php');
        } finally {
            $kernel->shutdown();
        }
    }

    public function testMajorFeatureToggleBootsSeparateDefaultBuildDirs(): void
    {
        $this->setEnvVars([
            'APP_BUILD_DIR' => null,
            'FEATURE_ALL' => 'false',
            'V6_8_0_0' => 'false',
        ]);
        $inactiveKernel = KernelLifecycleManager::createKernel();

        try {
            $inactiveKernel->boot();
            $inactiveCacheDir = $inactiveKernel->getCacheDir();
            $inactiveBuildDir = $inactiveKernel->getBuildDir();
            static::assertSame($inactiveCacheDir, $inactiveBuildDir);
            static::assertDirectoryExists($inactiveCacheDir);
            static::assertDirectoryExists($inactiveBuildDir);
        } finally {
            $inactiveKernel->shutdown();
        }

        $this->setEnvVars(['V6_8_0_0' => 'true']);
        $activeKernel = KernelLifecycleManager::createKernel();

        try {
            $activeKernel->boot();
            static::assertNotSame($inactiveCacheDir, $activeKernel->getCacheDir());
            static::assertNotSame($inactiveBuildDir, $activeKernel->getBuildDir());
            static::assertSame($activeKernel->getCacheDir(), $activeKernel->getBuildDir());
            static::assertDirectoryExists($activeKernel->getCacheDir());
            static::assertDirectoryExists($activeKernel->getBuildDir());
            static::assertDirectoryExists($inactiveCacheDir);
            static::assertDirectoryExists($inactiveBuildDir);
        } finally {
            $activeKernel->shutdown();
        }
    }

    public function testBootOnAWarmCacheRegistersTheBundlesOfTheKernel(): void
    {
        $kernel = KernelLifecycleManager::createKernel();

        try {
            $kernel->boot();
            $bundleNames = array_keys($kernel->getBundles());
        } finally {
            $kernel->shutdown();
        }

        // the second kernel finds the container that the first one dumped
        $warmKernel = KernelLifecycleManager::createKernel();

        try {
            $warmKernel->boot();

            static::assertSame($bundleNames, array_keys($warmKernel->getBundles()));

            // the plugin loader is a bundle with constructor arguments, it must be the instance of the kernel
            $pluginLoader = $warmKernel->getPluginLoader();
            static::assertSame($pluginLoader, $warmKernel->getBundle($pluginLoader->getName()));
        } finally {
            $warmKernel->shutdown();
        }
    }

    public function testRebootRegistersTheBundlesAgain(): void
    {
        $kernel = KernelLifecycleManager::createKernel();

        try {
            $kernel->boot();
            $bundleNames = array_keys($kernel->getBundles());

            $kernel->reboot(null);

            static::assertSame($bundleNames, array_keys($kernel->getBundles()));
        } finally {
            $kernel->shutdown();
        }
    }

    public function testBootRegistersTheBundlesWhenACompiledBundleListExists(): void
    {
        $kernel = KernelLifecycleManager::createKernel();

        try {
            $kernel->boot();
            $bundleNames = array_keys($kernel->getBundles());
            $containerClass = basename(str_replace('\\', '/', $kernel->getContainer()::class));
            $bundleListPath = $kernel->getBuildDir() . '/' . $containerClass . '.bundles.php';
            $pluginLoaderClass = $kernel->getPluginLoader()::class;
        } finally {
            $kernel->shutdown();
        }

        // Symfony 8.2 writes this list next to the container and creates the listed bundles without constructor arguments
        $this->filesystem->dumpFile($bundleListPath, \sprintf('<?php return [[], [new \%s()]];', $pluginLoaderClass));
        // in debug mode Symfony reads the list only when it is newer than `config/bundles.php`
        $this->filesystem->touch($bundleListPath, time() + 1);

        $warmKernel = KernelLifecycleManager::createKernel();

        try {
            $warmKernel->boot();

            static::assertSame($bundleNames, array_keys($warmKernel->getBundles()));
        } finally {
            $warmKernel->shutdown();
        }
    }
}
