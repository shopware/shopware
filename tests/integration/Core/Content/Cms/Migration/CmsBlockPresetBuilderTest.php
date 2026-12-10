<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Cms\Migration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Migration\CmsBlockPresetBuilder;
use Shopware\Core\Content\Cms\Migration\CmsMigrationNode;
use Shopware\Core\Framework\Adapter\Twig\EntityTemplateLoader;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\BundleHierarchyBuilder;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\NamespaceHierarchyBuilder;
use Shopware\Core\Framework\Adapter\Twig\TemplateScopeDetector;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\ContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Loader\LayoutPresetNameResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\AbstractContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Specification\ContentSystemLayoutPresetSpecification;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Kernel;
use Shopware\Core\Test\AppSystemTestBehaviour;
use Shopware\Core\Test\Stub\Framework\BundleFixture;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * The database does not record who shipped a block, so the builder reads it from the block's storefront template.
 *
 * @internal
 */
#[Package('discovery')]
class CmsBlockPresetBuilderTest extends TestCase
{
    use AppSystemTestBehaviour;
    use IntegrationTestBehaviour;

    private const FIXTURES = __DIR__ . '/_fixtures/block-templates';

    public function testUsesThePresetOfThePluginWhoseTemplateTheStorefrontUsesForTheBlock(): void
    {
        $plugin = new BundleFixture('AcmePlugin', self::FIXTURES . '/Plugins/AcmePlugin');
        $theme = new BundleFixture('AcmeTheme', self::FIXTURES . '/Plugins/AcmeTheme');
        $presets = ['AcmePlugin:CmsBlockAcmeTeaser', 'AcmeTheme:CmsBlockAcmeTeaser', 'OtherPlugin:CmsBlockAcmeTeaser'];

        // The theme overrides the plugin's template, so the storefront uses the theme's and its preset comes first.
        static::assertSame('AcmeTheme:CmsBlockAcmeTeaser', $this->builtPreset($this->createBuilderForBundles($presets, [$plugin, $theme]), 'acme-teaser'));
        static::assertSame('AcmePlugin:CmsBlockAcmeTeaser', $this->builtPreset($this->createBuilderForBundles($presets, [$plugin]), 'acme-teaser'));
        // A theme that restyles the block without a preset of its own leaves the plugin's preset in place.
        static::assertSame('AcmePlugin:CmsBlockAcmeTeaser', $this->builtPreset($this->createBuilderForBundles(['AcmePlugin:CmsBlockAcmeTeaser'], [$plugin, $theme]), 'acme-teaser'));
    }

    public function testUsesThePresetOfTheAppWhoseTemplateDefinesTheBlockOfItsCmsXml(): void
    {
        $this->loadAppsFromDir(self::FIXTURES . '/Apps');
        static::getContainer()->get(CurrentNamespaceHierarchy::class)->reset();
        static::getContainer()->get(EntityTemplateLoader::class)->reset();

        $builder = $this->createBuilder(
            ['AcmeCmsApp:CmsBlockAcmeAppTeaserComponent', 'OtherApp:CmsBlockAcmeAppTeaserComponent'],
            static::getContainer()->get('twig'),
            static::getContainer()->get(CurrentNamespaceHierarchy::class),
        );

        static::assertSame('AcmeCmsApp:CmsBlockAcmeAppTeaserComponent', $this->builtPreset($builder, 'acme-app-teaser-component'));
    }

    public function testUsesThePresetOfTheAppWhoseAppRendererOverrideDefinesItsAdminExtensionSdkBlock(): void
    {
        $this->loadAppsFromDir(self::FIXTURES . '/Apps');
        static::getContainer()->get(CurrentNamespaceHierarchy::class)->reset();
        static::getContainer()->get(EntityTemplateLoader::class)->reset();

        $builder = $this->createBuilder(
            ['AcmeCmsApp:CmsBlockAcmeSdkTeaser', 'AcmeCmsApp:CmsBlockAcmeSdkOther', 'OtherApp:CmsBlockAcmeSdkTeaser'],
            static::getContainer()->get('twig'),
            static::getContainer()->get(CurrentNamespaceHierarchy::class),
        );

        static::assertSame('AcmeCmsApp:CmsBlockAcmeSdkTeaser', $this->presetName($builder->build('acme-sdk-teaser', [], true)));
        // The app's override defines no Twig block for this one, so the storefront renders its default layout.
        static::assertNull($builder->build('acme-sdk-other', [], true));
    }

    /**
     * @param list<string> $presetIds
     * @param list<BundleFixture> $bundles
     */
    private function createBuilderForBundles(array $presetIds, array $bundles): CmsBlockPresetBuilder
    {
        $loader = new FilesystemLoader();
        foreach ($bundles as $bundle) {
            $loader->addPath($bundle->getPath() . '/Resources/views', $bundle->getName());
        }
        $kernel = static::createStub(Kernel::class);
        $kernel->method('getBundles')->willReturn($bundles);
        $hierarchy = new CurrentNamespaceHierarchy(
            new NamespaceHierarchyBuilder([new BundleHierarchyBuilder($kernel, static::getContainer()->get(Connection::class))]),
            static::createStub(TemplateScopeDetector::class),
        );

        return $this->createBuilder($presetIds, new Environment($loader), $hierarchy);
    }

    /**
     * @param list<string> $presetIds each preset holds one text element named after the preset by a property
     */
    private function createBuilder(array $presetIds, Environment $twig, CurrentNamespaceHierarchy $hierarchy): CmsBlockPresetBuilder
    {
        $payloads = [];
        foreach ($presetIds as $presetId) {
            $payloads[$presetId] = [['component' => 'Sw:Content:Text', 'properties' => ['name' => $presetId]]];
        }

        $presets = static::createStub(AbstractContentSystemLayoutPresetRegistry::class);
        $presets->method('has')->willReturnCallback(static fn (string $id): bool => isset($payloads[$id]));
        $presets->method('get')->willReturnCallback(static fn (string $id): ContentSystemLayoutPresetSpecification => new ContentSystemLayoutPresetSpecification($id, $id, null, null, $payloads[$id]));

        return new CmsBlockPresetBuilder($presets, new LayoutPresetNameResolver(), $twig, $hierarchy, static::getContainer()->get(ContentSystemBindingSpecificationRegistry::class));
    }

    /**
     * @param list<CmsMigrationNode>|null $layout
     */
    private function presetName(?array $layout): ?string
    {
        $name = $layout[0]->properties['name'] ?? null;

        return \is_string($name) ? $name : null;
    }

    private function builtPreset(CmsBlockPresetBuilder $builder, string $blockType): ?string
    {
        return $this->presetName($builder->build($blockType, []));
    }
}
