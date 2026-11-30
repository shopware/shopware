<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Mcp\Theme;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\CacheClearer;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\AppStorage;
use Shopware\Core\Framework\App\Source\SourceResolver;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\PluginManagementService;
use Shopware\Core\Framework\Store\Services\AbstractExtensionLifecycle;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Mcp\Theme\ThemeAppDraft;
use Shopware\Storefront\Mcp\Theme\ThemeAppPublisher;
use Shopware\Storefront\Theme\ThemeService;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ThemeAppPublisher::class)]
class ThemeAppPublisherTest extends TestCase
{
    public function testUploadThatAlsoInstallsOnlyNeedsActivation(): void
    {
        $channel = Uuid::randomHex();
        $themeId = Uuid::randomHex();
        $app = new AppEntity();
        $app->setActive(false);
        $context = Context::createDefaultContext();
        $draft = new ThemeAppDraft('Autumn', '.hero { display: grid; }', []);

        $uploads = $this->createMock(PluginManagementService::class);
        $uploads->expects($this->once())->method('uploadPlugin')->willReturnCallback(static function (UploadedFile $file) use ($draft): void {
            $archive = new \ZipArchive();
            static::assertTrue($archive->open($file->getPathname()));
            static::assertSame($draft->stylesheet, $archive->getFromName($draft->technicalName() . '/Resources/app/storefront/src/scss/base.scss'));
            $archive->close();
        });
        $apps = static::createStub(AppStorage::class);
        $apps->method('findByName')->willReturn(null, $app);
        $extensions = $this->createMock(AbstractExtensionLifecycle::class);
        $extensions->expects($this->never())->method('install');
        $extensions->expects($this->once())->method('activate')->with('app', $draft->technicalName(), $context);

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn($themeId, false, $themeId, 1, $themeId, 1);
        $config = static::createStub(SystemConfigService::class);
        $config->method('getString')->willReturn('', $themeId, Uuid::randomHex());
        $themes = $this->createMock(ThemeService::class);
        $themes->expects($this->once())->method('assignTheme')->with($themeId, $channel, $context)->willReturn(true);

        $publisher = new ThemeAppPublisher(
            $uploads,
            $extensions,
            $apps,
            static::createStub(SourceResolver::class),
            $themes,
            $config,
            $connection,
            new LockFactory(new InMemoryStore()),
            static::createStub(CacheClearer::class),
            'prod',
            new Environment(new ArrayLoader()),
        );

        static::assertSame('published', $publisher->publish($draft, $channel, $context)['status']);
        static::assertSame('otherThemeSelected', $publisher->status($draft->technicalName(), $channel)['status']);
    }
}
