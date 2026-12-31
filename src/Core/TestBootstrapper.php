<?php declare(strict_types=1);

namespace Shopware\Core;

use Composer\Autoload\ClassLoader;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Shopware\Core\DevOps\StaticAnalyze\StaticAnalyzeKernel;
use Shopware\Core\Framework\Adapter\Kernel\KernelFactory;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\DbalKernelPluginLoader;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Test\PHPUnit\CompletionGuard\CompletionGuard;
use Shopware\Core\Test\PHPUnit\EventHook\ResetEventHooksSubscriber;
use Shopware\Core\Test\TestDefaults;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Finder\Finder;

#[Package('framework')]
class TestBootstrapper
{
    private ?ClassLoader $classLoader = null;

    private ?string $projectDir = null;

    private ?string $databaseUrl = null;

    private ?bool $forceInstall = null;

    private bool $forceInstallPlugins = false;

    private bool $platformEmbedded = true;

    private bool $loadEnvFile = true;

    private bool $commercialEnabled = false;

    private ?OutputInterface $output = null;

    /**
     * @var array<string>
     */
    private array $activePlugins = [];

    public function bootstrap(): TestBootstrapper
    {
        $_SERVER['PROJECT_ROOT'] = $_ENV['PROJECT_ROOT'] = $this->getProjectDir();
        if (!\defined('TEST_PROJECT_DIR')) {
            \define('TEST_PROJECT_DIR', $_SERVER['PROJECT_ROOT']);
        }

        $classLoader = $this->classLoader ?? require $this->getProjectDir() . '/vendor/autoload.php';

        // registered before anything below can fail, so a broken bootstrap can never disarm the guard
        CompletionGuard::register();
        ResetEventHooksSubscriber::register();

        if ($this->loadEnvFile) {
            $this->loadEnvFile();
        }

        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = $this->getDatabaseUrl();

        KernelLifecycleManager::prepare($classLoader);

        if ($this->isForceInstall() || !$this->pluginTableExists()) {
            $this->install();

            if ($this->activePlugins !== [] || $this->commercialEnabled) {
                $this->installPlugins();
            }
        } elseif ($this->forceInstallPlugins) {
            $this->installPlugins();
        }

        KernelLifecycleManager::ensureKernelShutdown();

        return $this;
    }

    public function getStaticAnalyzeKernel(): StaticAnalyzeKernel
    {
        $pluginLoader = new DbalKernelPluginLoader($this->getClassLoader(), null, $this->getKernelContainer()->get(Connection::class));

        KernelFactory::$kernelClass = StaticAnalyzeKernel::class;

        /** @var StaticAnalyzeKernel $kernel */
        $kernel = KernelFactory::create(
            environment: 'phpstan_dev',
            debug: true,
            classLoader: $this->getClassLoader(),
            pluginLoader: $pluginLoader
        );

        $kernel->boot();

        return $kernel;
    }

    public function getClassLoader(): ClassLoader
    {
        if ($this->classLoader !== null) {
            return $this->classLoader;
        }

        $classLoader = require $this->getProjectDir() . '/vendor/autoload.php';

        $this->addPluginAutoloadDev($classLoader);

        $this->classLoader = $classLoader;

        return $classLoader;
    }

    public function getProjectDir(): string
    {
        if ($this->projectDir !== null) {
            return $this->projectDir;
        }

        if (isset($_SERVER['PROJECT_ROOT']) && \is_dir($_SERVER['PROJECT_ROOT'])) {
            return $this->projectDir = $_SERVER['PROJECT_ROOT'];
        }

        if (isset($_ENV['PROJECT_ROOT']) && \is_dir($_ENV['PROJECT_ROOT'])) {
            return $this->projectDir = $_ENV['PROJECT_ROOT'];
        }

        // only test cwd if it's not platform embedded (custom/plugins)
        if (!$this->platformEmbedded && \is_dir('vendor')) {
            return $this->projectDir = (string) getcwd();
        }

        $dir = $rootDir = __DIR__;
        while (!\is_dir($dir . '/vendor')) {
            if ($dir === \dirname($dir)) {
                return $rootDir;
            }
            $dir = \dirname($dir);
        }

        return $this->projectDir = $dir;
    }

    public function getDatabaseUrl(): string
    {
        if ($this->databaseUrl !== null) {
            return $this->databaseUrl;
        }

        $dbUrlParts = parse_url($_SERVER['DATABASE_URL'] ?? '') ?: [];

        $dbUrlParts['path'] ??= 'root';
        if (!str_ends_with($dbUrlParts['path'], '_test')) {
            $dbUrlParts['path'] .= '_test';
        }

        $auth = isset($dbUrlParts['user']) ? ($dbUrlParts['user'] . (isset($dbUrlParts['pass']) ? (':' . $dbUrlParts['pass']) : '') . '@') : '';

        return $this->databaseUrl = \sprintf(
            '%s://%s%s%s%s%s',
            $dbUrlParts['scheme'] ?? 'mysql',
            $auth,
            $dbUrlParts['host'] ?? 'localhost',
            isset($dbUrlParts['port']) ? (':' . $dbUrlParts['port']) : '',
            $dbUrlParts['path'],
            isset($dbUrlParts['query']) ? ('?' . $dbUrlParts['query']) : ''
        );
    }

    public function setProjectDir(?string $projectDir): TestBootstrapper
    {
        $this->projectDir = $projectDir;

        return $this;
    }

    public function setClassLoader(ClassLoader $classLoader): TestBootstrapper
    {
        $this->classLoader = $classLoader;

        return $this;
    }

    public function setForceInstall(bool $forceInstall): TestBootstrapper
    {
        $this->forceInstall = $forceInstall;

        return $this;
    }

    public function addActivePlugins(string ...$activePlugins): TestBootstrapper
    {
        $this->activePlugins = array_unique(array_merge($this->activePlugins, $activePlugins));

        return $this;
    }

    /**
     * @param string|null $pathToComposerJson The composer.json to determine the plugin name. In most cases it's possible to find it automatically.
     *
     * Adds the calling plugin to the plugin list that is installed and activated
     */
    public function addCallingPlugin(?string $pathToComposerJson = null): TestBootstrapper
    {
        if (!$pathToComposerJson) {
            $trace = debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS);
            $callerFile = $trace[0]['file'] ?? '';

            $dir = \dirname($callerFile);
            $max = 10;
            while ($max-- > 0 && !\is_file($dir . '/composer.json')) {
                $dir = \dirname($dir);
            }

            if ($max <= 0) {
                throw new \RuntimeException('Failed to find plugin composer.json. Starting point ' . $callerFile);
            }

            $pathToComposerJson = $dir . '/composer.json';
        }

        if (!\is_file($pathToComposerJson)) {
            throw new \RuntimeException('Could not auto detect plugin name via composer.json. Path: ' . $pathToComposerJson);
        }

        $composer = json_decode((string) file_get_contents($pathToComposerJson), true, 512, \JSON_THROW_ON_ERROR);
        $baseClass = $composer['extra']['shopware-plugin-class'] ?? '';
        if ($baseClass === '') {
            throw new \RuntimeException('composer.json does not contain `extra.shopware-plugin-class`. Path: ' . $pathToComposerJson);
        }

        $parts = explode('\\', (string) $baseClass);
        $pluginName = $parts[array_key_last($parts)];

        $this->addActivePlugins($pluginName);

        return $this;
    }

    public function setPlatformEmbedded(bool $platformEmbedded): TestBootstrapper
    {
        $this->platformEmbedded = $platformEmbedded;

        return $this;
    }

    public function setLoadEnvFile(bool $loadEnvFile): TestBootstrapper
    {
        $this->loadEnvFile = $loadEnvFile;

        return $this;
    }

    public function setDatabaseUrl(?string $databaseUrl): TestBootstrapper
    {
        $this->databaseUrl = $databaseUrl;

        return $this;
    }

    /**
     * This will NOT fail, if the plugin is not available
     */
    public function setEnableCommercial(bool $enableCommercial = true): TestBootstrapper
    {
        $this->commercialEnabled = $enableCommercial;

        return $this;
    }

    public function getOutput(): OutputInterface
    {
        if ($this->output !== null) {
            return $this->output;
        }

        return $this->output = new ConsoleOutput();
    }

    public function setOutput(?OutputInterface $output): TestBootstrapper
    {
        $this->output = $output;

        return $this;
    }

    public function setForceInstallPlugins(bool $forceInstallPlugins): TestBootstrapper
    {
        $this->forceInstallPlugins = $forceInstallPlugins;

        return $this;
    }

    public function isForceInstall(): bool
    {
        if ($this->forceInstall !== null) {
            return $this->forceInstall;
        }

        return $this->forceInstall = (bool) ($_SERVER['FORCE_INSTALL'] ?? false);
    }

    public function getPluginPath(string $pluginName): ?string
    {
        // Prefer the kernel plugin loader as it knows Composer-managed plugin paths once Shopware can access the kernel/database.
        // Some tooling calls getPluginPath()/getClassLoader() without bootstrapping the application, so keep the legacy filesystem fallback for local plugins.
        try {
            $pluginPath = $this->getPluginPathFromKernelPluginLoader($pluginName);
        } catch (\Throwable) {
            $pluginPath = null;
        }

        return $pluginPath ?? $this->getPluginPathFromFilesystem($pluginName);
    }

    private function getPluginPathFromKernelPluginLoader(string $pluginName): ?string
    {
        $pluginInfos = $this->getKernel()->getPluginLoader()->getPluginInfos();

        foreach ($pluginInfos as $pluginInfo) {
            if ($pluginInfo['name'] !== $pluginName) {
                continue;
            }

            return $this->getAbsolutePluginPath($pluginInfo['path']);
        }

        return null;
    }

    private function getPluginPathFromFilesystem(string $pluginName): ?string
    {
        $pluginDirectories = [
            $this->getProjectDir() . '/custom/plugins',
            $this->getProjectDir() . '/custom/static-plugins',
        ];

        $pluginDirectories = array_filter($pluginDirectories, \is_dir(...));
        if ($pluginDirectories === []) {
            return null;
        }

        $finder = (new Finder())->directories()->in($pluginDirectories)->depth('== 0')->sortByName();
        foreach ($finder as $pluginDir) {
            $pluginPath = $pluginDir->getPathname();

            if (!is_file($pluginPath . '/composer.json')) {
                continue;
            }

            if (!is_file($pluginPath . '/src/' . $pluginName . '.php')) {
                continue;
            }

            return $pluginPath;
        }

        return null;
    }

    private function getAbsolutePluginPath(string $pluginPath): string
    {
        $pluginPath = rtrim($pluginPath, '/');

        if (str_starts_with($pluginPath, '/')) {
            return $pluginPath;
        }

        return $this->getProjectDir() . '/' . $pluginPath;
    }

    private function addPluginAutoloadDev(ClassLoader $classLoader): void
    {
        foreach ($this->activePlugins as $pluginName) {
            $kernelPluginLookupError = null;
            try {
                $pluginPath = $this->getPluginPathFromKernelPluginLoader($pluginName);
            } catch (\Throwable $exception) {
                $pluginPath = null;
                $kernelPluginLookupError = $exception;
            }

            $pluginPath ??= $this->getPluginPathFromFilesystem($pluginName);
            if ($pluginPath === null) {
                throw TestBootstrapperException::pluginNotFound($pluginName, $kernelPluginLookupError);
            }
            $plugin = json_decode((string) file_get_contents($pluginPath . '/composer.json'), true, 512, \JSON_THROW_ON_ERROR);

            $psr4 = $plugin['autoload-dev']['psr-4'] ?? [];
            $psr0 = $plugin['autoload-dev']['psr-0'] ?? [];

            foreach ($psr4 as $namespace => $paths) {
                if (\is_string($paths)) {
                    $paths = [$paths];
                }
                $mappedPaths = $this->mapPsrPaths($paths, $pluginPath);

                $classLoader->addPsr4($namespace, $mappedPaths);
                if ($classLoader->isClassMapAuthoritative()) {
                    $classLoader->setClassMapAuthoritative(false);
                }
            }

            foreach ($psr0 as $namespace => $paths) {
                if (\is_string($paths)) {
                    $paths = [$paths];
                }
                $mappedPaths = $this->mapPsrPaths($paths, $pluginPath);

                $classLoader->add($namespace, $mappedPaths);
                if ($classLoader->isClassMapAuthoritative()) {
                    $classLoader->setClassMapAuthoritative(false);
                }
            }
        }
    }

    /**
     * @param list<string> $psr
     *
     * @return list<string>
     */
    private function mapPsrPaths(array $psr, string $pluginRootPath): array
    {
        $mappedPaths = [];
        foreach ($psr as $path) {
            $mappedPaths[] = $pluginRootPath . '/' . $path;
        }

        return $mappedPaths;
    }

    private function getKernel(): Kernel
    {
        return KernelLifecycleManager::getKernel();
    }

    private function getKernelContainer(): ContainerInterface
    {
        return $this->getKernel()->getContainer();
    }

    private function pluginTableExists(): bool
    {
        try {
            $connection = $this->getKernelContainer()->get(Connection::class);
            $connection->executeQuery('SELECT 1 FROM `plugin` LIMIT 1')->fetchAllAssociative();

            return true;
        } catch (TableNotFoundException|ConnectionException) {
            // The test database or its schema does not exist yet, so it gets installed
            return false;
        } catch (\Throwable $exception) {
            // Anything else, e.g. a missing environment variable, must not be mistaken for a missing database, as installing drops it
            throw TestBootstrapperException::installationCheckFailed($exception);
        }
    }

    private function loadEnvFile(): void
    {
        if (!class_exists(Dotenv::class)) {
            throw new \RuntimeException('APP_ENV environment variable is not defined. You need to define environment variables for configuration or add "symfony/dotenv" as a Composer dependency to load variables from a .env file.');
        }

        $envFilePath = $this->getProjectDir() . '/.env';
        if (\is_file($envFilePath) || \is_file($envFilePath . '.dist') || \is_file($envFilePath . '.local.php')) {
            (new Dotenv())->usePutenv()->bootEnv($envFilePath);
        }
    }

    private function install(): void
    {
        $application = new Application($this->getKernel());

        $returnCode = $application->doRun(
            new ArrayInput(
                [
                    'command' => 'system:install',
                    '--create-database' => true,
                    '--force' => true,
                    '--drop-database' => true,
                    '--basic-setup' => true,
                    '--no-assign-theme' => true,
                ]
            ),
            $this->getOutput()
        );
        if ($returnCode !== Command::SUCCESS) {
            throw new \RuntimeException('system:install failed');
        }

        // Replace the default-cost bcrypt hash written by UserProvisioner with a low-cost
        // hash of the same password so TestUser::getAdmin() logins stay cheap.
        $this->getKernelContainer()->get(Connection::class)->executeStatement(
            'UPDATE `user` SET `password` = :password WHERE `username` = :username',
            [
                'password' => TestDefaults::HASHED_PASSWORD,
                'username' => 'admin',
            ]
        );

        // create new kernel after install
        KernelLifecycleManager::bootKernel(false);
    }

    private function installPlugins(): void
    {
        $application = new Application($this->getKernel());
        $application->doRun(new ArrayInput(['command' => 'plugin:refresh']), $this->getOutput());

        $kernel = KernelLifecycleManager::bootKernel();

        if ($this->commercialEnabled && $this->getPluginPath('SwagCommercial')) {
            $this->addActivePlugins('SwagCommercial');
        }

        if ($this->activePlugins !== []) {
            $application = new Application($kernel);

            $input = new ArrayInput([
                'command' => 'plugin:install',
                '--activate' => true,
                '--reinstall' => true,
                'plugins' => $this->activePlugins,
            ]);
            $input->setInteractive(false);
            $returnCode = $application->doRun($input, $this->getOutput());

            if ($returnCode !== Command::SUCCESS) {
                throw new \RuntimeException('system:install failed');
            }
        }

        KernelLifecycleManager::bootKernel();
    }
}
