<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Plugin;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\CacheClearer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\ExtensionExtractor;
use Shopware\Core\Framework\Plugin\PluginEntity;
use Shopware\Core\Framework\Plugin\PluginException;
use Shopware\Core\Framework\Plugin\PluginManagementService;
use Shopware\Core\Framework\Plugin\PluginService;
use Shopware\Core\Framework\Plugin\PluginZipDetector;
use Shopware\Core\Framework\Store\Struct\PluginDownloadDataStruct;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(PluginManagementService::class)]
class PluginManagementServiceTest extends TestCase
{
    public function testRefreshesPluginsAfterDownloadingFromStore(): void
    {
        $client = $this->createClient([new Response()]);

        $pluginService = $this->createMock(PluginService::class);
        $pluginService->expects($this->once())->method('refreshPlugins');

        $extractor = $this->createMock(ExtensionExtractor::class);
        $extractor->expects($this->once())
            ->method('extract');

        $pluginManagementService = new PluginManagementService(
            '',
            static::createStub(PluginZipDetector::class),
            $extractor,
            $pluginService,
            static::createStub(Filesystem::class),
            static::createStub(CacheClearer::class),
            $client,
            static::createStub(EventDispatcherInterface::class)
        );

        $pluginManagementService->downloadStorePlugin(
            $this->createPluginDownloadDataStruct(PluginManagementService::PLUGIN),
            Context::createDefaultContext()
        );
    }

    public function testExtractPluginWithDetectedPlugin(): void
    {
        $client = $this->createClient([new Response()]);

        $pluginService = static::createStub(PluginService::class);

        $pluginZipDetector = $this->createMock(PluginZipDetector::class);
        $pluginZipDetector->expects($this->once())
            ->method('detect')
            ->with('/some/zip/file.zip')
            ->willReturn(PluginManagementService::PLUGIN);

        $extractor = $this->createMock(ExtensionExtractor::class);
        $extractor->expects($this->once())
            ->method('extract')
            ->with('/some/zip/file.zip');

        $cacheClearer = $this->createMock(CacheClearer::class);
        $cacheClearer->expects($this->once())
            ->method('clearContainerCache');

        $pluginManagementService = new PluginManagementService(
            '',
            $pluginZipDetector,
            $extractor,
            $pluginService,
            static::createStub(Filesystem::class),
            $cacheClearer,
            $client,
            static::createStub(EventDispatcherInterface::class)
        );

        $pluginManagementService->extractPluginZip(
            '/some/zip/file.zip',
        );
    }

    public function testExtractPluginWithDetectedApp(): void
    {
        $client = $this->createClient([new Response()]);

        $pluginService = static::createStub(PluginService::class);

        $pluginZipDetector = $this->createMock(PluginZipDetector::class);
        $pluginZipDetector->expects($this->once())
            ->method('detect')
            ->with('/some/zip/file.zip')
            ->willReturn(PluginManagementService::APP);

        $extractor = $this->createMock(ExtensionExtractor::class);
        $extractor->expects($this->once())
            ->method('extract')
            ->with('/some/zip/file.zip');

        $pluginManagementService = new PluginManagementService(
            '',
            $pluginZipDetector,
            $extractor,
            $pluginService,
            static::createStub(Filesystem::class),
            static::createStub(CacheClearer::class),
            $client,
            static::createStub(EventDispatcherInterface::class)
        );

        $pluginManagementService->extractPluginZip(
            '/some/zip/file.zip',
        );
    }

    public function testDoesNotRefreshPluginsAfterStoreDownloadIfTypeIsNotPlugin(): void
    {
        $client = $this->createClient([new Response()]);

        $pluginService = $this->createMock(PluginService::class);
        $pluginService->expects($this->never())
            ->method('refreshPlugins');

        $pluginManagementService = new PluginManagementService(
            '',
            static::createStub(PluginZipDetector::class),
            static::createStub(ExtensionExtractor::class),
            $pluginService,
            static::createStub(Filesystem::class),
            static::createStub(CacheClearer::class),
            $client,
            static::createStub(EventDispatcherInterface::class)
        );

        $pluginManagementService->downloadStorePlugin(
            $this->createPluginDownloadDataStruct(PluginManagementService::APP),
            Context::createDefaultContext()
        );
    }

    public function testDeleteWhenManaged(): void
    {
        $fs = $this->createMock(Filesystem::class);
        $fs->expects($this->never())->method('remove');

        $pluginManagementService = new PluginManagementService(
            '',
            static::createStub(PluginZipDetector::class),
            static::createStub(ExtensionExtractor::class),
            static::createStub(PluginService::class),
            $fs,
            static::createStub(CacheClearer::class),
            new Client(['handler' => new MockHandler()]),
            static::createStub(EventDispatcherInterface::class)
        );

        $plugin = new PluginEntity();
        $plugin->setManagedByComposer(true);
        $plugin->setPath('vendor/test');
        $plugin->setName('Test');

        $this->expectExceptionObject(PluginException::cannotDeleteManaged($plugin->getName()));
        $pluginManagementService->deletePlugin($plugin, Context::createDefaultContext());
    }

    public function testDeleteWhenManagedInStaticPlugins(): void
    {
        $fs = $this->createMock(Filesystem::class);
        $fs->expects($this->never())->method('remove');

        $pluginManagementService = new PluginManagementService(
            '',
            static::createStub(PluginZipDetector::class),
            static::createStub(ExtensionExtractor::class),
            static::createStub(PluginService::class),
            $fs,
            static::createStub(CacheClearer::class),
            new Client(['handler' => new MockHandler()]),
            static::createStub(EventDispatcherInterface::class)
        );

        $plugin = new PluginEntity();
        $plugin->setManagedByComposer(true);
        $plugin->setPath('custom/static-plugins/test');
        $plugin->setName('Test');

        static::expectException(PluginException::class);
        $pluginManagementService->deletePlugin($plugin, Context::createDefaultContext());
    }

    public function testDeleteWhenManagedInCustomPluginsStillWorks(): void
    {
        $fs = $this->createMock(Filesystem::class);
        $fs->expects($this->once())->method('remove');

        $pluginManagementService = new PluginManagementService(
            '',
            static::createStub(PluginZipDetector::class),
            static::createStub(ExtensionExtractor::class),
            static::createStub(PluginService::class),
            $fs,
            static::createStub(CacheClearer::class),
            new Client(['handler' => new MockHandler()]),
            static::createStub(EventDispatcherInterface::class)
        );

        $plugin = new PluginEntity();
        $plugin->setManagedByComposer(true);
        $plugin->setPath('custom/plugins//test');
        $plugin->setName('Test');

        $pluginManagementService->deletePlugin($plugin, Context::createDefaultContext());
    }

    public function testDeleteRejectsNullPath(): void
    {
        $fs = $this->createMock(Filesystem::class);
        $fs->expects($this->never())->method('remove');

        $pluginManagementService = new PluginManagementService(
            '/var/www/shopware',
            static::createStub(PluginZipDetector::class),
            static::createStub(ExtensionExtractor::class),
            static::createStub(PluginService::class),
            $fs,
            static::createStub(CacheClearer::class),
            new Client(['handler' => new MockHandler()]),
            static::createStub(EventDispatcherInterface::class)
        );

        $plugin = new PluginEntity();
        $plugin->setManagedByComposer(false);
        $plugin->setName('Test');

        $this->expectExceptionObject(PluginException::cannotDeleteInvalidPath('Test'));
        $pluginManagementService->deletePlugin($plugin, Context::createDefaultContext());
    }

    #[DataProvider('invalidPluginPathProvider')]
    public function testDeleteRejectsInvalidPath(string $path): void
    {
        $fs = $this->createMock(Filesystem::class);
        $fs->expects($this->never())->method('remove');

        $pluginManagementService = new PluginManagementService(
            '/var/www/shopware',
            static::createStub(PluginZipDetector::class),
            static::createStub(ExtensionExtractor::class),
            static::createStub(PluginService::class),
            $fs,
            static::createStub(CacheClearer::class),
            new Client(['handler' => new MockHandler()]),
            static::createStub(EventDispatcherInterface::class)
        );

        $plugin = new PluginEntity();
        $plugin->setManagedByComposer(false);
        $plugin->setPath($path);
        $plugin->setName('Test');

        $this->expectExceptionObject(PluginException::cannotDeleteInvalidPath('Test'));
        $pluginManagementService->deletePlugin($plugin, Context::createDefaultContext());
    }

    public static function invalidPluginPathProvider(): \Generator
    {
        yield 'empty path' => [''];
        yield 'whitespace-only path' => ['   '];
        yield 'current directory resolving to project root' => ['.'];
        yield 'slash resolving to project root' => ['/'];
        yield 'traversal outside project directory' => ['../outside'];
    }

    public function testDeleteRemovesOnlyIntendedPluginDirectory(): void
    {
        $fs = $this->createMock(Filesystem::class);
        $fs->expects($this->once())
            ->method('remove')
            ->with('/var/www/shopware/custom/plugins/Test');

        $pluginManagementService = new PluginManagementService(
            '/var/www/shopware',
            static::createStub(PluginZipDetector::class),
            static::createStub(ExtensionExtractor::class),
            static::createStub(PluginService::class),
            $fs,
            static::createStub(CacheClearer::class),
            new Client(['handler' => new MockHandler()]),
            static::createStub(EventDispatcherInterface::class)
        );

        $plugin = new PluginEntity();
        $plugin->setManagedByComposer(false);
        $plugin->setPath('custom/plugins/Test');
        $plugin->setName('Test');

        $pluginManagementService->deletePlugin($plugin, Context::createDefaultContext());
    }

    /**
     * @param list<Response> $responses
     */
    private function createClient(array $responses = []): Client
    {
        $mockHandler = new MockHandler($responses);

        return new Client(['handler' => $mockHandler]);
    }

    private function createPluginDownloadDataStruct(string $type): PluginDownloadDataStruct
    {
        $pluginDownloadData = new PluginDownloadDataStruct();
        $pluginDownloadData->assign([
            'location' => 'location',
            'type' => $type,
        ]);

        return $pluginDownloadData;
    }
}
