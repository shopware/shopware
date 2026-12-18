<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Theme\ConfigLoader;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Storefront\Theme\ConfigLoader\DatabaseConfigLoader;
use Shopware\Storefront\Theme\StorefrontPluginConfiguration\StorefrontPluginConfiguration;
use Shopware\Storefront\Theme\StorefrontPluginConfiguration\StorefrontPluginConfigurationCollection;
use Shopware\Storefront\Theme\StorefrontPluginRegistry;
use Shopware\Storefront\Theme\ThemeCollection;
use Shopware\Storefront\Theme\ThemeDefinition;
use Shopware\Storefront\Theme\ThemeEntity;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(DatabaseConfigLoader::class)]
class DatabaseConfigLoaderTest extends TestCase
{
    /**
     * @var StaticEntityRepository<ThemeCollection>
     */
    private StaticEntityRepository $themeRepository;

    private MockObject&StorefrontPluginRegistry $storefrontPluginRegistry;

    private DatabaseConfigLoader $databaseConfigLoader;

    protected function setUp(): void
    {
        parent::setUp();

        $this->themeRepository = new StaticEntityRepository([], new ThemeDefinition());
        $this->storefrontPluginRegistry = $this->createMock(StorefrontPluginRegistry::class);
        $mediaRepository = new StaticEntityRepository([new MediaCollection([])], new MediaDefinition());

        $this->databaseConfigLoader = new DatabaseConfigLoader(
            $this->themeRepository,
            $this->storefrontPluginRegistry,
            $mediaRepository
        );
    }

    public function testItLoadsStorefrontPluginConfiguration(): void
    {
        $themeId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $theme = new ThemeEntity();
        $theme->setId($themeId);
        $theme->setName('FooBar');
        $theme->setTechnicalName('FooBar');
        $theme->setActive(true);
        $theme->setBaseConfig([
            'foo' => [
                'type' => 'media',
                'value' => 'bar',
            ],
            'bar' => [
                'type' => 'media',
                'value' => 'foo',
            ],
        ]);
        $theme->setConfigValues([
            'foo' => [
                'type' => 'media',
                'value' => null,
            ],
        ]);

        $baseTheme = new ThemeEntity();
        $baseTheme->setId(Uuid::randomHex());
        $baseTheme->setTechnicalName(StorefrontPluginRegistry::BASE_THEME_NAME);

        $this->themeRepository->searches = [new ThemeCollection([$theme]), new ThemeCollection([$theme, $baseTheme])];

        $configuration = new StorefrontPluginConfiguration('FooBar');
        $configuration->setThemeConfig($theme->getBaseConfig());

        $this->storefrontPluginRegistry
            ->expects($this->exactly(3))
            ->method('getConfigurations')
            ->willReturn(new StorefrontPluginConfigurationCollection([$configuration]));

        $config = $this->databaseConfigLoader->load($themeId, $context);

        static::assertNotNull($config->getThemeConfig());
        static::assertArrayHasKey('foo', $config->getThemeConfig());
        static::assertNull($config->getThemeConfig()['foo']['value']);
        static::assertArrayHasKey('bar', $config->getThemeConfig());
        static::assertSame('foo', $config->getThemeConfig()['bar']['value']);
    }

    public function testItMergesTheWholeParentChainAncestorsFirstByParentThemeId(): void
    {
        $context = Context::createDefaultContext();

        $baseTheme = (new ThemeEntity())->assign([
            'id' => Uuid::randomHex(),
            'technicalName' => StorefrontPluginRegistry::BASE_THEME_NAME,
            'baseConfig' => ['fields' => ['sw-color-brand-primary' => ['type' => 'color', 'value' => '#000000']]],
        ]);
        $grandparentTheme = (new ThemeEntity())->assign([
            'id' => Uuid::randomHex(),
            'technicalName' => 'GrandparentTheme',
            'baseConfig' => [
                'configInheritance' => ['@Storefront'],
                'fields' => [
                    'grandparent-color' => ['type' => 'color', 'value' => '#ff0000'],
                    'overridden-color' => ['type' => 'color', 'value' => '#ff0000'],
                ],
            ],
        ]);
        // Stores no configInheritance, so only parent_theme_id links it to its parent.
        $parentTheme = (new ThemeEntity())->assign([
            'id' => Uuid::randomHex(),
            'technicalName' => 'ParentTheme',
            'parentThemeId' => $grandparentTheme->getId(),
            'configValues' => ['overridden-color' => ['value' => '#0000ff']],
        ]);
        $childTheme = (new ThemeEntity())->assign([
            'id' => Uuid::randomHex(),
            'technicalName' => 'ChildTheme',
            'parentThemeId' => $parentTheme->getId(),
        ]);

        $this->themeRepository->searches = [
            new ThemeCollection([$childTheme]),
            new ThemeCollection([$baseTheme, $grandparentTheme, $parentTheme, $childTheme]),
        ];

        $this->storefrontPluginRegistry
            ->expects($this->atLeastOnce())
            ->method('getConfigurations')
            ->willReturn(new StorefrontPluginConfigurationCollection([new StorefrontPluginConfiguration('ChildTheme')]));

        $themeConfig = $this->databaseConfigLoader->load($childTheme->getId(), $context)->getThemeConfig();

        static::assertNotNull($themeConfig);
        static::assertArrayHasKey('grandparent-color', $themeConfig['fields']);
        static::assertSame('#ff0000', $themeConfig['fields']['grandparent-color']['value']);
        // The nearer parent overrides its own ancestor.
        static::assertSame('#0000ff', $themeConfig['fields']['overridden-color']['value']);
        static::assertSame('#000000', $themeConfig['fields']['sw-color-brand-primary']['value']);
    }

    public function testItMergesTheAncestorsOfAThemeNamedInConfigInheritance(): void
    {
        $baseTheme = $this->createTheme(StorefrontPluginRegistry::BASE_THEME_NAME, [], ['overridden-color' => '#000000']);
        $layoutBase = $this->createTheme('LayoutBase', ['@Storefront'], ['layout-base-color' => '#00ff00', 'overridden-color' => '#00ff00']);
        $layoutTheme = $this->createTheme('LayoutTheme', ['@Storefront', '@LayoutBase'], ['overridden-color' => '#0000ff'], $layoutBase->getId());
        $mainTheme = $this->createTheme('MyTheme', ['@Storefront', '@LayoutTheme'], [], $layoutTheme->getId());

        $themeConfig = $this->loadThemeConfig($mainTheme, [$baseTheme, $layoutBase, $layoutTheme, $mainTheme]);

        static::assertSame('#00ff00', $themeConfig['fields']['layout-base-color']['value']);
        static::assertSame('#0000ff', $themeConfig['fields']['overridden-color']['value']);
    }

    public function testItDoesNotMergeTheBaseThemeAgainBetweenTheThemesOfAListWithoutIt(): void
    {
        $baseTheme = $this->createTheme(StorefrontPluginRegistry::BASE_THEME_NAME, [], ['sw-color-brand-primary' => '#000000']);
        $colorTheme = $this->createTheme('ColorTheme', ['@Storefront'], ['sw-color-brand-primary' => '#ff0000']);
        $layoutBase = $this->createTheme('LayoutBase', ['@Storefront'], ['layout-base-color' => '#00ff00']);
        $layoutTheme = $this->createTheme('LayoutTheme', ['@Storefront', '@LayoutBase'], [], $layoutBase->getId());
        $mainTheme = $this->createTheme('MyShop', ['@ColorTheme', '@LayoutTheme'], [], $layoutTheme->getId());

        $themeConfig = $this->loadThemeConfig($mainTheme, [$baseTheme, $colorTheme, $layoutBase, $layoutTheme, $mainTheme]);

        static::assertSame('#ff0000', $themeConfig['fields']['sw-color-brand-primary']['value']);
        static::assertSame('#00ff00', $themeConfig['fields']['layout-base-color']['value']);
    }

    public function testItMergesAnAncestorBeforeItsDescendantWhateverTheListOrder(): void
    {
        $base = $this->createTheme(StorefrontPluginRegistry::BASE_THEME_NAME, [], ['overridden-color' => '#000000']);
        $layoutBase = $this->createTheme('LayoutBase', ['@Storefront'], ['overridden-color' => '#00ff00']);
        $layoutTheme = $this->createTheme('LayoutTheme', ['@Storefront', '@LayoutBase'], ['overridden-color' => '#0000ff'], $layoutBase->getId());
        $mainTheme = $this->createTheme('MyTheme', ['@Storefront', '@LayoutTheme', '@LayoutBase'], [], $layoutTheme->getId());

        $themeConfig = $this->loadThemeConfig($mainTheme, [$base, $layoutBase, $layoutTheme, $mainTheme]);

        static::assertSame('#0000ff', $themeConfig['fields']['overridden-color']['value']);
    }

    public function testItStopsAtACycleInTheParentChain(): void
    {
        $baseTheme = $this->createTheme(StorefrontPluginRegistry::BASE_THEME_NAME, [], []);
        $themeA = $this->createTheme('ThemeA', ['@Storefront'], ['a-color' => '#aa0000', 'shared-color' => '#aa0000']);
        $themeB = $this->createTheme('ThemeB', ['@Storefront'], ['b-color' => '#bb0000', 'shared-color' => '#bb0000'], $themeA->getId());
        $themeA->setParentThemeId($themeB->getId());
        $mainTheme = $this->createTheme('ChildTheme', ['@Storefront'], [], $themeA->getId());

        $themeConfig = $this->loadThemeConfig($mainTheme, [$baseTheme, $themeA, $themeB, $mainTheme]);

        static::assertSame('#aa0000', $themeConfig['fields']['a-color']['value']);
        static::assertSame('#bb0000', $themeConfig['fields']['b-color']['value']);
        static::assertSame('#aa0000', $themeConfig['fields']['shared-color']['value']);
    }

    /**
     * @param list<string> $configInheritance
     * @param array<string, string> $colors
     */
    private function createTheme(string $technicalName, array $configInheritance, array $colors, ?string $parentThemeId = null): ThemeEntity
    {
        $baseConfig = ['fields' => []];
        foreach ($colors as $name => $value) {
            $baseConfig['fields'][$name] = ['type' => 'color', 'value' => $value];
        }

        if ($configInheritance !== []) {
            $baseConfig['configInheritance'] = $configInheritance;
        }

        return (new ThemeEntity())->assign([
            'id' => Uuid::randomHex(),
            'technicalName' => $technicalName,
            'parentThemeId' => $parentThemeId,
            'baseConfig' => $baseConfig,
        ]);
    }

    /**
     * @param list<ThemeEntity> $themes
     *
     * @return array<string, mixed>
     */
    private function loadThemeConfig(ThemeEntity $mainTheme, array $themes): array
    {
        $this->themeRepository->searches = [
            new ThemeCollection([$mainTheme]),
            new ThemeCollection($themes),
        ];

        $this->storefrontPluginRegistry
            ->expects($this->atLeastOnce())
            ->method('getConfigurations')
            ->willReturn(new StorefrontPluginConfigurationCollection([new StorefrontPluginConfiguration((string) $mainTheme->getTechnicalName())]));

        $themeConfig = $this->databaseConfigLoader->load($mainTheme->getId(), Context::createDefaultContext())->getThemeConfig();
        static::assertNotNull($themeConfig);

        return $themeConfig;
    }
}
