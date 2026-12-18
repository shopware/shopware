<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Script\Execution;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\Lifecycle\Persister\ScriptPersister;
use Shopware\Core\Framework\Script\Execution\Script;
use Shopware\Core\Framework\Script\Execution\ScriptAppInformation;
use Shopware\Core\Framework\Script\Execution\ScriptLoader;
use Shopware\Core\Framework\Util\Hasher;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Twig\Cache\FilesystemCache;

/**
 * @internal
 */
#[CoversClass(ScriptLoader::class)]
class ScriptLoaderTest extends TestCase
{
    public function testGetUsesCurrentCacheDirInsteadOfCachedOne(): void
    {
        $cache = new TagAwareAdapter(new ArrayAdapter());

        $oldLoader = $this->createLoader($cache, '/old/cache', false);
        $newLoader = $this->createLoader($cache, '/new/cache', false);

        $oldScripts = $oldLoader->get('test-hook');
        static::assertCount(1, $oldScripts);
        static::assertSame($this->getCachePath('/old/cache'), $this->getTwigCachePath($oldScripts[0]));

        $newScripts = $newLoader->get('test-hook');
        static::assertCount(1, $newScripts);
        static::assertSame($this->getCachePath('/new/cache'), $this->getTwigCachePath($newScripts[0]));
    }

    public function testGetUsesDebugOptionInDebugMode(): void
    {
        $loader = $this->createLoader(new TagAwareAdapter(new ArrayAdapter()), '/some/cache', true);

        $scripts = $loader->get('test-hook');

        static::assertCount(1, $scripts);
        static::assertSame(['debug' => true], $scripts[0]->getTwigOptions());
    }

    private function createLoader(TagAwareAdapter $cache, string $cacheDir, bool $debug): ScriptLoader
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static fn (string $query): array => str_contains($query, '!= \'include\'') ? [[
                'app_id' => 'app-id',
                'scriptName' => 'test.twig',
                'script' => '',
                'hook' => 'test-hook',
                'appName' => 'TestApp',
                'appVersion' => '1.0.0',
                'integrationId' => 'integration-id',
                'lastModified' => '2025-01-01 00:00:00',
                'active' => true,
            ]] : []
        );

        return new ScriptLoader($connection, $this->createMock(ScriptPersister::class), $cache, $cacheDir, $debug);
    }

    private function getCachePath(string $cacheDir): string
    {
        return $cacheDir . '/scripts/' . Hasher::hash('TestApp1.0.0');
    }

    private function getTwigCachePath(Script $script): string
    {
        $info = $script->getScriptAppInformation();
        static::assertInstanceOf(ScriptAppInformation::class, $info);

        $twigCache = $script->getTwigOptions()['cache'] ?? null;
        static::assertInstanceOf(FilesystemCache::class, $twigCache);

        $reflection = new \ReflectionProperty($twigCache, 'directory');

        return rtrim((string) $reflection->getValue($twigCache), '/');
    }
}
