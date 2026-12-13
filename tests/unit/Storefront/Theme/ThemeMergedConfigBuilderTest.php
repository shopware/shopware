<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Theme;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Storefront\Theme\Exception\ThemeException;
use Shopware\Storefront\Theme\StorefrontPluginConfiguration\StorefrontPluginConfiguration;
use Shopware\Storefront\Theme\StorefrontPluginConfiguration\StorefrontPluginConfigurationCollection;
use Shopware\Storefront\Theme\StorefrontPluginRegistry;
use Shopware\Storefront\Theme\ThemeCollection;
use Shopware\Storefront\Theme\ThemeEntity;
use Shopware\Storefront\Theme\ThemeMergedConfigBuilder;
use Shopware\Tests\Unit\Storefront\Theme\fixtures\ThemeFixtures;
use Shopware\Tests\Unit\Storefront\Theme\fixtures\ThemeFixtures_6_7;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ThemeMergedConfigBuilder::class)]
class ThemeMergedConfigBuilderTest extends TestCase
{
    use EnvTestBehaviour;

    private StorefrontPluginRegistry&Stub $storefrontPluginRegistryMock;

    /**
     * @var EntityRepository<ThemeCollection>&Stub
     */
    private EntityRepository&Stub $themeRepositoryMock;

    private ThemeMergedConfigBuilder $mergedConfigBuilder;

    private Context $context;

    protected function setUp(): void
    {
        $this->storefrontPluginRegistryMock = static::createStub(StorefrontPluginRegistry::class);
        $this->themeRepositoryMock = static::createStub(EntityRepository::class);

        $this->context = Context::createDefaultContext();

        $this->mergedConfigBuilder = new ThemeMergedConfigBuilder(
            $this->storefrontPluginRegistryMock,
            $this->themeRepositoryMock,
        );
    }

    public function testGetPlainThemeConfigurationNoTheme(): void
    {
        $themeId = Uuid::randomHex();

        $this->themeRepositoryMock->method('search')->willReturn(
            new EntitySearchResult(
                'theme',
                1,
                new ThemeCollection(
                    [
                        (new ThemeEntity())->assign(
                            [
                                '_uniqueIdentifier' => 'no',
                                'salesChannels' => new SalesChannelCollection(),
                            ]
                        ),
                    ]
                ),
                null,
                new Criteria(),
                $this->context
            )
        );

        $this->expectExceptionObject(ThemeException::couldNotFindThemeById($themeId));

        $this->mergedConfigBuilder->getPlainThemeConfiguration($themeId, $this->context);
    }

    /**
     * @deprecated tag:v6.8.0 Will be removed, use testGetPlainThemeConfiguration instead
     *
     * @param array<string, mixed> $ids
     * @param array<string, mixed>|null $expected
     * @param array<string, mixed>|null $expectedStructured
     */
    #[DataProviderExternal(ThemeFixtures_6_7::class, 'getThemeCollectionForThemeConfiguration')]
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetPlainThemeConfigurationWithTranslations(
        array $ids,
        ThemeCollection $themeCollection,
        ?array $expected = null,
        ?array $expectedStructured = null,
    ): void {
        $this->testGetPlainThemeConfiguration($ids, $themeCollection, $expected, $expectedStructured);
    }

    /**
     * @deprecated tag:v6.8.0 Will be removed together with legacy theme labels
     *
     * @param array<string, mixed> $ids
     * @param array<string, mixed>|null $expected
     * @param array<string, mixed>|null $expectedStructured
     */
    #[DataProviderExternal(ThemeFixtures_6_7::class, 'getThemeCollectionForThemeConfiguration')]
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetPlainThemeConfigurationDoesNotTriggerLegacyLabelDeprecations(
        array $ids,
        ThemeCollection $themeCollection,
        ?array $expected = null,
        ?array $expectedStructured = null,
    ): void {
        // Feature deprecations are suppressed in tests by default, so disable that to catch self-deprecations.
        $this->setEnvVars(['TESTS_RUNNING' => false]);

        $this->mockThemeRepositorySearch($themeCollection);

        $storefrontPlugin = new StorefrontPluginConfiguration('Test');
        $storefrontPlugin->setThemeConfig(ThemeFixtures::getThemeJsonConfig());

        $this->storefrontPluginRegistryMock->method('getConfigurations')->willReturn(
            new StorefrontPluginConfigurationCollection([$storefrontPlugin])
        );

        $deprecations = [];
        set_error_handler(static function (int $errorNumber, string $message) use (&$deprecations): bool {
            if ($errorNumber !== \E_USER_DEPRECATED) {
                return false;
            }

            $deprecations[] = $message;

            return true;
        });

        try {
            $this->mergedConfigBuilder->getPlainThemeConfiguration($ids['themeId'], $this->context, true);
            $this->mergedConfigBuilder->getThemeConfigurationFieldStructure($ids['themeId'], $this->context, true);
        } finally {
            restore_error_handler();
        }

        static::assertSame([], array_filter(
            $deprecations,
            static fn (string $message): bool => str_contains($message, ThemeEntity::class)
        ));
    }

    /**
     * @param array<string, mixed> $ids
     * @param array<string, mixed>|null $expected
     * @param array<string, mixed>|null $expectedStructured
     */
    #[DataProviderExternal(ThemeFixtures::class, 'getThemeCollectionForThemeConfiguration')]
    public function testGetPlainThemeConfiguration(
        array $ids,
        ThemeCollection $themeCollection,
        ?array $expected = null,
        ?array $expectedStructured = null,
    ): void {
        $this->mockThemeRepositorySearch($themeCollection);

        $storefrontPlugin = new StorefrontPluginConfiguration('Test');
        $storefrontPlugin->setThemeConfig(ThemeFixtures::getThemeJsonConfig());

        $this->storefrontPluginRegistryMock->method('getConfigurations')->willReturn(
            new StorefrontPluginConfigurationCollection(
                [
                    $storefrontPlugin,
                ]
            )
        );

        $config = $this->mergedConfigBuilder->getPlainThemeConfiguration($ids['themeId'], $this->context, true);

        static::assertArrayHasKey('fields', $config);
        static::assertArrayHasKey('currentFields', $config);
        static::assertArrayHasKey('baseThemeFields', $config);
        static::assertEquals($expected, $config);
    }

    public function testGetPlainThemeConfigurationsLoadsAllThemesOnceForTheThemeAndItsCopies(): void
    {
        $base = (new ThemeEntity())->assign([
            'id' => Uuid::randomHex(),
            'technicalName' => StorefrontPluginRegistry::BASE_THEME_NAME,
            'baseConfig' => ['fields' => ['sw-color-brand-primary' => ['type' => 'color', 'value' => '#000']]],
        ]);
        $themes = new ThemeCollection([$base]);
        foreach (['#001', '#002', '#003'] as $color) {
            $themes->add((new ThemeEntity())->assign([
                'id' => Uuid::randomHex(),
                'parentThemeId' => $base->getId(),
                'configValues' => ['sw-color-brand-primary' => ['value' => $color]],
            ]));
        }

        $searches = 0;
        $themeRepository = static::createStub(EntityRepository::class);
        $themeRepository->method('search')->willReturnCallback(
            function (Criteria $criteria) use ($themes, &$searches): EntitySearchResult {
                ++$searches;

                return new EntitySearchResult('theme', $themes->count(), $themes, null, $criteria, $this->context);
            }
        );
        $this->storefrontPluginRegistryMock->method('getConfigurations')->willReturn(new StorefrontPluginConfigurationCollection());

        $mergedConfigBuilder = new ThemeMergedConfigBuilder($this->storefrontPluginRegistryMock, $themeRepository);

        $configurations = $mergedConfigBuilder->getPlainThemeConfigurations($themes->getKeys(), $this->context);

        static::assertSame(1, $searches);
        static::assertSame($themes->getKeys(), array_keys($configurations));
        foreach ($themes->getKeys() as $themeId) {
            static::assertEquals($mergedConfigBuilder->getPlainThemeConfiguration($themeId, $this->context), $configurations[$themeId]);
        }
        static::assertSame('#002', $configurations[$themes->getKeys()[2]]['fields']['sw-color-brand-primary']['value']);
    }

    public function testGetPlainThemeConfigurationMergesTheWholeParentChainAncestorsFirst(): void
    {
        $base = (new ThemeEntity())->assign([
            'id' => Uuid::randomHex(),
            'technicalName' => StorefrontPluginRegistry::BASE_THEME_NAME,
            'baseConfig' => ['fields' => ['sw-color-brand-primary' => ['type' => 'color', 'value' => '#000000']]],
        ]);
        $grandparent = (new ThemeEntity())->assign([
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
        $parent = (new ThemeEntity())->assign([
            'id' => Uuid::randomHex(),
            'technicalName' => 'ParentTheme',
            'parentThemeId' => $grandparent->getId(),
            'configValues' => ['overridden-color' => ['value' => '#0000ff']],
        ]);
        $child = (new ThemeEntity())->assign([
            'id' => Uuid::randomHex(),
            'technicalName' => 'ChildTheme',
            'parentThemeId' => $parent->getId(),
        ]);

        $this->mockThemeRepositorySearch(new ThemeCollection([$base, $grandparent, $parent, $child]));
        $this->storefrontPluginRegistryMock->method('getConfigurations')->willReturn(new StorefrontPluginConfigurationCollection());

        $configuration = $this->mergedConfigBuilder->getPlainThemeConfiguration($child->getId(), $this->context);

        static::assertArrayHasKey('grandparent-color', $configuration['fields']);
        static::assertSame('#ff0000', $configuration['fields']['grandparent-color']['value']);
        // The nearer parent overrides its own ancestor.
        static::assertSame('#0000ff', $configuration['fields']['overridden-color']['value']);
    }

    public function testGetPlainThemeConfigurationMergesTheAncestorsOfAThemeNamedInConfigInheritance(): void
    {
        $base = $this->createTheme(StorefrontPluginRegistry::BASE_THEME_NAME, [], ['overridden-color' => '#000000']);
        $layoutBase = $this->createTheme('LayoutBase', ['@Storefront'], ['layout-base-color' => '#00ff00', 'overridden-color' => '#00ff00']);
        $layoutTheme = $this->createTheme('LayoutTheme', ['@Storefront', '@LayoutBase'], ['overridden-color' => '#0000ff'], $layoutBase->getId());
        $mainTheme = $this->createTheme('MyTheme', ['@Storefront', '@LayoutTheme'], [], $layoutTheme->getId());

        $configuration = $this->getPlainThemeConfiguration($mainTheme, [$base, $layoutBase, $layoutTheme, $mainTheme]);

        static::assertSame('#00ff00', $configuration['fields']['layout-base-color']['value']);
        static::assertSame('#0000ff', $configuration['fields']['overridden-color']['value']);
    }

    public function testGetPlainThemeConfigurationDoesNotMergeTheBaseThemeAgainBetweenTheThemesOfAListWithoutIt(): void
    {
        $base = $this->createTheme(StorefrontPluginRegistry::BASE_THEME_NAME, [], ['sw-color-brand-primary' => '#000000']);
        $colorTheme = $this->createTheme('ColorTheme', ['@Storefront'], ['sw-color-brand-primary' => '#ff0000']);
        $layoutBase = $this->createTheme('LayoutBase', ['@Storefront'], ['layout-base-color' => '#00ff00']);
        $layoutTheme = $this->createTheme('LayoutTheme', ['@Storefront', '@LayoutBase'], [], $layoutBase->getId());
        $mainTheme = $this->createTheme('MyShop', ['@ColorTheme', '@LayoutTheme'], [], $layoutTheme->getId());

        $configuration = $this->getPlainThemeConfiguration($mainTheme, [$base, $colorTheme, $layoutBase, $layoutTheme, $mainTheme]);

        static::assertSame('#ff0000', $configuration['fields']['sw-color-brand-primary']['value']);
        static::assertSame('#00ff00', $configuration['fields']['layout-base-color']['value']);
    }

    public function testGetPlainThemeConfigurationMergesAnAncestorBeforeItsDescendantWhateverTheListOrder(): void
    {
        $base = $this->createTheme(StorefrontPluginRegistry::BASE_THEME_NAME, [], ['overridden-color' => '#000000']);
        $layoutBase = $this->createTheme('LayoutBase', ['@Storefront'], ['overridden-color' => '#00ff00']);
        $layoutTheme = $this->createTheme('LayoutTheme', ['@Storefront', '@LayoutBase'], ['overridden-color' => '#0000ff'], $layoutBase->getId());
        $mainTheme = $this->createTheme('MyTheme', ['@Storefront', '@LayoutTheme', '@LayoutBase'], [], $layoutTheme->getId());

        $configuration = $this->getPlainThemeConfiguration($mainTheme, [$base, $layoutBase, $layoutTheme, $mainTheme]);

        static::assertSame('#0000ff', $configuration['fields']['overridden-color']['value']);
    }

    public function testGetPlainThemeConfigurationStopsAtACycleInTheParentChain(): void
    {
        $base = $this->createTheme(StorefrontPluginRegistry::BASE_THEME_NAME, [], []);
        $themeA = $this->createTheme('ThemeA', ['@Storefront'], ['a-color' => '#aa0000', 'shared-color' => '#aa0000']);
        $themeB = $this->createTheme('ThemeB', ['@Storefront'], ['b-color' => '#bb0000', 'shared-color' => '#bb0000'], $themeA->getId());
        $themeA->setParentThemeId($themeB->getId());
        $mainTheme = $this->createTheme('ChildTheme', ['@Storefront'], [], $themeA->getId());

        $configuration = $this->getPlainThemeConfiguration($mainTheme, [$base, $themeA, $themeB, $mainTheme]);

        static::assertSame('#aa0000', $configuration['fields']['a-color']['value']);
        static::assertSame('#bb0000', $configuration['fields']['b-color']['value']);
        static::assertSame('#aa0000', $configuration['fields']['shared-color']['value']);
    }

    /**
     * @deprecated tag:v6.8.0 Will be removed together with legacy theme labels
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetThemeConfigurationFieldStructureTranslatesFieldsOfTheWholeParentChain(): void
    {
        $base = (new ThemeEntity())->assign([
            'id' => Uuid::randomHex(),
            'technicalName' => StorefrontPluginRegistry::BASE_THEME_NAME,
            'labels' => ['fields.shared-color' => 'Storefront label'],
            'baseConfig' => ['fields' => ['shared-color' => ['type' => 'color', 'value' => '#000000']]],
        ]);
        $grandparent = (new ThemeEntity())->assign([
            'id' => Uuid::randomHex(),
            'technicalName' => 'GrandparentTheme',
            'labels' => [
                'fields.grandparent-color' => 'Grandparent label',
                'fields.shared-color' => 'Grandparent shared label',
            ],
            'baseConfig' => [
                'configInheritance' => ['@Storefront'],
                'fields' => ['grandparent-color' => ['type' => 'color', 'value' => '#ff0000']],
            ],
        ]);
        $parent = (new ThemeEntity())->assign([
            'id' => Uuid::randomHex(),
            'technicalName' => 'ParentTheme',
            'parentThemeId' => $grandparent->getId(),
            'labels' => ['fields.shared-color' => 'Parent shared label'],
        ]);
        $child = (new ThemeEntity())->assign([
            'id' => Uuid::randomHex(),
            'technicalName' => 'ChildTheme',
            'parentThemeId' => $parent->getId(),
        ]);

        // The child comes first, as the lookup of the theme itself takes the first search result.
        $this->mockThemeRepositorySearch(new ThemeCollection([$child, $base, $grandparent, $parent]));
        $this->storefrontPluginRegistryMock->method('getConfigurations')->willReturn(new StorefrontPluginConfigurationCollection());

        $config = $this->mergedConfigBuilder->getThemeConfigurationFieldStructure($child->getId(), $this->context, true);
        $fields = $config['tabs']['default']['blocks']['default']['sections']['default']['fields'];

        static::assertSame('Grandparent label', $fields['grandparent-color']['label']);
        // Unchanged legacy precedence: the label of the farthest ancestor wins.
        static::assertSame('Storefront label', $fields['shared-color']['label']);
    }

    /**
     * @deprecated tag:v6.8.0 Will be removed, use testGetThemeConfigurationFieldStructure instead
     *
     * @param array<string, mixed> $ids
     * @param array<string, mixed>|null $expected
     * @param array<string, mixed>|null $expectedStructured
     */
    #[DataProviderExternal(ThemeFixtures_6_7::class, 'getThemeCollectionForThemeConfiguration')]
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetThemeConfigurationFieldStructureWithTranslations(
        array $ids,
        ThemeCollection $themeCollection,
        ?array $expected = null,
        ?array $expectedStructured = null,
    ): void {
        $this->testGetThemeConfigurationFieldStructure($ids, $themeCollection, $expected, $expectedStructured);
    }

    /**
     * @param array<string, mixed> $ids
     * @param array<string, mixed>|null $expected
     * @param array<string, mixed>|null $expectedStructured
     */
    #[DataProviderExternal(ThemeFixtures::class, 'getThemeCollectionForThemeConfiguration')]
    public function testGetThemeConfigurationFieldStructure(
        array $ids,
        ThemeCollection $themeCollection,
        ?array $expected = null,
        ?array $expectedStructured = null,
    ): void {
        $this->mockThemeRepositorySearch($themeCollection);

        $storefrontPlugin = new StorefrontPluginConfiguration('Test');
        $storefrontPlugin->setThemeConfig(ThemeFixtures::getThemeJsonConfig());

        $this->storefrontPluginRegistryMock->method('getConfigurations')->willReturn(
            new StorefrontPluginConfigurationCollection(
                [
                    $storefrontPlugin,
                ]
            )
        );

        $config = $this->mergedConfigBuilder->getThemeConfigurationFieldStructure($ids['themeId'], $this->context, true);

        static::assertArrayHasKey('tabs', $config);
        static::assertArrayHasKey('default', $config['tabs']);
        static::assertArrayHasKey('blocks', $config['tabs']['default']);
        static::assertEquals($expectedStructured, $config);
    }

    public function testGetThemeConfigurationFieldStructureAlwaysContainsDefaultTab(): void
    {
        $themeId = Uuid::randomHex();
        $baseThemeId = Uuid::randomHex();

        $this->mockThemeRepositorySearch(new ThemeCollection([
            (new ThemeEntity())->assign([
                'id' => $themeId,
                '_uniqueIdentifier' => $themeId,
                'technicalName' => 'Test',
                'baseConfig' => [
                    'fields' => [
                        'sw-color-brand-primary' => [
                            'type' => 'color',
                            'value' => '#008490',
                            'tab' => 'colors',
                        ],
                    ],
                ],
            ]),
            (new ThemeEntity())->assign([
                'id' => $baseThemeId,
                '_uniqueIdentifier' => $baseThemeId,
                'technicalName' => StorefrontPluginRegistry::BASE_THEME_NAME,
            ]),
        ]));

        $this->storefrontPluginRegistryMock->method('getConfigurations')->willReturn(new StorefrontPluginConfigurationCollection());

        $config = $this->mergedConfigBuilder->getThemeConfigurationFieldStructure($themeId, $this->context);

        static::assertArrayHasKey('colors', $config['tabs']);
        static::assertSame(['labelSnippetKey' => 'default.label'], $config['tabs']['default']);
    }

    private function mockThemeRepositorySearch(ThemeCollection $themeCollection): void
    {
        // Set up the mock to handle both the main search and the parent theme search
        $this->themeRepositoryMock->method('search')->willReturnCallback(
            function (Criteria $criteria) use ($themeCollection): EntitySearchResult {
                // If the criteria has a filter for a specific ID, find that theme
                $filters = $criteria->getFilters();
                foreach ($filters as $filter) {
                    if ($filter instanceof EqualsFilter
                        && $filter->getField() === 'id') {
                        $searchId = (string) $filter->getValue();
                        $foundTheme = $themeCollection->get($searchId);

                        if ($foundTheme) {
                            return new EntitySearchResult(
                                'theme',
                                1,
                                new ThemeCollection([$foundTheme]),
                                null,
                                $criteria,
                                $this->context
                            );
                        }
                    }
                }

                // Default: return the full collection for the main search
                return new EntitySearchResult(
                    'theme',
                    $themeCollection->count(),
                    $themeCollection,
                    null,
                    $criteria,
                    $this->context
                );
            }
        );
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
    private function getPlainThemeConfiguration(ThemeEntity $mainTheme, array $themes): array
    {
        $this->mockThemeRepositorySearch(new ThemeCollection($themes));
        $this->storefrontPluginRegistryMock->method('getConfigurations')->willReturn(new StorefrontPluginConfigurationCollection());

        return $this->mergedConfigBuilder->getPlainThemeConfiguration($mainTheme->getId(), $this->context);
    }
}
