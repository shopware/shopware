<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\TestCaseBase;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Kernel;
use Shopware\Core\TestBootstrapper;
use Shopware\Tests\Integration\Core\Framework\TestCaseBase\_fixtures\BootstrapperIndexerPlugin\BootstrapperIndexerPlugin;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[Package('framework')]
class TestBootstrapperTest extends TestCase
{
    private const PLUGIN_PATH = 'tests/integration/Core/Framework/TestCaseBase/_fixtures/BootstrapperIndexerPlugin';

    private const ENVIRONMENT_KEYS = ['DATABASE_URL', 'PROJECT_ROOT', 'APP_CACHE_DIR'];

    public function testForcedInstallDoesNotRunThePluginsOfTheOldDatabase(): void
    {
        $suiteKernel = $this->getStaticProperty(KernelLifecycleManager::class, 'kernel');
        $suiteLifecycleConnection = $this->getStaticProperty(KernelLifecycleManager::class, 'connection');
        $suiteKernelConnection = $this->getStaticProperty(Kernel::class, 'connection');
        $suiteServer = array_intersect_key($_SERVER, array_flip(self::ENVIRONMENT_KEYS));
        $suiteEnv = array_intersect_key($_ENV, array_flip(self::ENVIRONMENT_KEYS));

        $suiteConnection = KernelLifecycleManager::getConnection();
        $suiteDatabase = (string) $suiteConnection->getDatabase();
        $ownDatabaseUrl = $this->createOwnDatabaseUrl((string) $_SERVER['DATABASE_URL'], $suiteDatabase);
        $projectDir = (string) $_SERVER['PROJECT_ROOT'];

        $ownCacheDir = sys_get_temp_dir() . '/' . uniqid('shopware-test-bootstrapper-', true);

        $this->detachSuiteKernelAndConnections();
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = $ownDatabaseUrl;
        $_SERVER['APP_CACHE_DIR'] = $_ENV['APP_CACHE_DIR'] = $ownCacheDir;

        $ownDatabase = null;

        try {
            $this->runForcedInstall($projectDir);
            $ownConnection = KernelLifecycleManager::getConnection();
            $ownDatabase = (string) $ownConnection->getDatabase();
            static::assertNotSame($suiteDatabase, $ownDatabase);

            $this->activateFixturePlugin($ownConnection);

            $this->runForcedInstall($projectDir);

            static::assertSame(0, (int) KernelLifecycleManager::getConnection()->fetchOne(
                'SELECT COUNT(*) FROM `plugin` WHERE `name` = ?',
                ['BootstrapperIndexerPlugin'],
            ));
        } finally {
            KernelLifecycleManager::ensureKernelShutdown();
            $this->closeStaticConnection(KernelLifecycleManager::class);
            $this->closeStaticConnection(Kernel::class);

            $this->setStaticProperty(KernelLifecycleManager::class, 'kernel', $suiteKernel);
            $this->setStaticProperty(KernelLifecycleManager::class, 'connection', $suiteLifecycleConnection);
            $this->setStaticProperty(Kernel::class, 'connection', $suiteKernelConnection);
            $this->restoreEnvironment($suiteServer, $suiteEnv);

            $suiteConnection->executeStatement(\sprintf('DROP DATABASE IF EXISTS `%s`', $ownDatabase ?? $suiteDatabase . '_bootstrapper_test'));
            (new Filesystem())->remove($ownCacheDir);
        }

        static::assertSame($suiteKernel, $this->getStaticProperty(KernelLifecycleManager::class, 'kernel'));
        static::assertSame($suiteDatabase, KernelLifecycleManager::getConnection()->getDatabase());
    }

    private function runForcedInstall(string $projectDir): void
    {
        (new TestBootstrapper())
            ->setProjectDir($projectDir)
            ->setClassLoader(KernelLifecycleManager::getClassLoader())
            ->setLoadEnvFile(false)
            ->setPlatformEmbedded(false)
            ->setForceInstall(true)
            ->setOutput(new BufferedOutput())
            ->bootstrap();
    }

    private function activateFixturePlugin(Connection $connection): void
    {
        $connection->insert('plugin', [
            'id' => Uuid::randomBytes(),
            'name' => 'BootstrapperIndexerPlugin',
            'base_class' => BootstrapperIndexerPlugin::class,
            'path' => self::PLUGIN_PATH,
            'autoload' => json_encode(['psr-4' => ['Shopware\\Tests\\Integration\\Core\\Framework\\TestCaseBase\\_fixtures\\BootstrapperIndexerPlugin\\' => '']], \JSON_THROW_ON_ERROR),
            'version' => '1.0.0',
            'active' => 1,
            'managed_by_composer' => 0,
            'installed_at' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'created_at' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    private function detachSuiteKernelAndConnections(): void
    {
        $this->setStaticProperty(KernelLifecycleManager::class, 'kernel', null);
        $this->setStaticProperty(KernelLifecycleManager::class, 'connection', null);
        $this->setStaticProperty(Kernel::class, 'connection', null);
    }

    private function createOwnDatabaseUrl(string $suiteDatabaseUrl, string $suiteDatabase): string
    {
        $parts = parse_url($suiteDatabaseUrl);
        static::assertIsArray($parts);

        $auth = isset($parts['user']) ? $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : '') . '@' : '';

        return \sprintf(
            '%s://%s%s%s/%s_bootstrapper%s',
            $parts['scheme'] ?? 'mysql',
            $auth,
            $parts['host'] ?? 'localhost',
            isset($parts['port']) ? ':' . $parts['port'] : '',
            $suiteDatabase,
            isset($parts['query']) ? '?' . $parts['query'] : '',
        );
    }

    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed> $env
     */
    private function restoreEnvironment(array $server, array $env): void
    {
        foreach (self::ENVIRONMENT_KEYS as $key) {
            unset($_SERVER[$key], $_ENV[$key]);
        }

        $_SERVER = array_merge($_SERVER, $server);
        $_ENV = array_merge($_ENV, $env);
    }

    /**
     * @param class-string $class
     */
    private function closeStaticConnection(string $class): void
    {
        $connection = $this->getStaticProperty($class, 'connection');
        if ($connection instanceof Connection) {
            $connection->close();
        }
    }

    /**
     * @param class-string $class
     */
    private function getStaticProperty(string $class, string $property): mixed
    {
        return (new \ReflectionProperty($class, $property))->getValue();
    }

    /**
     * @param class-string $class
     */
    private function setStaticProperty(string $class, string $property, mixed $value): void
    {
        (new \ReflectionProperty($class, $property))->setValue(null, $value);
    }
}
