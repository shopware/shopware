<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Plugin;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\CacheClearer;
use Shopware\Core\Framework\App\Event\AppUploadedEvent;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Event\PluginUploadedEvent;
use Shopware\Core\Framework\Plugin\ExtensionExtractor;
use Shopware\Core\Framework\Plugin\PluginManagementService;
use Shopware\Core\Framework\Plugin\PluginService;
use Shopware\Core\Framework\Plugin\PluginZipDetector;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('framework')]
class PluginManagementServiceUploadTest extends TestCase
{
    #[DataProvider('uploadProvider')]
    public function testDispatchesUploadEventOnlyForSuccessfulPluginUploads(string $type, bool $fails, string $archive = 'SwagFashionTheme.zip', string $pluginName = 'SwagFashionTheme', ?string $pluginVersion = 'v1.0.0'): void
    {
        $context = Context::createDefaultContext();
        $file = $this->createUploadedFileMock($archive, 'example.zip');
        $detector = static::createStub(PluginZipDetector::class);
        $detector->method('detect')->willReturn($type);
        $extractor = $this->createMock(ExtensionExtractor::class);
        if ($fails) {
            $extractor->expects($this->once())->method('extract')->willThrowException(new \RuntimeException('Extraction failed'));
            $this->expectExceptionObject(new \RuntimeException('Extraction failed'));
        } else {
            $extractor->expects($this->once())->method('extract');
        }
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        if (!$fails) {
            $dispatcher->expects($this->once())->method('dispatch')->with(static::callback(static function (PluginUploadedEvent|AppUploadedEvent $event) use ($context, $pluginName, $pluginVersion, $type): bool {
                static::assertSame('example.zip', $event->filename);
                if ($type === PluginManagementService::PLUGIN) {
                    static::assertInstanceOf(PluginUploadedEvent::class, $event);
                    static::assertSame($pluginName, $event->pluginName);
                    static::assertSame($pluginVersion, $event->pluginVersion);
                } else {
                    static::assertInstanceOf(AppUploadedEvent::class, $event);
                    static::assertSame($pluginName, $event->appName);
                    static::assertSame($pluginVersion, $event->appVersion);
                }
                static::assertSame($context, $event->context);

                return true;
            }));
        } else {
            $dispatcher->expects($this->never())->method('dispatch');
        }
        $pluginService = $this->createMock(PluginService::class);
        $pluginService->expects($type === PluginManagementService::PLUGIN && !$fails ? $this->once() : $this->never())
            ->method('refreshPlugins');
        $service = new PluginManagementService(
            '',
            $detector,
            $extractor,
            $pluginService,
            new Filesystem(),
            static::createStub(CacheClearer::class),
            new Client(['handler' => new MockHandler()]),
            $dispatcher
        );

        $service->uploadPlugin($file, $context);
    }

    public function testInvalidComposerJsonFailsBeforeExtractionAndLogging(): void
    {
        $file = $this->createUploadedFileMock('UploadedPluginInvalidJson.zip', 'invalid.zip');
        $detector = static::createStub(PluginZipDetector::class);
        $detector->method('detect')->willReturn(PluginManagementService::PLUGIN);
        $extractor = $this->createMock(ExtensionExtractor::class);
        $extractor->expects($this->never())->method('extract');
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->never())->method('dispatch');
        $service = new PluginManagementService(
            '',
            $detector,
            $extractor,
            static::createStub(PluginService::class),
            static::createStub(Filesystem::class),
            static::createStub(CacheClearer::class),
            new Client(['handler' => new MockHandler()]),
            $dispatcher
        );
        $this->expectExceptionObject(new \JsonException('Syntax error', \JSON_ERROR_SYNTAX));

        $service->uploadPlugin($file, Context::createDefaultContext());
    }

    public static function uploadProvider(): \Generator
    {
        yield 'successful plugin upload' => [PluginManagementService::PLUGIN, false];
        yield 'plugin class differs from directory and uploaded filename' => [PluginManagementService::PLUGIN, false, 'UploadedPlugin.zip', 'ActualPlugin', '2.0.0'];
        yield 'plugin version is optional' => [PluginManagementService::PLUGIN, false, 'UploadedPluginWithoutVersion.zip', 'ActualPlugin', null];
        yield 'app upload logs manifest metadata instead of directory name' => [PluginManagementService::APP, false, 'UploadedApp.zip', 'SwagApp', '1.0.0'];
        yield 'failed app extraction is not logged' => [PluginManagementService::APP, true, 'UploadedApp.zip', 'SwagApp', '1.0.0'];
        yield 'failed plugin extraction is not logged' => [PluginManagementService::PLUGIN, true];
    }

    private function createUploadedFileMock(string $archive, string $filename): UploadedFile
    {
        $file = $this->createMock(UploadedFile::class);
        $file->method('getClientOriginalName')->willReturn($filename);
        $file->expects($this->once())->method('move')->willReturnCallback(static function (string $directory, string $name) use ($archive): File {
            // Remove the temporary file created by uploadPlugin; read the committed ZIP instead.
            (new Filesystem())->remove($directory . '/' . $name);

            return new File(__DIR__ . '/_fixtures/archives/' . $archive);
        });

        return $file;
    }
}
