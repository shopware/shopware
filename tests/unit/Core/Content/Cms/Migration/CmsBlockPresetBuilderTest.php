<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Migration\CmsBlockPresetBuilder;
use Shopware\Core\Content\Cms\Migration\CmsMigrationNode;
use Shopware\Core\Framework\Adapter\Twig\NamespaceHierarchy\CurrentNamespaceHierarchy;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Binding\Specification\BindingSpecification;
use Shopware\Core\Framework\ContentSystem\Binding\Specification\LoaderBinding;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Loader\LayoutPresetNameResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\AbstractContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Specification\ContentSystemLayoutPresetSpecification;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsBlockPresetBuilder::class)]
class CmsBlockPresetBuilderTest extends TestCase
{
    public function testReturnsNullForABlockWithoutPreset(): void
    {
        static::assertNull($this->createBuilder([])->build('text-two-column', [$this->text('a')]));
        static::assertNull($this->createBuilder([])->build('Acme_Block', [$this->text('a')]));
    }

    public function testLooksUpThePresetOfABlockTypeInCamelOrSnakeCaseByItsDashedName(): void
    {
        $builder = $this->createBuilder(['Sw:CmsBlockImageTextRow' => [$this->container([$this->presetText('text')])]]);

        static::assertNotNull($builder->build('ImageTextRow', [$this->text('a')]));
        static::assertNotNull($builder->build('image_text_row', [$this->text('a')]));
    }

    public function testFillsThePresetElementOfTheSameComponentAndKeepsItsSettingsAndFiller(): void
    {
        $builder = $this->createBuilder(['Sw:CmsBlockImageTextRow' => [
            $this->container([
                $this->container([
                    ['component' => 'Sw:Media:Image', 'style' => ['justify-self' => ['lg' => 'center']]],
                    ['component' => 'Sw:Content:Text', 'properties' => ['text' => ['en' => 'Lorem']]],
                ]),
                $this->container([
                    ['component' => 'Sw:Content:Text', 'properties' => ['text' => ['en' => 'Filler']]],
                ]),
            ]),
        ]]);

        $layout = $builder->build('image-text-row', [
            new CmsMigrationNode('Sw:Media:Image', ['mediaId' => 'media-1'], id: 'migrated-image'),
            $this->text('Hello'),
        ]);

        static::assertNotNull($layout);
        [$first, $second] = $layout[0]->slots['content'];
        static::assertSame(
            ['id' => 'migrated-image', 'component' => 'Sw:Media:Image', 'properties' => ['mediaId' => 'media-1'], 'style' => ['justify-self' => ['lg' => 'center']]],
            $first->slots['content'][0]->toArray(),
        );
        static::assertSame(['en' => 'Hello'], $first->slots['content'][1]->properties['text']);
        static::assertSame(['en' => 'Filler'], $second->slots['content'][0]->properties['text']);
    }

    public function testKeepsTheChildrenOfAPresetElementTheSlotGivesNone(): void
    {
        $builder = $this->createBuilder(['Sw:CmsBlockImageTextRow' => [
            $this->container([
                ['component' => 'Sw:Tabs:Panel', 'slots' => ['content' => [$this->presetText('Filler')]]],
            ]),
        ]]);

        $layout = $builder->build('image-text-row', [new CmsMigrationNode('Sw:Tabs:Panel', id: 'migrated-tabs')]);

        static::assertNotNull($layout);
        $tabs = $layout[0]->slots['content'][0];
        static::assertSame('migrated-tabs', $tabs->id);
        static::assertSame(['Filler'], $this->names($tabs->slots['content']));
    }

    public function testFillsTheNextUnfilledElementOfTheSlotsComponentAtAnyDepth(): void
    {
        $builder = $this->createBuilder(['Sw:CmsBlockImageTextRow' => [
            $this->container([$this->container([$this->container([$this->presetImage('first-image')])])]),
            $this->presetText('text'),
            $this->container([$this->presetImage('second-image')]),
        ]]);

        $layout = $builder->build('image-text-row', [
            new CmsMigrationNode('Sw:Media:Image', id: 'migrated-first-image'),
            $this->text('Hello'),
            new CmsMigrationNode('Sw:Media:Image', id: 'migrated-second-image'),
        ]);

        static::assertNotNull($layout);
        static::assertSame('migrated-first-image', $layout[0]->slots['content'][0]->slots['content'][0]->slots['content'][0]->id);
        static::assertSame('text-Hello', $layout[1]->id);
        static::assertSame('migrated-second-image', $layout[2]->slots['content'][0]->id);
    }

    public function testUsesNoPresetWithoutAnElementOfASlotsComponent(): void
    {
        $builder = $this->createBuilder(['Sw:CmsBlockImageTextRow' => [
            $this->container([$this->presetImage('image'), $this->presetText('text')]),
        ]]);

        static::assertNull($builder->build('image-text-row', [new CmsMigrationNode('Sw:Media:YouTube'), $this->text('Hello')]));
    }

    public function testReplacesAWholePresetPartOfTheSameComponentInsteadOfTheContainerAroundIt(): void
    {
        $builder = $this->createBuilder(['Sw:CmsBlockGalleryBuybox' => [
            $this->container([
                ['component' => 'Sw:Media:Gallery'],
                $this->container([['component' => 'Sw:Product:PriceDisplay']]),
            ]),
        ]]);
        $buyBox = CmsMigrationNode::container([new CmsMigrationNode('Sw:Product:PriceDisplay', id: 'migrated-price')], ['name' => 'migrated-buy-box']);

        $layout = $builder->build('gallery-buybox', [new CmsMigrationNode('Sw:Media:Gallery', id: 'migrated-gallery'), $buyBox]);

        static::assertNotNull($layout);
        static::assertCount(1, $layout);
        static::assertSame(['migrated-gallery', 'migrated-buy-box'], $this->names($layout[0]->slots['content']));
        static::assertSame('migrated-price', $layout[0]->slots['content'][1]->slots['content'][0]->id);
    }

    public function testUsesNoPresetForAContainerThatResemblesNoPresetPart(): void
    {
        $builder = $this->createBuilder(['Sw:CmsBlockImageTextRow' => [
            $this->container([
                $this->container([$this->presetImage('image'), $this->presetText('text')]),
                $this->container([$this->presetImage('other-image'), $this->presetText('other-text')]),
            ]),
        ]]);
        $buyBox = CmsMigrationNode::container([new CmsMigrationNode('Sw:Product:PriceDisplay')]);

        static::assertNull($builder->build('image-text-row', [$buyBox, $this->text('Hello')]));
    }

    public function testDropsThePresetMappingOfAPropertyTheSlotSetsAValueFor(): void
    {
        $mapping = ['source' => ['type' => 'root', 'id' => 'product', 'path' => 'media']];
        $builder = $this->createBuilder(['Sw:CmsBlockGalleryBuybox' => [
            $this->container([
                ['component' => 'Sw:Media:Gallery', 'acceptsContext' => ['mediaItems' => $mapping, 'other' => $mapping]],
                ['component' => 'Sw:Media:Gallery', 'acceptsContext' => ['mediaItems' => $mapping]],
            ]),
        ]]);

        $layout = $builder->build('gallery-buybox', [
            new CmsMigrationNode('Sw:Media:Gallery', ['mediaIds' => ['media-1']]),
            new CmsMigrationNode('Sw:Media:Gallery', ['acmeIds' => ['media-2']]),
        ]);

        static::assertNotNull($layout);
        [$ownImages, $noImages] = $layout[0]->slots['content'];
        // Only the default binding tells where a property's value is stored.
        static::assertSame(['other' => $mapping], $ownImages->acceptsContext);
        static::assertSame(['mediaItems' => $mapping], $noImages->acceptsContext);
    }

    public function testUsesNoPresetWithFewerElementsOfAComponentThanTheBlockHasSlots(): void
    {
        $builder = $this->createBuilder(['Sw:CmsBlockTextTeaserSection' => [
            $this->container([$this->presetText('text')]),
        ]]);

        static::assertNull($builder->build('text-teaser-section', [$this->text('First'), $this->text('Second')]));
    }

    public function testUsesOnlyTheCorePresetForABlockWithoutPluginOrAppTemplate(): void
    {
        $core = [$this->container([$this->presetText('core-text')])];
        $plugin = [$this->container([$this->presetText('plugin-text')])];

        $core = $this->createBuilder(['Sw:CmsBlockImageTextRow' => $core, 'AcmeTheme:CmsBlockImageTextRow' => $plugin], ['AcmeTheme', 'Storefront'])->build('image-text-row', []);
        $withoutTemplate = $this->createBuilder(['AcmePlugin:CmsBlockAcmeTeaser' => $plugin])->build('acme-teaser', []);

        static::assertNotNull($core);
        static::assertSame(['core-text'], $this->names($core[0]->slots['content']));
        static::assertNull($withoutTemplate);
    }

    public function testUsesThePresetOfTheExtensionWhoseTemplateTheStorefrontUsesForTheBlock(): void
    {
        $used = [$this->container([$this->presetText('used-text')])];
        $other = [$this->container([$this->presetText('other-text')])];

        $layout = $this->createBuilder(
            ['AcmeTheme:CmsBlockAcmeTeaser' => $used, 'AcmePlugin:CmsBlockAcmeTeaser' => $other, 'OtherPlugin:CmsBlockAcmeTeaser' => $other],
            ['AcmeTheme', 'AcmePlugin'],
        )->build('acme-teaser', []);

        static::assertNotNull($layout);
        static::assertSame(['used-text'], $this->names($layout[0]->slots['content']));
    }

    public function testUsesThePresetOfTheNextExtensionWithTheTemplateWhenTheFirstShipsNone(): void
    {
        $plugin = [$this->container([$this->presetText('plugin-text')])];

        // The theme restyles the plugin's block but ships no preset for it.
        $layout = $this->createBuilder(['AcmePlugin:CmsBlockAcmeTeaser' => $plugin], ['AcmeTheme', 'AcmePlugin'])->build('acme-teaser', []);

        static::assertNotNull($layout);
        static::assertSame(['plugin-text'], $this->names($layout[0]->slots['content']));
    }

    public function testUsesThePresetOfTheAppWhoseAppRendererOverrideDefinesAnAdminExtensionSdkBlock(): void
    {
        $app = [$this->container([$this->presetText('app-text')])];
        $other = [$this->container([$this->presetText('other-text')])];
        $appRenderer = [
            '@OtherApp/storefront/block/cms-block-app-renderer.html.twig' => '{% block block_app_renderer_other_block %}{% endblock %}',
            '@AcmeApp/storefront/block/cms-block-app-renderer.html.twig' => '{% block block_app_renderer_acme_sdk_teaser %}{% endblock %}',
        ];

        $layout = $this->createBuilder(
            ['AcmeApp:CmsBlockAcmeSdkTeaser' => $app, 'OtherApp:CmsBlockAcmeSdkTeaser' => $other],
            ['OtherApp', 'AcmeApp'],
            $appRenderer,
        )->build('acme-sdk-teaser', [], true);

        static::assertNotNull($layout);
        static::assertSame(['app-text'], $this->names($layout[0]->slots['content']));
    }

    public function testGivesAnAdminExtensionSdkBlockWithoutOwnRenderingNoPreset(): void
    {
        $preset = [$this->container([$this->presetText('text')])];
        $appRenderer = ['@AcmeApp/storefront/block/cms-block-app-renderer.html.twig' => '{% block block_app_renderer_other_block %}{% endblock %}'];

        // The storefront renders the block with its default layout, so neither the app's nor a core preset of the name applies.
        $builder = $this->createBuilder(['AcmeApp:CmsBlockAcmeSdkTeaser' => $preset, 'Sw:CmsBlockTextTeaserSection' => $preset], ['AcmeApp'], $appRenderer);

        static::assertNull($builder->build('acme-sdk-teaser', [], true));
        static::assertNull($builder->build('text-teaser-section', [], true));
    }

    public function testUsesNoOtherPresetWhenTheExtensionThatDefinesTheBlockShipsNone(): void
    {
        $other = [$this->container([$this->presetText('other-text')])];

        static::assertNull($this->createBuilder(['OtherPlugin:CmsBlockAcmeTeaser' => $other], ['AcmePlugin'])->build('acme-teaser', []));
    }

    public function testRoutesAnAliasedBlockToTheExistingPreset(): void
    {
        $builder = $this->createBuilder(['Sw:CmsBlockImageTextRow' => [$this->container([$this->presetText('text')])]]);

        $layout = $builder->build('image-text-bubble', [$this->text('Hello')]);

        static::assertNotNull($layout);
        static::assertSame(['en' => 'Hello'], $layout[0]->slots['content'][0]->properties['text']);
    }

    /**
     * @param array<string, list<array<string, mixed>>> $payloads the encoded preset payloads, keyed by preset id
     * @param list<string> $templateNamespaces the namespaces with the block's storefront template, the winning one first
     * @param array<string, string> $appRendererTemplates the app renderer overrides, keyed by template name
     */
    private function createBuilder(array $payloads, array $templateNamespaces = [], array $appRendererTemplates = []): CmsBlockPresetBuilder
    {
        $presets = static::createStub(AbstractContentSystemLayoutPresetRegistry::class);
        $presets->method('has')->willReturnCallback(static fn (string $id): bool => isset($payloads[$id]));
        $presets->method('get')->willReturnCallback(static fn (string $id): ContentSystemLayoutPresetSpecification => new ContentSystemLayoutPresetSpecification($id, $id, null, null, $payloads[$id]));

        // Each namespace ships a template for every block; they are listed as the hierarchy lists them, the winning one first.
        $templates = $appRendererTemplates;
        foreach ($templateNamespaces as $namespace) {
            foreach (['acme-teaser', 'image-text-row', 'text-teaser-section', 'gallery-buybox', 'image-text-bubble'] as $blockType) {
                $templates['@' . $namespace . '/storefront/block/cms-block-' . $blockType . '.html.twig'] = '';
            }
        }
        $hierarchy = static::createStub(CurrentNamespaceHierarchy::class);
        $hierarchy->method('get')->willReturn(array_fill_keys($templateNamespaces, 0));

        // The gallery's default binding stores its images under `mediaIds` for the property `mediaItems`.
        $bindings = static::createStub(AbstractContentSystemBindingSpecificationRegistry::class);
        $bindings->method('all')->willReturn([
            new BindingSpecification('Sw:Media:Gallery', 'Sw:Media:Gallery', 'Gallery', ['mediaItems' => new LoaderBinding('entity', ['property' => 'mediaIds'])], [], 'core'),
            new BindingSpecification('Acme:Gallery', 'Sw:Media:Gallery', 'Acme', ['mediaItems' => new LoaderBinding('entity', ['property' => 'acmeIds'])], [], 'core'),
        ]);

        return new CmsBlockPresetBuilder($presets, new LayoutPresetNameResolver(), new Environment(new ArrayLoader($templates)), $hierarchy, $bindings);
    }

    /**
     * A preset element gets a new id, so the tests name it by a property, as they do a migrated container; any other
     * migrated slot keeps its id.
     *
     * @param list<CmsMigrationNode> $nodes
     *
     * @return list<string>
     */
    private function names(array $nodes): array
    {
        return array_map(
            static fn (CmsMigrationNode $node): string => Uuid::isValid($node->id) ? (string) ($node->properties['name'] ?? '') : $node->id,
            $nodes,
        );
    }

    /**
     * @param list<array<string, mixed>> $children
     *
     * @return array<string, mixed>
     */
    private function container(array $children): array
    {
        return ['component' => CmsMigrationNode::CONTAINER, 'slots' => ['content' => $children]];
    }

    /**
     * @return array<string, mixed>
     */
    private function presetImage(string $name): array
    {
        return ['component' => 'Sw:Media:Image', 'properties' => ['name' => $name]];
    }

    /**
     * @return array<string, mixed>
     */
    private function presetText(string $name): array
    {
        return ['component' => 'Sw:Content:Text', 'properties' => ['name' => $name]];
    }

    private function text(string $text): CmsMigrationNode
    {
        return new CmsMigrationNode('Sw:Content:Text', ['text' => ['en' => $text]], id: 'text-' . $text);
    }
}
