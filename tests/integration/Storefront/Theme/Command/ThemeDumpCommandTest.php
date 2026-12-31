<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Theme\Command;

use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\App\Source\SourceResolver;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\Framework\Util\StaticFilesystem;
use Shopware\Storefront\Theme\Command\ThemeDumpCommand;
use Shopware\Storefront\Theme\ConfigLoader\AbstractConfigLoader;
use Shopware\Storefront\Theme\ConfigLoader\StaticFileConfigDumper;
use Shopware\Storefront\Theme\ScssPhpCompiler;
use Shopware\Storefront\Theme\StorefrontPluginConfiguration\StorefrontPluginConfiguration;
use Shopware\Storefront\Theme\StorefrontPluginConfiguration\StorefrontPluginConfigurationCollection;
use Shopware\Storefront\Theme\StorefrontPluginRegistry;
use Shopware\Storefront\Theme\ThemeFileResolver;
use Shopware\Storefront\Theme\ThemeFilesystemResolver;
use Shopware\Storefront\Theme\ThemeScssVariablesDumper;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
#[Package('discovery')]
class ThemeDumpCommandTest extends TestCase
{
    use SalesChannelFunctionalTestBehaviour;

    private string $parentThemeId;

    private string $childThemeId;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $dumpedConfig = null;

    protected function tearDown(): void
    {
        static::getContainer()->get(SourceResolver::class)->reset();
    }

    public function testExecuteShouldResolveThemeInheritanceChainAndConsiderThemeIdArgument(): void
    {
        $this->setUpExampleThemes();

        $themeFileResolverMock = new ThemeFileResolverMock();

        $themeFilesystemResolver = $this->createMock(ThemeFilesystemResolver::class);
        $themeFilesystemResolver->expects($this->once())->method('getFilesystemForStorefrontConfig')->willReturn(new StaticFilesystem());

        $themeDumpCommand = new ThemeDumpCommand(
            $this->getPluginRegistryMock(),
            $themeFileResolverMock,
            static::getContainer()->get('theme.repository'),
            static::createStub(StaticFileConfigDumper::class),
            $themeFilesystemResolver,
            $this->createConfigLoader(),
            $this->createScssVariablesDumper(),
        );

        $commandTester = new CommandTester($themeDumpCommand);

        $commandTester->execute([
            'theme-id' => $this->childThemeId,
            'domain-url' => 'http://localhost/1/' . $this->childThemeId,
        ]);

        static::assertSame(['any' => 'expectedConfig'], $themeFileResolverMock->themeConfig->getThemeConfig());
    }

    #[DataProvider('getArguments')]
    public function testExecuteShouldSuccess(?string $themeId = null, ?string $domainUrl = null): void
    {
        $this->setUpExampleThemes($themeId);

        $themeFileResolverMock = new ThemeFileResolverMock();
        $themeFilesystemResolverMock = static::createStub(ThemeFilesystemResolver::class);
        $themeFilesystemResolverMock->method('getFilesystemForStorefrontConfig')->willReturn(new StaticFilesystem());

        $themeDumpCommand = new ThemeDumpCommand(
            $this->getPluginRegistryMock(),
            $themeFileResolverMock,
            static::getContainer()->get('theme.repository'),
            static::createStub(StaticFileConfigDumper::class),
            $themeFilesystemResolverMock,
            $this->createConfigLoader(),
            $this->createScssVariablesDumper(),
        );

        $themeDumpCommand->setHelperSet(new HelperSet([new QuestionHelper()]));
        $commandTester = new CommandTester($themeDumpCommand);

        $userInput = [];

        if (!$themeId) {
            $userInput[] = 'Parent theme';
        }

        if (!$domainUrl) {
            $userInput[] = 'http://localhost/1/' . $this->parentThemeId;
        }

        $commandTester->setInputs($userInput);
        $commandTester->execute([
            'theme-id' => $themeId,
            'domain-url' => $domainUrl,
        ]);

        $commandTester->assertCommandIsSuccessful();
    }

    public function testExecuteShouldSuccessWithoutInteraction(): void
    {
        $this->setUpExampleThemes();

        $themeFileResolverMock = new ThemeFileResolverMock();
        $themeFilesystemResolverMock = static::createStub(ThemeFilesystemResolver::class);
        $themeFilesystemResolverMock->method('getFilesystemForStorefrontConfig')->willReturn(new StaticFilesystem());

        $themeDumpCommand = new ThemeDumpCommand(
            $this->getPluginRegistryMock(),
            $themeFileResolverMock,
            static::getContainer()->get('theme.repository'),
            $this->createStaticFileConfigDumperMock(),
            $themeFilesystemResolverMock,
            $this->createConfigLoader(),
            $this->createScssVariablesDumper(),
        );
        $themeDumpCommand->setHelperSet(new HelperSet([new QuestionHelper()]));

        $commandTester = new CommandTester($themeDumpCommand);
        $commandTester->execute([], ['interactive' => false]);

        // Without interaction the domain is resolved from the theme's storefront sales channel instead of being
        // dumped as an empty string.
        $commandTester->assertCommandIsSuccessful();
        static::assertIsArray($this->dumpedConfig);
        static::assertNotSame('', $this->dumpedConfig['domainUrl']);
    }

    public function testExecuteResolvesSingleDomainWithoutInteraction(): void
    {
        ['themeId' => $themeId, 'domainUrl' => $domainUrl] = $this->setUpSingleDomainTheme();

        $themeFileResolverMock = new ThemeFileResolverMock();
        $themeFilesystemResolverMock = static::createStub(ThemeFilesystemResolver::class);
        $themeFilesystemResolverMock->method('getFilesystemForStorefrontConfig')->willReturn(new StaticFilesystem());

        $themeDumpCommand = new ThemeDumpCommand(
            $this->getPluginRegistryMock(),
            $themeFileResolverMock,
            static::getContainer()->get('theme.repository'),
            $this->createStaticFileConfigDumperMock(),
            $themeFilesystemResolverMock,
            $this->createConfigLoader(),
            $this->createScssVariablesDumper(),
        );
        $themeDumpCommand->setHelperSet(new HelperSet([new QuestionHelper()]));

        $commandTester = new CommandTester($themeDumpCommand);
        $commandTester->execute(['theme-id' => $themeId], ['interactive' => false]);

        $commandTester->assertCommandIsSuccessful();
        static::assertIsArray($this->dumpedConfig);
        static::assertSame($domainUrl, $this->dumpedConfig['domainUrl']);
    }

    public function testInteractiveModeDisplaysThemeAssignmentInfos(): void
    {
        $this->setUpExampleThemes();

        $themeFileResolverMock = new ThemeFileResolverMock();
        $themeFilesystemResolverMock = static::createStub(ThemeFilesystemResolver::class);
        $themeFilesystemResolverMock->method('getFilesystemForStorefrontConfig')->willReturn(new StaticFilesystem());

        $themeDumpCommand = new ThemeDumpCommand(
            $this->getPluginRegistryMock(),
            $themeFileResolverMock,
            static::getContainer()->get('theme.repository'),
            static::createStub(StaticFileConfigDumper::class),
            $themeFilesystemResolverMock,
            $this->createConfigLoader(),
            $this->createScssVariablesDumper(),
        );
        $themeDumpCommand->setHelperSet(new HelperSet([new QuestionHelper()]));

        $commandTester = new CommandTester($themeDumpCommand);
        $commandTester->setInputs(['Parent theme', 'http://localhost/1/' . $this->parentThemeId]);
        $commandTester->execute([]);

        $output = $commandTester->getDisplay();

        static::assertStringContainsString('Theme assignment:', $output);
        static::assertStringContainsString('Parent theme || Assigned to:', $output);
        static::assertStringContainsString('Child theme || Assigned to:', $output);

        $commandTester->assertCommandIsSuccessful();
    }

    /**
     * @return list<array{themeId: string|null, domainUrl: string|null}>
     */
    public static function getArguments(): array
    {
        $themeId = Uuid::randomHex();

        return [
            [
                'themeId' => $themeId,
                'domainUrl' => null,
            ],
            [
                'themeId' => $themeId,
                'domainUrl' => 'http://localhost/1/' . $themeId,
            ],
            [
                'themeId' => null,
                'domainUrl' => 'http://localhost/2/' . $themeId,
            ],
            [
                'themeId' => null,
                'domainUrl' => null,
            ],
        ];
    }

    private function createConfigLoader(): AbstractConfigLoader&Stub
    {
        $configLoader = static::createStub(AbstractConfigLoader::class);
        $configLoader->method('load')->willReturn(new StorefrontPluginConfiguration('test'));

        return $configLoader;
    }

    private function createScssVariablesDumper(): ThemeScssVariablesDumper
    {
        return new ThemeScssVariablesDumper(
            new Filesystem(new InMemoryFilesystemAdapter()),
            static::getContainer()->get(ScssPhpCompiler::class),
            static::getContainer()->get('event_dispatcher'),
            [],
        );
    }

    private function getPluginRegistryMock(): Stub&StorefrontPluginRegistry
    {
        $storePluginConfiguration1 = new StorefrontPluginConfiguration('parentTheme');
        $storePluginConfiguration1->setThemeConfig([
            'any' => 'expectedConfig',
        ]);

        $storePluginConfiguration2 = new StorefrontPluginConfiguration('childTheme');
        $storePluginConfiguration2->setThemeConfig([
            'any' => 'unexpectedConfig',
        ]);

        $mock = static::createStub(StorefrontPluginRegistry::class);

        $mock->method('getConfigurations')
            ->willReturn(
                new StorefrontPluginConfigurationCollection([$storePluginConfiguration1, $storePluginConfiguration2])
            );

        return $mock;
    }

    private function setUpExampleThemes(?string $parentThemeId = null): void
    {
        $themeRepository = static::getContainer()->get('theme.repository');
        $themeSalesChannelRepository = static::getContainer()->get('theme_sales_channel.repository');
        $context = Context::createDefaultContext();

        $parentThemeId = $parentThemeId ?? Uuid::randomHex();
        $childId = Uuid::randomHex();

        $this->childThemeId = $childId;
        $this->parentThemeId = $parentThemeId;

        $themes = [
            $parentThemeId => Uuid::randomHex(),
            $childId => Uuid::randomHex(),
        ];

        $themeRepository->create(
            [
                [
                    'id' => $parentThemeId,
                    'name' => 'Parent theme',
                    'technicalName' => 'parentTheme',
                    'author' => 'test',
                    'active' => true,
                ],
                [
                    'id' => $childId,
                    'parentThemeId' => $parentThemeId,
                    'name' => 'Child theme',
                    'author' => 'test',
                    'active' => true,
                ],
            ],
            $context
        );

        foreach ($themes as $themeId => $salesChannelId) {
            $this->createSalesChannel([
                'id' => $salesChannelId,
                'domains' => [
                    [
                        'languageId' => Defaults::LANGUAGE_SYSTEM,
                        'currencyId' => Defaults::CURRENCY,
                        'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
                        'url' => 'http://localhost/1/' . $themeId,
                    ],
                    [
                        'languageId' => Defaults::LANGUAGE_SYSTEM,
                        'currencyId' => Defaults::CURRENCY,
                        'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
                        'url' => 'http://localhost/2/' . $themeId,
                    ],
                ],
            ]);

            $themeSalesChannelRepository->create([['themeId' => $themeId, 'salesChannelId' => $salesChannelId]], $context);
        }
    }

    /**
     * @return array{themeId: string, domainUrl: string}
     */
    private function setUpSingleDomainTheme(): array
    {
        $themeRepository = static::getContainer()->get('theme.repository');
        $themeSalesChannelRepository = static::getContainer()->get('theme_sales_channel.repository');
        $context = Context::createDefaultContext();

        $themeId = Uuid::randomHex();
        $salesChannelId = Uuid::randomHex();
        $domainUrl = 'http://localhost/single/' . $themeId;

        $themeRepository->create(
            [
                [
                    'id' => $themeId,
                    'name' => 'Single domain theme',
                    // Has to match a technical name known to the plugin registry mock.
                    'technicalName' => 'parentTheme',
                    'author' => 'test',
                    'active' => true,
                ],
            ],
            $context
        );

        $this->createSalesChannel([
            'id' => $salesChannelId,
            'domains' => [
                [
                    'languageId' => Defaults::LANGUAGE_SYSTEM,
                    'currencyId' => Defaults::CURRENCY,
                    'snippetSetId' => $this->getSnippetSetIdForLocale('en-GB'),
                    'url' => $domainUrl,
                ],
            ],
        ]);

        $themeSalesChannelRepository->create([['themeId' => $themeId, 'salesChannelId' => $salesChannelId]], $context);

        return ['themeId' => $themeId, 'domainUrl' => $domainUrl];
    }

    private function createStaticFileConfigDumperMock(): StaticFileConfigDumper&Stub
    {
        $staticFileConfigDumper = static::createStub(StaticFileConfigDumper::class);
        $staticFileConfigDumper->method('dumpConfigInVar')->willReturnCallback(
            /**
             * @param array<string, mixed> $dump
             */
            function (string $filePath, array $dump): void {
                $this->dumpedConfig = $dump;
            }
        );

        return $staticFileConfigDumper;
    }
}

/**
 * @internal
 */
class ThemeFileResolverMock extends ThemeFileResolver
{
    public StorefrontPluginConfiguration $themeConfig;

    public function __construct()
    {
    }

    public function resolveFiles(
        StorefrontPluginConfiguration $themeConfig,
        StorefrontPluginConfigurationCollection $configurationCollection,
        bool $onlySourceFiles
    ): array {
        $this->themeConfig = $themeConfig;

        return [];
    }
}
