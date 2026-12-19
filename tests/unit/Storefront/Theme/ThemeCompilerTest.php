<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Theme;

use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\Adapter\Filesystem\Plugin\CopyBatchInput;
use Shopware\Core\Framework\Adapter\Filesystem\Plugin\CopyBatchInputFactory;
use Shopware\Core\Framework\App\AppAssetFileFilter;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\Plugin\KernelPluginLoader\KernelPluginLoader;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Util\Filesystem as ThemeFilesystem;
use Shopware\Core\Kernel;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\App\StaticSourceResolver;
use Shopware\Core\Test\Stub\Framework\Util\StaticFilesystem;
use Shopware\Core\Test\TestDefaults;
use Shopware\Storefront\Event\ThemeCompilerConcatenatedStylesEvent;
use Shopware\Storefront\Theme\Event\ThemeCompilerEnrichScssVariablesEvent;
use Shopware\Storefront\Theme\Exception\ThemeCompileException;
use Shopware\Storefront\Theme\MD5ThemePathBuilder;
use Shopware\Storefront\Theme\ScssPhpCompiler;
use Shopware\Storefront\Theme\StorefrontPluginConfiguration\File;
use Shopware\Storefront\Theme\StorefrontPluginConfiguration\FileCollection;
use Shopware\Storefront\Theme\StorefrontPluginConfiguration\StorefrontPluginConfiguration;
use Shopware\Storefront\Theme\StorefrontPluginConfiguration\StorefrontPluginConfigurationCollection;
use Shopware\Storefront\Theme\StorefrontPluginConfiguration\StorefrontPluginConfigurationFactory;
use Shopware\Storefront\Theme\ThemeCompiler;
use Shopware\Storefront\Theme\ThemeFileResolver;
use Shopware\Storefront\Theme\ThemeFilesystemResolver;
use Shopware\Storefront\Theme\ThemeScssVariablesDumper;
use Shopware\Tests\Integration\Storefront\Theme\fixtures\MockThemeCompilerConcatenatedSubscriber;
use Shopware\Tests\Integration\Storefront\Theme\fixtures\MockThemeVariablesSubscriber;
use Shopware\Tests\Unit\Storefront\Theme\fixtures\ThemeAndPlugin\AsyncPlugin\AsyncPlugin;
use Shopware\Tests\Unit\Storefront\Theme\fixtures\ThemeAndPlugin\NotFoundPlugin\NotFoundPlugin;
use Shopware\Tests\Unit\Storefront\Theme\fixtures\ThemeAndPlugin\TestTheme\TestTheme;
use Symfony\Component\Asset\UrlPackage;
use Symfony\Component\Asset\VersionStrategy\EmptyVersionStrategy;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ThemeCompiler::class)]
class ThemeCompilerTest extends TestCase
{
    use EnvTestBehaviour;

    private string $mockSalesChannelId;

    /**
     * @var ThemeFileResolver&Stub
     */
    private ThemeFileResolver $themeFileResolver;

    private Filesystem $filesystem;

    private Filesystem $tempFilesystem;

    /**
     * @var EventDispatcher&Stub
     */
    private EventDispatcher $eventDispatcher;

    /**
     * @var CacheInvalidator&Stub
     */
    private CacheInvalidator $cacheInvalidator;

    /**
     * @var LoggerInterface&Stub
     */
    private LoggerInterface $logger;

    /**
     * @var ScssPhpCompiler&Stub
     */
    private ScssPhpCompiler $scssPhpCompiler;

    private MD5ThemePathBuilder $pathBuilder;

    private ThemeFilesystemResolver&Stub $themeFilesystemResolver;

    /**
     * @var CopyBatchInputFactory&Stub
     */
    private CopyBatchInputFactory $copyBatchInputFactory;

    protected function setUp(): void
    {
        $this->themeFileResolver = static::createStub(ThemeFileResolver::class);
        $this->eventDispatcher = static::createStub(EventDispatcher::class);
        $this->cacheInvalidator = static::createStub(CacheInvalidator::class);
        $this->logger = static::createStub(LoggerInterface::class);
        $this->scssPhpCompiler = static::createStub(ScssPhpCompiler::class);
        $this->pathBuilder = new MD5ThemePathBuilder();
        $this->copyBatchInputFactory = static::createStub(CopyBatchInputFactory::class);
        $this->themeFilesystemResolver = static::createStub(ThemeFilesystemResolver::class);

        $this->filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $this->tempFilesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $this->mockSalesChannelId = '98432def39fc4624b33213a56b8c944d';
    }

    public function testThemeCompileExceptionIsThrownWhenFilesAreNotResolved(): void
    {
        $this->themeFileResolver->method('resolveStyleFiles')->willThrowException(new \InvalidArgumentException());
        $compiler = $this->getThemeCompiler();

        $config = new StorefrontPluginConfiguration('test');
        $config->setName('faultyTheme');

        $this->expectExceptionObject(new ThemeCompileException('faultyTheme'));
        $compiler->compileTheme(
            TestDefaults::SALES_CHANNEL,
            'test',
            $config,
            new StorefrontPluginConfigurationCollection(),
            true,
            Context::createDefaultContext()
        );
    }

    public function testThemeCompileExceptionIsThrownWhenConcatenateFails(): void
    {
        $this->themeFileResolver->method('resolveFiles')->willReturn(
            [ThemeFileResolver::STYLE_FILES => FileCollection::createFromArray(['foo'])]
        );

        $this->eventDispatcher->method('dispatch')->willThrowException(new \Exception());

        $compiler = $this->getThemeCompiler();

        $config = new StorefrontPluginConfiguration('test');
        $config->setName('faultyTheme');

        $this->expectExceptionObject(new ThemeCompileException('faultyTheme'));
        $compiler->compileTheme(
            TestDefaults::SALES_CHANNEL,
            'test',
            $config,
            new StorefrontPluginConfigurationCollection(),
            true,
            Context::createDefaultContext()
        );
    }

    public function testThemeCompileExceptionIsThrownWhenCollectCompiledFilesFails(): void
    {
        $this->themeFileResolver->method('resolveFiles')->willReturn(
            [ThemeFileResolver::STYLE_FILES => FileCollection::createFromArray(['foo'])]
        );

        $this->copyBatchInputFactory->method('fromDirectory')->willThrowException(new \Exception());

        $compiler = $this->getThemeCompiler();

        $config = new StorefrontPluginConfiguration('test');
        $config->setName('faultyTheme');
        $config->setAssetPaths(['bla']);

        $this->expectExceptionObject(new ThemeCompileException('faultyTheme'));
        $compiler->compileTheme(
            TestDefaults::SALES_CHANNEL,
            'test',
            $config,
            new StorefrontPluginConfigurationCollection(),
            true,
            Context::createDefaultContext()
        );
    }

    public function testCompilePassesScssVariablesToCompiler(): void
    {
        $themeConfig = new StorefrontPluginConfiguration('test');
        $themeConfig->setThemeConfig([
            'fields' => [
                'sw-color-brand-primary' => [
                    'type' => 'color',
                    'value' => '#008490',
                ],
            ],
        ]);

        $scssCompiler = $this->createMock(ScssPhpCompiler::class);
        $scssCompiler->expects($this->once())
            ->method('compileString')
            ->with(
                static::anything(),
                static::logicalAnd(
                    static::stringContains('$theme-id: themeId;'),
                    static::stringContains('$sw-color-brand-primary: #008490;'),
                )
            )
            ->willReturn('');

        $this->compileTestTheme($this->getThemeCompiler(scssPhpCompiler: $scssCompiler), $themeConfig);
    }

    public function testCompileDoesNotWriteScssVariablesFilesWithoutDebug(): void
    {
        $this->compileTestTheme($this->getThemeCompiler(debug: false));

        static::assertFalse($this->tempFilesystem->fileExists('theme-variables.scss'));
        static::assertFalse($this->tempFilesystem->fileExists('theme-variables/themeId.scss'));
    }

    public function testCompileWritesScssVariablesFilesInDebugMode(): void
    {
        $this->compileTestTheme($this->getThemeCompiler(debug: true));

        static::assertStringContainsString('$theme-id: themeId;', $this->tempFilesystem->read('theme-variables/themeId.scss'));
        static::assertStringContainsString('$theme-id: themeId;', $this->tempFilesystem->read('theme-variables.scss'));
    }

    /**
     * @deprecated tag:v6.8.0 - remove, only debug mode writes the files
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testCompileWritesScssVariablesFilesWithoutDebugBeforeV68(): void
    {
        $this->compileTestTheme($this->getThemeCompiler(debug: false));

        static::assertStringContainsString('$theme-id: themeId;', $this->tempFilesystem->read('theme-variables/themeId.scss'));
        static::assertStringContainsString('$theme-id: themeId;', $this->tempFilesystem->read('theme-variables.scss'));
    }

    public function testFailedScssVariablesWriteIsLoggedAndDoesNotFailTheCompilation(): void
    {
        $this->tempFilesystem = new Filesystem(new class extends InMemoryFilesystemAdapter {
            public function write(string $path, string $contents, Config $config): void
            {
                throw UnableToWriteFile::atLocation($path, 'read-only');
            }
        });
        $this->scssPhpCompiler->method('compileString')->willReturn('body{}');

        $log = new TestHandler();
        $this->compileTestTheme($this->getThemeCompiler(logger: new Logger('theme', [$log]), debug: true));

        static::assertTrue($log->hasWarningThatContains('Could not write the theme SCSS variables file'));
        static::assertSame('body{}', $this->filesystem->read('theme/' . $this->pathBuilder->assemblePath(TestDefaults::SALES_CHANNEL, 'themeId') . '/css/all.css'));
    }

    public function testScssVariablesEventAddsNewVariablesToArray(): void
    {
        $subscriber = new MockThemeVariablesSubscriber(static::createStub(SystemConfigService::class));

        $variables = [
            'sw-color-brand-primary' => '#008490',
            'sw-color-brand-secondary' => '#526e7f',
            'sw-border-color' => '#bcc1c7',
        ];

        $event = new ThemeCompilerEnrichScssVariablesEvent($variables, $this->mockSalesChannelId, Context::createDefaultContext());
        $subscriber->onAddVariables($event);

        $actual = $event->getVariables();

        $expected = [
            'sw-color-brand-primary' => '#008490',
            'sw-color-brand-secondary' => '#526e7f',
            'sw-border-color' => '#bcc1c7',
            'mock-variable-black' => '#000000',
            'mock-variable-special' => '\'Special value with quotes\'',
        ];

        static::assertSame($expected, $actual);
    }

    public function testConcatenatedStylesEventPassThru(): void
    {
        $subscriber = new MockThemeCompilerConcatenatedSubscriber();

        $styles = 'body {}';

        $event = new ThemeCompilerConcatenatedStylesEvent($styles, $this->mockSalesChannelId);
        $subscriber->onGetConcatenatedStyles($event);
        $actual = $event->getConcatenatedStyles();

        $expected = $styles . MockThemeCompilerConcatenatedSubscriber::STYLES_CONCAT;

        static::assertSame($expected, $actual);
    }

    public function testCompileWithoutAssets(): void
    {
        $this->filesystem->write('theme/test/logo.png', 'existing logo');
        $this->themeFileResolver->method('resolveFiles')->willReturn([
            ThemeFileResolver::SCRIPT_FILES => new FileCollection(),
            ThemeFileResolver::STYLE_FILES => new FileCollection(),
        ]);

        $compiler = $this->getThemeCompiler();

        $config = new StorefrontPluginConfiguration('test');
        $config->setAssetPaths(['bla']);

        $pathBuilder = new MD5ThemePathBuilder();
        static::assertSame('9a11a759d278b4a55cb5e2c3414733c1', $pathBuilder->assemblePath(TestDefaults::SALES_CHANNEL, 'test'));

        try {
            $pathBuilder->getDecorated();
        } catch (\Throwable $e) {
            static::assertInstanceOf(DecorationPatternException::class, $e);
        }

        $compiler->compileTheme(
            TestDefaults::SALES_CHANNEL,
            'test',
            $config,
            new StorefrontPluginConfigurationCollection(),
            false,
            Context::createDefaultContext()
        );

        static::assertTrue($this->filesystem->has('theme/9a11a759d278b4a55cb5e2c3414733c1'));
        static::assertSame('existing logo', $this->filesystem->read('theme/test/logo.png'));
    }

    public function testFailedAssetCopyPreservesPreviousAssets(): void
    {
        $adapter = new class extends InMemoryFilesystemAdapter {
            public function writeStream(string $path, $contents, Config $config): void
            {
                throw UnableToWriteFile::atLocation($path);
            }
        };
        $this->filesystem = new Filesystem($adapter);
        $this->filesystem->write('theme/test/logo.png', 'old logo');
        $this->filesystem->write('theme/test/obsolete.png', 'old asset');
        $this->tempFilesystem->write('logo.png', 'new logo');
        $this->themeFileResolver->method('resolveFiles')->willReturn([
            ThemeFileResolver::SCRIPT_FILES => new FileCollection(),
            ThemeFileResolver::STYLE_FILES => new FileCollection(),
        ]);
        $this->themeFilesystemResolver->method('getFilesystemForStorefrontConfig')
            ->willReturn(new StaticFilesystem(['Resources/assets' => 'directory']));
        $stream = $this->tempFilesystem->readStream('logo.png');
        $this->copyBatchInputFactory->method('fromDirectory')->willReturn([
            new CopyBatchInput($stream, ['theme/test/logo.png']),
        ]);
        $config = new StorefrontPluginConfiguration('test');
        $config->setAssetPaths(['assets']);

        try {
            $this->getThemeCompiler()->compileTheme(
                TestDefaults::SALES_CHANNEL,
                'test',
                $config,
                new StorefrontPluginConfigurationCollection(),
                true,
                Context::createDefaultContext()
            );
            static::fail('The failed upload must not report a successful compile.');
        } catch (UnableToWriteFile) {
            static::assertSame('old logo', $this->filesystem->read('theme/test/logo.png'));
            static::assertSame('old asset', $this->filesystem->read('theme/test/obsolete.png'));
        } finally {
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    #[DataProvider('appAssetPublicationProvider')]
    public function testAppThemePublicationFiltersBothCopyPaths(bool $isApp, bool $withAssets, bool $withScripts, bool $nameCollides): void
    {
        $source = __DIR__ . '/../../Core/Framework/Plugin/Util/_fixtures/AppWithExecutableFiles';
        $bundle = static::createStub(BundleInterface::class);
        $bundle->method('getPath')->willReturn($source);
        $kernel = static::createStub(Kernel::class);
        $kernel->method('getBundles')->willReturn($isApp && !$nameCollides ? [] : ['AssetDemo' => $bundle]);
        $kernel->method('getBundle')->willReturn($bundle);
        $resolver = new ThemeFilesystemResolver(new StaticSourceResolver([
            'AssetDemo' => new ThemeFilesystem($source),
            'ParentTheme' => new ThemeFilesystem($source),
        ]), $kernel);

        $app = new StorefrontPluginConfiguration('AssetDemo');
        $app->setIsApp($isApp);
        $app->setAssetPaths(['assets']);
        if ($withScripts) {
            $app->getScriptFiles()->add(new File('asset-demo.js'));
        }
        $parent = new StorefrontPluginConfiguration('ParentTheme');
        $parent->setAssetPaths(['@AssetDemo']);
        $configurations = new StorefrontPluginConfigurationCollection([$app, $parent]);
        $this->filesystem->write('theme/test/assets/app_code.php', 'previously published');

        $log = new TestHandler();
        $this->getThemeCompiler(new CopyBatchInputFactory(), $resolver, new Logger('theme-assets', [$log]))->compileTheme(
            TestDefaults::SALES_CHANNEL,
            'test',
            $parent,
            $configurations,
            $withAssets,
            Context::createDefaultContext(),
        );

        $scriptPath = 'theme/' . $this->pathBuilder->assemblePath(TestDefaults::SALES_CHANNEL, 'test') . '/js/asset-demo/';
        static::assertSame($withScripts, $this->filesystem->fileExists($scriptPath . 'asset-demo.js'));
        foreach (['app_code.php', 'image.PHP.jpg', 'web.config'] as $file) {
            static::assertSame($withScripts && !$isApp, $this->filesystem->fileExists($scriptPath . $file), $file);
        }
        if ($withAssets) {
            static::assertTrue($this->filesystem->fileExists('theme/test/assets/logo.svg'));
            static::assertSame(!$isApp, $this->filesystem->fileExists('theme/test/assets/app_code.php'));
            static::assertSame(!$isApp, $this->filesystem->fileExists('theme/test/assets/web.config'));
        }
        static::assertSame($isApp, $log->hasWarningRecords());
    }

    /**
     * @return iterable<string, array{bool, bool, bool, bool}>
     */
    public static function appAssetPublicationProvider(): iterable
    {
        yield 'app assets and scripts including inherited assets' => [true, true, true, false];
        yield 'app scripts when asset copying is disabled' => [true, false, true, false];
        yield 'inherited app assets without scripts' => [true, true, false, false];
        yield 'trusted bundle assets and scripts' => [false, true, true, false];
        yield 'trusted bundle scripts when asset copying is disabled' => [false, false, true, false];
        yield 'an app sharing a trusted bundle name remains filtered' => [true, true, true, true];
    }

    public function testLegacyThemeDumpUsesCurrentAppProvenance(): void
    {
        $source = __DIR__ . '/../../Core/Framework/Plugin/Util/_fixtures/AppWithExecutableFiles';
        $bundle = static::createStub(BundleInterface::class);
        $bundle->method('getPath')->willReturn(__DIR__);
        $kernel = static::createStub(Kernel::class);
        $kernel->method('getBundles')->willReturn(['AssetDemo' => $bundle]);
        $kernel->method('getBundle')->willReturn($bundle);
        $resolver = new ThemeFilesystemResolver(new StaticSourceResolver([
            'AssetDemo' => new ThemeFilesystem($source),
        ]), $kernel);
        $currentApp = new StorefrontPluginConfiguration('AssetDemo');
        $currentApp->setIsApp(true);
        // Older dumps have no app marker, and may carry absolute asset paths.
        $legacyDump = new StorefrontPluginConfiguration('AssetDemo');
        $legacyDump->setAssetPaths([$source . '/Resources/assets']);

        $this->getThemeCompiler(new CopyBatchInputFactory(), $resolver)->compileTheme(
            TestDefaults::SALES_CHANNEL,
            'test',
            $legacyDump,
            new StorefrontPluginConfigurationCollection([$currentApp]),
            true,
            Context::createDefaultContext(),
        );

        static::assertTrue($this->filesystem->fileExists('theme/test/assets/logo.svg'));
        static::assertFalse($this->filesystem->fileExists('theme/test/assets/app_code.php'));
        static::assertFalse($this->filesystem->fileExists('theme/test/assets/web.config'));
    }

    #[DataProvider('assetPathOutsideTheAppProvider')]
    public function testAppAssetPathsOutsideTheAppAreSkipped(string $assetPath, bool $isApp): void
    {
        $root = __DIR__ . '/fixtures/AppAssetEscape';

        $bundle = static::createStub(BundleInterface::class);
        $bundle->method('getPath')->willReturn($root . '/app');
        $kernel = static::createStub(Kernel::class);
        $kernel->method('getBundles')->willReturn($isApp ? [] : ['EscapeDemo' => $bundle]);
        $kernel->method('getBundle')->willReturn($bundle);
        $resolver = new ThemeFilesystemResolver(new StaticSourceResolver([
            'EscapeDemo' => new ThemeFilesystem($root . '/app'),
        ]), $kernel);

        $theme = new StorefrontPluginConfiguration('EscapeDemo');
        $theme->setIsApp($isApp);
        $theme->setAssetPaths(['assets', str_replace('%root%', $root, $assetPath)]);

        $log = new TestHandler();
        $this->getThemeCompiler(new CopyBatchInputFactory(), $resolver, new Logger('theme-assets', [$log]))->compileTheme(
            TestDefaults::SALES_CHANNEL,
            'test',
            $theme,
            new StorefrontPluginConfigurationCollection([$theme]),
            true,
            Context::createDefaultContext(),
        );

        static::assertTrue($this->filesystem->fileExists('theme/test/assets/logo.svg'));
        static::assertSame(!$isApp, $this->filesystem->fileExists('theme/test/outside/secret.svg'));
        static::assertSame($isApp, $log->hasWarningThatContains('Skipped app theme asset directory outside the app.'));
    }

    /**
     * @param list<string> $allowedExtensions
     */
    #[DataProvider('appAssetAllowedExtensionsProvider')]
    public function testAppThemeAssetsFollowTheExtensionsAllowedByTheShop(array $allowedExtensions, bool $htmlPublished): void
    {
        $kernel = static::createStub(Kernel::class);
        $kernel->method('getBundles')->willReturn([]);
        $resolver = new ThemeFilesystemResolver(new StaticSourceResolver([
            'ExtensionDemo' => new ThemeFilesystem(__DIR__ . '/fixtures/AppAssetExtensions/app'),
        ]), $kernel);

        $theme = new StorefrontPluginConfiguration('ExtensionDemo');
        $theme->setIsApp(true);
        $theme->setAssetPaths(['assets']);

        $this->getThemeCompiler(
            new CopyBatchInputFactory(),
            $resolver,
            appAssetFileFilter: new AppAssetFileFilter($allowedExtensions),
        )->compileTheme(
            TestDefaults::SALES_CHANNEL,
            'test',
            $theme,
            new StorefrontPluginConfigurationCollection([$theme]),
            true,
            Context::createDefaultContext(),
        );

        static::assertTrue($this->filesystem->fileExists('theme/test/assets/logo.svg'));
        static::assertSame($htmlPublished, $this->filesystem->fileExists('theme/test/assets/viewer.html'));
        static::assertFalse($this->filesystem->fileExists('theme/test/assets/viewer.php.html'));
    }

    /**
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function appAssetAllowedExtensionsProvider(): iterable
    {
        yield 'html is not allowed by default' => [['svg'], false];
        yield 'html allowed by the shop' => [['svg', 'html'], true];
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function assetPathOutsideTheAppProvider(): iterable
    {
        yield 'absolute app path' => ['%root%/outside', true];
        yield 'absolute app path traversing out of the app' => ['%root%/app/Resources/../../outside', true];
        yield 'relative app path traversing out of the app' => ['../../outside', true];
        yield 'absolute bundle path' => ['%root%/outside', false];
        yield 'relative bundle path traversing out of the bundle' => ['../../outside', false];
    }

    public function testThemeAssetsSurviveDelayedDeletes(): void
    {
        $adapter = new DelayedThemeAssetDeleteAdapter();
        $this->filesystem = new Filesystem($adapter);
        $this->filesystem->write('theme/test/images/logo.png', 'old logo');
        $this->filesystem->write('theme/test/fonts/obsolete.woff', 'obsolete font');
        $this->filesystem->write('theme/other/images/logo.png', 'other theme');
        $this->tempFilesystem->write('logo.png', 'new logo');

        $config = new StorefrontPluginConfiguration('test');
        $config->setAssetPaths(['assets']);
        $this->themeFilesystemResolver->method('getFilesystemForStorefrontConfig')
            ->willReturn(new StaticFilesystem(['Resources/assets' => 'directory']));
        $this->themeFileResolver->method('resolveFiles')->willReturn([
            ThemeFileResolver::SCRIPT_FILES => new FileCollection(),
            ThemeFileResolver::STYLE_FILES => new FileCollection(),
        ]);
        $this->copyBatchInputFactory->method('fromDirectory')->willReturn([
            new CopyBatchInput($this->tempFilesystem->readStream('logo.png'), ['theme/test/images/logo.png']),
        ]);

        $this->getThemeCompiler()->compileTheme(
            TestDefaults::SALES_CHANNEL,
            'test',
            $config,
            new StorefrontPluginConfigurationCollection(),
            true,
            Context::createDefaultContext()
        );
        $adapter->completeDeletes();

        static::assertTrue($this->filesystem->fileExists('theme/test/images/logo.png'));
        static::assertSame('new logo', $this->filesystem->read('theme/test/images/logo.png'));
        static::assertFalse($this->filesystem->fileExists('theme/test/fonts/obsolete.woff'));
        static::assertSame('other theme', $this->filesystem->read('theme/other/images/logo.png'));
    }

    public function testAssetPathWillBeAbsoluteConverted(): void
    {
        $config = new StorefrontPluginConfiguration('test');
        $config->setAssetPaths(['assets']);

        $fs = new StaticFilesystem(['Resources/assets' => 'directory']);

        $themeFilesystemResolver = $this->createMock(ThemeFilesystemResolver::class);
        $themeFilesystemResolver->expects($this->once())
            ->method('getFilesystemForStorefrontConfig')
            ->with($config)
            ->willReturn($fs);

        $this->themeFileResolver->method('resolveFiles')->willReturn([
            ThemeFileResolver::SCRIPT_FILES => new FileCollection(),
            ThemeFileResolver::STYLE_FILES => new FileCollection(),
        ]);

        $this->filesystem->createDirectory('temp');
        $this->filesystem->write('temp/test.png', '');
        $png = $this->filesystem->readStream('temp/test.png');

        $this->copyBatchInputFactory->method('fromDirectory')->willReturn(
            [
                new CopyBatchInput($png, ['theme/9a11a759d278b4a55cb5e2c3414733c1/assets/test.png']),
            ]
        );

        $compiler = $this->getThemeCompiler(themeFilesystemResolver: $themeFilesystemResolver);

        $pathBuilder = new MD5ThemePathBuilder();
        static::assertSame('9a11a759d278b4a55cb5e2c3414733c1', $pathBuilder->assemblePath(TestDefaults::SALES_CHANNEL, 'test'));

        try {
            $pathBuilder->getDecorated();
        } catch (\Throwable $e) {
            static::assertInstanceOf(DecorationPatternException::class, $e);
        }

        $compiler->compileTheme(
            TestDefaults::SALES_CHANNEL,
            'test',
            $config,
            new StorefrontPluginConfigurationCollection(),
            true,
            Context::createDefaultContext()
        );

        static::assertTrue($this->filesystem->fileExists('theme/9a11a759d278b4a55cb5e2c3414733c1/assets/test.png'));
    }

    public function testExistingFilesAreNotDeletedOnCompileError(): void
    {
        $this->themeFileResolver->method('resolveFiles')->willReturn(
            [
                ThemeFileResolver::SCRIPT_FILES => new FileCollection(),
                ThemeFileResolver::STYLE_FILES => new FileCollection()]
        );

        $this->filesystem->createDirectory('theme/9a11a759d278b4a55cb5e2c3414733c1');
        $this->filesystem->write('theme/9a11a759d278b4a55cb5e2c3414733c1/all.js', '');

        $scssPhpCompiler = $this->createMock(ScssPhpCompiler::class);
        $scssPhpCompiler->expects($this->once())->method('compileString')->willThrowException(new \Exception());

        $compiler = $this->getThemeCompiler(scssPhpCompiler: $scssPhpCompiler);

        $config = new StorefrontPluginConfiguration('test');
        $config->setAssetPaths(['assets']);

        $pathBuilder = new MD5ThemePathBuilder();
        static::assertSame('9a11a759d278b4a55cb5e2c3414733c1', $pathBuilder->assemblePath(TestDefaults::SALES_CHANNEL, 'test'));

        $wasThrown = false;

        try {
            $compiler->compileTheme(
                TestDefaults::SALES_CHANNEL,
                'test',
                $config,
                new StorefrontPluginConfigurationCollection(),
                true,
                Context::createDefaultContext()
            );
        } catch (ThemeCompileException) {
            $wasThrown = true;
        }

        static::assertTrue($wasThrown);
        static::assertTrue($this->filesystem->fileExists('theme/9a11a759d278b4a55cb5e2c3414733c1/all.js'));
    }

    public function testNewFilesAreDeletedOnCompileError(): void
    {
        $this->themeFileResolver->method('resolveFiles')->willReturn(
            [
                ThemeFileResolver::SCRIPT_FILES => new FileCollection(),
                ThemeFileResolver::STYLE_FILES => new FileCollection()]
        );

        $this->filesystem->createDirectory('theme/current');
        $this->filesystem->write('theme/current/all.js', '');

        $copyBatchInputFactory = $this->createMock(CopyBatchInputFactory::class);
        $copyBatchInputFactory->expects($this->never())
            ->method('fromDirectory');

        $scssPhpCompiler = $this->createMock(ScssPhpCompiler::class);
        $scssPhpCompiler->expects($this->once())->method('compileString')->willThrowException(new \Exception());

        $this->pathBuilder = $this->createMock(MD5ThemePathBuilder::class);
        $this->pathBuilder->method('assemblePath')->willReturn('current');
        $this->pathBuilder->method('generateNewPath')->willReturn('new');
        $this->pathBuilder->expects($this->never())->method('saveSeed');

        $compiler = $this->getThemeCompiler(
            copyBatchInputFactory: $copyBatchInputFactory,
            scssPhpCompiler: $scssPhpCompiler,
        );

        $config = new StorefrontPluginConfiguration('test');
        $config->setAssetPaths(['assets']);

        $wasThrown = false;

        try {
            $compiler->compileTheme(
                TestDefaults::SALES_CHANNEL,
                'test',
                $config,
                new StorefrontPluginConfigurationCollection(),
                true,
                Context::createDefaultContext()
            );
        } catch (ThemeCompileException) {
            $wasThrown = true;
        }

        static::assertTrue($wasThrown);
        static::assertTrue($this->filesystem->fileExists('theme/current/all.js'));
        static::assertFalse($this->filesystem->fileExists('theme/new/all.js'));
    }

    public function testOldThemeFilesAreDeletedDelayedOnThemeCompileSuccess(): void
    {
        $this->themeFileResolver->method('resolveFiles')->willReturn(
            [
                ThemeFileResolver::SCRIPT_FILES => new FileCollection(),
                ThemeFileResolver::STYLE_FILES => new FileCollection()]
        );

        $this->filesystem->createDirectory('theme/current');
        $this->filesystem->write('theme/current/all.js', '');

        $scssPhpCompiler = $this->createMock(ScssPhpCompiler::class);
        $scssPhpCompiler->expects($this->once())->method('compileString')->willReturn('');

        $this->pathBuilder = $this->createMock(MD5ThemePathBuilder::class);
        $this->pathBuilder->method('assemblePath')->willReturn('current');
        $this->pathBuilder->expects($this->once())
            ->method('generateNewPath')
            ->with(
                TestDefaults::SALES_CHANNEL,
                'test'
            )
            ->willReturn('new');
        $this->pathBuilder->expects($this->once())
            ->method('saveSeed')
            ->with(TestDefaults::SALES_CHANNEL, 'test');

        $compiler = $this->getThemeCompiler(scssPhpCompiler: $scssPhpCompiler);

        $config = new StorefrontPluginConfiguration('test');
        $config->setAssetPaths(['assets']);

        $compiler->compileTheme(
            TestDefaults::SALES_CHANNEL,
            'test',
            $config,
            new StorefrontPluginConfigurationCollection(),
            true,
            Context::createDefaultContext()
        );

        static::assertTrue($this->filesystem->fileExists('theme/current/all.js'));
    }

    public function testCopyScriptFilesToTheme(): void
    {
        $this->themeFileResolver->method('resolveFiles')->willReturn(
            [
                ThemeFileResolver::SCRIPT_FILES => new FileCollection(),
                ThemeFileResolver::STYLE_FILES => new FileCollection()]
        );

        $distLocation = __DIR__ . '/fixtures/ThemeAndPlugin/TestTheme/Resources/app/storefront/dist/storefront/js/test-theme';
        $this->filesystem->createDirectory($distLocation);
        $this->filesystem->write($distLocation . '/test-theme.js', '');

        $scssPhpCompiler = $this->createMock(ScssPhpCompiler::class);
        $scssPhpCompiler->expects($this->once())->method('compileString')->willReturn('');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $this->setEnvVars([
            'V6_6_0_0' => 1,
        ]);

        $projectDir = __DIR__ . '/fixtures';
        $themeFilesystemResolver = $this->createMock(ThemeFilesystemResolver::class);
        $compiler = $this->getThemeCompiler(
            themeFilesystemResolver: $themeFilesystemResolver,
            logger: $logger,
            scssPhpCompiler: $scssPhpCompiler,
        );

        $filesystems = [
            'AsyncPlugin' => new ThemeFilesystem(__DIR__ . '/fixtures/ThemeAndPlugin/AsyncPlugin'),
            'TestTheme' => new ThemeFilesystem(__DIR__ . '/fixtures/ThemeAndPlugin/TestTheme'),
            'NotFoundPlugin' => new ThemeFilesystem(__DIR__ . '/fixtures/ThemeAndPlugin/NotFoundPlugin'),
        ];

        $sourceResolver = new StaticSourceResolver($filesystems);

        $themeFilesystemResolver->expects($this->exactly(\count($filesystems)))
            ->method('getFilesystemForStorefrontConfig')
            ->willReturnCallback(static fn (StorefrontPluginConfiguration $config): ThemeFilesystem => $filesystems[$config->getTechnicalName()]);

        $configurationFactory = new StorefrontPluginConfigurationFactory(
            static::createStub(KernelPluginLoader::class),
            $sourceResolver,
            new SymfonyFilesystem(),
        );

        $themePluginBundle = new TestTheme();
        $asyncPluginBundle = new AsyncPlugin(true, $projectDir . 'fixtures/ThemeAndPlugin/AsyncPlugin');
        $notFoundPluginBundle = new NotFoundPlugin(
            true,
            $projectDir . 'fixtures/ThemeAndPlugin/NotFoundPlugin'
        );
        $testTheme = $configurationFactory->createFromBundle($themePluginBundle);
        $asyncPlugin = $configurationFactory->createFromBundle($asyncPluginBundle);
        $appWithoutJs = $configurationFactory->createFromApp('ThemeAppWithoutJs', 'ThemeAppWithoutJs');

        $notFoundPlugin = $configurationFactory->createFromBundle($notFoundPluginBundle);
        $scripts = new FileCollection();
        $scripts = $scripts::createFromArray([
            'Resources/app/storefront/src/plugins/lorem-ipsum/plugin.js',
        ]);
        $notFoundPlugin->setScriptFiles($scripts);

        $configCollection = new StorefrontPluginConfigurationCollection();
        $configCollection->add($testTheme);
        $configCollection->add($asyncPlugin);
        $configCollection->add($notFoundPlugin);
        $configCollection->add($appWithoutJs);

        $compiler->compileTheme(
            TestDefaults::SALES_CHANNEL,
            'TestTheme',
            $testTheme,
            $configCollection,
            true,
            Context::createDefaultContext()
        );

        $themeBasePath = '/theme/2fb1d60e66e241fe65bcedc271cc2174';
        $asyncMainJsInTheme = $themeBasePath . '/js/async-plugin/async-plugin.js';
        $asyncAnotherJsFileInTheme = $themeBasePath . '/js/async-plugin/custom_plugins_AsyncPlugin_src_Resources_app_storefront_src_plugins_lorem-ipsum_plugin_js.js';
        $themeMainJsInTheme = $themeBasePath . '/js/test-theme/test-theme.js';

        static::assertTrue($this->filesystem->directoryExists($distLocation));
        static::assertTrue($this->filesystem->fileExists($distLocation . '/test-theme.js'));
        static::assertTrue($this->filesystem->fileExists($asyncMainJsInTheme));
        static::assertTrue($this->filesystem->fileExists($asyncAnotherJsFileInTheme));
        static::assertTrue($this->filesystem->fileExists($themeMainJsInTheme));
    }

    public function testKeepConfigurationCollectionWithGetScriptDistFolders(): void
    {
        $compiler = $this->getThemeCompiler();

        $configurationFactory = new StorefrontPluginConfigurationFactory(
            static::createStub(KernelPluginLoader::class),
            new StaticSourceResolver([]),
            new SymfonyFilesystem(),
        );

        $themePluginBundle = new TestTheme();
        $testTheme = $configurationFactory->createFromBundle($themePluginBundle);

        $configCollection = new StorefrontPluginConfigurationCollection();
        $configCollection->add($testTheme);

        $testTheme->setScriptFiles(
            FileCollection::createFromArray([
                'Resources/app/storefront/src/plugins/lorem-ipsum/plugin.js',
                '@Storefront',
            ])
        );

        $currentConfigCollection = clone $configCollection;

        $compiler->compileTheme(
            TestDefaults::SALES_CHANNEL,
            'TestTheme',
            $testTheme,
            $configCollection,
            true,
            Context::createDefaultContext()
        );

        // There should be no side effects on the configuration collection
        static::assertEquals($currentConfigCollection, $configCollection);
    }

    /**
     * @param array<string> $mappings
     */
    #[DataProvider('importPathsProvider')]
    public function testGetResolveImportPathsCallbackReturnsNull(array $mappings, string $originPath): void
    {
        $compiler = $this->getThemeCompiler();
        $closure = $compiler->getResolveImportPathsCallback($mappings);

        static::assertNull($closure($originPath));
    }

    public static function importPathsProvider(): \Generator
    {
        yield 'no mapping' => [
            [],
            'fake_path',
        ];
        yield 'wrong path without extension' => [
            ['fake_path' => 'fake_path'],
            '~fake_path',
        ];
        yield 'wrong path with min extension' => [
            ['fake_path' => 'fake_path'],
            '~fake_path.min',
        ];
        yield 'wrong path with zip extension' => [
            ['fake_path' => 'fake_path'],
            '~fake_path.zip',
        ];
    }

    protected function getThemeCompiler(
        ?CopyBatchInputFactory $copyBatchInputFactory = null,
        ?ThemeFilesystemResolver $themeFilesystemResolver = null,
        ?LoggerInterface $logger = null,
        ?ScssPhpCompiler $scssPhpCompiler = null,
        ?AppAssetFileFilter $appAssetFileFilter = null,
        bool $debug = true,
    ): ThemeCompiler {
        $scssPhpCompiler ??= $this->scssPhpCompiler;

        return new ThemeCompiler(
            $this->filesystem,
            static::createStub(FilesystemOperator::class),
            $copyBatchInputFactory ?? $this->copyBatchInputFactory,
            $this->themeFileResolver,
            $debug,
            $this->eventDispatcher,
            $themeFilesystemResolver ?? $this->themeFilesystemResolver,
            $this->cacheInvalidator,
            $logger ?? $this->logger,
            $this->pathBuilder,
            $scssPhpCompiler,
            new ThemeScssVariablesDumper(
                $this->tempFilesystem,
                $scssPhpCompiler,
                $this->eventDispatcher,
                ['theme' => new UrlPackage(['http://localhost'], new EmptyVersionStrategy())],
            ),
            Visibility::PUBLIC,
            $appAssetFileFilter ?? new AppAssetFileFilter(['svg']),
        );
    }

    private function compileTestTheme(ThemeCompiler $compiler, ?StorefrontPluginConfiguration $themeConfig = null): void
    {
        $compiler->compileTheme(
            TestDefaults::SALES_CHANNEL,
            'themeId',
            $themeConfig ?? new StorefrontPluginConfiguration('test'),
            new StorefrontPluginConfigurationCollection(),
            false,
            Context::createDefaultContext()
        );
    }
}

/**
 * @internal
 */
class DelayedThemeAssetDeleteAdapter extends InMemoryFilesystemAdapter
{
    /**
     * @var list<string>
     */
    private array $pendingDeletes = [];

    public function deleteDirectory(string $path): void
    {
        foreach ($this->listContents($path, true) as $item) {
            if ($item->isFile()) {
                $this->delete($item->path());
            }
        }
    }

    public function delete(string $path): void
    {
        $this->pendingDeletes[] = $path;
    }

    public function completeDeletes(): void
    {
        foreach ($this->pendingDeletes as $path) {
            parent::delete($path);
        }
        $this->pendingDeletes = [];
    }
}
