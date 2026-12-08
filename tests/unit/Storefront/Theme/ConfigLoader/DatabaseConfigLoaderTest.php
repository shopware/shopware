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

    public function testItMergesTheWholeParentChainAncestorsFirstWhenNoThemeStoresConfigInheritance(): void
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
        // A theme.json without "config" stores no base config, so the chain is only known by parent_theme_id.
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
}
