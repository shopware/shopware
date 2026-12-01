<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Rendering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Cache\RenderingCacheContext;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextPathResolver;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextType;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\AbstractContentDataLoader;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\AbstractContentDataLoaderConfigSerializer;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ConfigCanonicalizer;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ConfigKeyKind;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ConfigKeySpecification;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ContentDataLoaderResult;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderProvider;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\LoaderConfigSpecification;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\LoaderInputResolver;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\LoaderInputs;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\Distribution\BroadcastDistributionConfig;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\Distribution\KeyedDistributionConfig;
use Shopware\Core\Framework\ContentSystem\Layout\Element\DataRequirement\DataRequirement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\Scaffolding\VirtualRootWrapper;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\CopilotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingExpander;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingInterpolator;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingMetadata;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingToken;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingTokenParser;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingCandidate;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingConsumers;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingRuntimeResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceResolution;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceResolutionContext;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\AbstractContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\ContentSystem\Output\Index\LoaderValueIdentityFactory;
use Shopware\Core\Framework\ContentSystem\Output\Index\ValueFingerprinter;
use Shopware\Core\Framework\ContentSystem\Rendering\ContextDeliveryResolver;
use Shopware\Core\Framework\ContentSystem\Rendering\ContextDistributor;
use Shopware\Core\Framework\ContentSystem\Rendering\ElementDataResolver;
use Shopware\Core\Framework\ContentSystem\Rendering\ElementLowering;
use Shopware\Core\Framework\ContentSystem\Rendering\RenderedElement;
use Shopware\Core\Framework\ContentSystem\Rendering\RenderedElementFactory;
use Shopware\Core\Framework\ContentSystem\Rendering\RenderedTreeFactory;
use Shopware\Core\Framework\ContentSystem\RenderingMode;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\ContentSystem\ContentSystemElementTypeSpecificationBuilder;
use Shopware\Core\Test\Stub\ContentSystem\MappingTestFactory;
use Shopware\Core\Test\Stub\ContentSystem\StoredElementBuilder;
use Shopware\Core\Test\Stub\ContentSystem\StubLoaderConfig;
use Shopware\Core\Test\Stub\ContentSystem\StubLoaderConfigSerializer;
use Shopware\Core\Test\Stub\ContentSystem\StubPathStruct;
use Shopware\Core\Test\Stub\ContentSystem\StubStruct;
use Shopware\Core\Test\Stub\ContentSystem\TestMappingCandidateRegistry;
use Shopware\Core\Test\Stub\ContentSystem\TestNavigationShapedLoaderConfig;
use Shopware\Core\Test\Stub\ContentSystem\TestNavigationShapedLoaderConfigSerializer;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;

/**
 * The collaborator chain is real below the loader seam: a real `ElementDataResolver` over a real
 * `LoaderInputResolver`, a real `ContextDeliveryResolver` over a real `ContextDistributor`, and a real
 * `RenderedTreeFactory` over a real `RenderedElementFactory`. Only the data loader and the element type
 * registry are doubles, so what the rendered tree carries is what the three layers actually produced.
 *
 * @internal
 */
#[Package('framework')]
#[CoversClass(ElementLowering::class)]
class ElementLoweringTest extends TestCase
{
    public function testUncacheableRenderingSharesTheCallersContextAcrossMappings(): void
    {
        $candidate = new MappingCandidate('product.name', 'Product name', '', 'basic', 'string');
        $candidates = $this->createPartialMock(AbstractContentSystemMappingCandidateRegistry::class, ['getDecorated', 'forRootSource', 'cacheTagsForMapping', 'reset', 'resolveAdmittedSource']);
        $candidates->method('forRootSource')->willReturn(['product.name' => $candidate]);
        $cacheContext = new RenderingCacheContext();
        $cacheContext->disable();
        $cacheContext->addTags(['existing-dependency']);
        $candidates->expects($this->exactly(2))->method('resolveAdmittedSource')->willReturnCallback(
            static function (string $rootSource, MappingSourceReference $source, MappingSourceResolutionContext $context) use ($cacheContext): MappingSourceResolution {
                static::assertSame($cacheContext, $context->cacheContext);
                static::assertTrue($context->cacheContext->isDisabled());
                $context->cacheContext->addTags(['provider-' . $context->element->id]);

                return MappingSourceResolution::resolved('Shirt');
            },
        );
        $candidates->method('cacheTagsForMapping')->willReturnMap([
            ['product', 'product.name', []],
            ['product', 'product.customFields.withdrawn', ['custom-field-metadata']],
        ]);
        $wholeField = StoredElementBuilder::create('Sw:MappedText', 'whole-field')
            ->withConsumer('text', ContextType::Single, scope: ConsumerScope::Root, source: $candidate->source)
            ->build();
        $text = 'Hello {{map:product.name}}';
        $inline = StoredElementBuilder::create('Sw:InlineProvider', 'inline')->withProperty('text', $text)->build();
        $unavailable = StoredElementBuilder::create('Sw:MappedText', 'unavailable')
            ->withConsumer('text', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::root('product', 'customFields.withdrawn'))
            ->build();
        $loader = $this->loader();
        $loader->expects($this->never())->method('load');

        $result = $this->lowering($loader, candidates: $candidates)->lower(
            [$wholeField, $inline, $unavailable],
            RenderingMode::FULL,
            Generator::generateSalesChannelContext(),
            new Request(),
            $cacheContext,
            [],
            virtualRoot: null,
            rootSource: 'product',
            inlineMappings: new InlineMappingMetadata([
                'inline' => ['text' => (new InlineMappingTokenParser())->parse($text)],
            ]),
        );

        static::assertSame(['text' => 'Shirt'], $result->tree[0]->properties);
        static::assertSame(['text' => 'Hello Shirt'], $result->tree[1]->properties);
        static::assertSame([], $result->tree[2]->properties);
        static::assertTrue($cacheContext->isDisabled());
        static::assertEqualsCanonicalizing([
            'existing-dependency', 'provider-whole-field', 'provider-inline', 'custom-field-metadata',
        ], $cacheContext->getTags());
    }

    public function testInlineProviderDistributesExpandedTextAfterAllLoading(): void
    {
        $text = 'Hello {{map:product.name}}';
        $child = StoredElementBuilder::create('Sw:Box', 'child-1')
            ->withConsumer('text', ContextType::Single)
            ->build();
        $parent = StoredElementBuilder::create('Sw:InlineProvider', 'parent-1')
            ->withProperty('text', $text)
            ->withDataRequirement('settings', 'entity', new StubLoaderConfig())
            ->withProvider('text', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$child])
            ->build();
        $settings = new StubStruct();
        $product = new StubStruct();
        $loader = $this->loader();
        $loader->expects($this->exactly(2))->method('load')->willReturnOnConsecutiveCalls(
            ContentDataLoaderResult::cached($settings),
            ContentDataLoaderResult::cached($product),
        );
        $candidate = new MappingCandidate('product.name', 'Product name', '', 'basic', 'string');
        $candidates = $this->createPartialMock(AbstractContentSystemMappingCandidateRegistry::class, ['getDecorated', 'forRootSource', 'cacheTagsForMapping', 'reset', 'resolveAdmittedSource']);
        $candidates->method('forRootSource')->willReturn(['product.name' => $candidate]);
        $candidates->expects($this->once())->method('resolveAdmittedSource')->willReturnCallback(
            static function (string $rootSource, MappingSourceReference $source, MappingSourceResolutionContext $context) use ($settings, $product): MappingSourceResolution {
                static::assertSame('product', $rootSource);
                static::assertSame(['settings' => $settings], $context->loaderValues);
                static::assertSame(['product' => $product], $context->rootValues);

                return MappingSourceResolution::resolved('Shoe & {{map:product.stock}}');
            },
        );

        $result = $this->lowering($loader, candidates: $candidates)->lower(
            [$parent],
            RenderingMode::FULL,
            Generator::generateSalesChannelContext(),
            new Request(),
            new RenderingCacheContext(),
            [new DataRequirement('product', 'entity', new StubLoaderConfig())],
            $this->virtualRoot($parent),
            rootSource: 'product',
            inlineMappings: new InlineMappingMetadata([
                'parent-1' => ['text' => (new InlineMappingTokenParser())->parse($text)],
            ]),
        );

        $expected = 'Hello Shoe &amp; {{map:product.stock}}';
        static::assertSame($expected, $result->tree[0]->properties['text']);
        static::assertSame(['text' => $expected], $result->tree[0]->slots['main'][0]->properties);
        static::assertSame($text, $parent->property('text')?->asString());
        static::assertNull($child->property('text'));
    }

    #[TestDox('expands a text with an item token once per item of the loaded collection, root tokens included, against one budget')]
    public function testItemTokenTextIsExpandedPerItemAfterLoadingWithoutConsumingAPageRequirement(): void
    {
        $authored = '{{map:category.name}}: {{map:item@product.name}}';
        $text = StoredElementBuilder::create('Sw:Content:Text', 'text-1')->withProperty('text', $authored)->build();
        $listing = StoredElementBuilder::create('Sw:Listing', 'listing-1')
            ->withDataRequirement('products', 'entity', new StubLoaderConfig())
            ->withSlot('card', [$text])
            ->build();
        $wrapper = $this->virtualRoot($listing);
        $loader = $this->loader();
        $loader->expects($this->exactly(2))->method('load')->willReturnOnConsecutiveCalls(
            ContentDataLoaderResult::cached(new ArrayStruct([new StubPathStruct(name: 'Shirt'), new StubPathStruct(name: 'Shoe & Sock')])),
            ContentDataLoaderResult::cached(new StubPathStruct(name: 'Clothing')),
        );
        $candidates = new TestMappingCandidateRegistry(
            candidates: static fn (string $rootSource): array => [
                $rootSource . '.name' => new MappingCandidate($rootSource . '.name', 'Name', '', 'basic', 'string'),
            ],
            resolution: static function (string $rootSource, MappingSourceReference $source, MappingSourceResolutionContext $context): MappingSourceResolution {
                $value = $context->rootValues[$source->id] ?? null;

                return $value instanceof StubPathStruct ? MappingSourceResolution::resolved($value->name) : MappingSourceResolution::noValue();
            },
        );

        $result = $this->lowering($loader, candidates: $candidates)->lower(
            [$wrapper],
            RenderingMode::FULL,
            Generator::generateSalesChannelContext(),
            new Request(),
            new RenderingCacheContext(),
            [
                new DataRequirement('category', 'entity', new StubLoaderConfig()),
                new DataRequirement('product', 'entity', new StubLoaderConfig()),
            ],
            $wrapper,
            rootSource: 'category',
            inlineMappings: new InlineMappingMetadata([
                'text-1' => ['text' => (new InlineMappingTokenParser())->parse($authored)],
            ]),
        );

        $renderedText = $result->tree[0]->slots['__page_roots__'][0]->slots['card'][0];
        static::assertSame([], $renderedText->properties);
        static::assertSame([['text' => 'Clothing: Shirt'], ['text' => 'Clothing: Shoe &amp; Sock']], $renderedText->itemProperties);
        static::assertSame($authored, $text->property('text')?->asString());
    }

    public function testKeyedDistributionUsesTheExpandedChildKey(): void
    {
        $text = '{{map:product.name}}';
        $child = StoredElementBuilder::create('Sw:InlineSelector', 'child-1')
            ->withProperty('data_key', $text)
            ->withConsumer('items', ContextType::Single)
            ->build();
        $parent = StoredElementBuilder::create('Sw:Section', 'parent-1')
            ->withProperty('items', ['blue' => 'Selected item', $text => 'Wrong literal selection'])
            ->withProvider('items', KeyedDistributionConfig::simple())
            ->withSlot('main', [$child])
            ->build();
        $candidate = new MappingCandidate('product.name', 'Product name', '', 'basic', 'string');
        $candidates = $this->createPartialMock(AbstractContentSystemMappingCandidateRegistry::class, ['getDecorated', 'forRootSource', 'cacheTagsForMapping', 'reset', 'resolveAdmittedSource']);
        $candidates->method('forRootSource')->willReturn(['product.name' => $candidate]);
        $candidates->expects($this->once())->method('resolveAdmittedSource')->willReturn(MappingSourceResolution::resolved('blue'));
        $loader = $this->loader();
        $loader->expects($this->never())->method('load');

        $result = $this->lowering($loader, candidates: $candidates)->lower(
            [$parent],
            RenderingMode::FULL,
            Generator::generateSalesChannelContext(),
            new Request(),
            new RenderingCacheContext(),
            [],
            virtualRoot: null,
            rootSource: 'product',
            inlineMappings: new InlineMappingMetadata([
                'child-1' => ['data_key' => (new InlineMappingTokenParser())->parse($text)],
            ]),
        );

        static::assertSame(['data_key' => 'blue', 'items' => 'Selected item'], $result->tree[0]->slots['main'][0]->properties);
        static::assertSame($text, $child->property('data_key')?->asString());
    }

    public function testInlineProviderRemovesUnboundTokensBeforeDistribution(): void
    {
        $text = 'Hello {{map:product.name}}';
        $child = StoredElementBuilder::create('Sw:Box', 'child-1')
            ->withConsumer('text', ContextType::Single)
            ->build();
        $parent = StoredElementBuilder::create('Sw:InlineProvider', 'parent-1')
            ->withProperty('text', $text)
            ->withProvider('text', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$child])
            ->build();
        $loader = $this->loader();
        $loader->expects($this->never())->method('load');

        $tree = $this->lower(
            $loader,
            [$parent],
            inlineMappings: new InlineMappingMetadata([
                'parent-1' => ['text' => (new InlineMappingTokenParser())->parse($text)],
            ]),
        );

        static::assertSame('Hello ', $tree[0]->properties['text']);
        static::assertSame(['text' => 'Hello '], $tree[0]->slots['main'][0]->properties);
    }

    /**
     * @param array<string, mixed> $expectedWholeField
     */
    /**
     * @param array<string, mixed> $expectedWholeField
     */
    #[DataProvider('mappingOutputProvider')]
    public function testWholeFieldMappingOutput(MappingSourceResolution $resolution, string $path, string $valueType, string $component, string|int|float|bool $fallback, array $expectedWholeField, string $_expectedInline): void
    {
        $source = MappingSourceReference::fromRootPath($path);
        $candidate = new MappingCandidate($path, 'Value', '', 'basic', $valueType, source: $source);
        $candidates = $this->createPartialMock(AbstractContentSystemMappingCandidateRegistry::class, ['getDecorated', 'forRootSource', 'cacheTagsForMapping', 'reset', 'resolveAdmittedSource']);
        $candidates->method('forRootSource')->willReturn([$path => $candidate]);
        $candidates->expects($this->once())->method('resolveAdmittedSource')->willReturn($resolution);
        $element = StoredElementBuilder::create($component, 'mapped-1')->withProperty('text', $fallback)
            ->withConsumer('text', ContextType::Single, scope: ConsumerScope::Root, source: $source)->build();

        $properties = $this->lowerMappingFixture($element, $candidates);

        static::assertSame($expectedWholeField, $properties);
    }

    /**
     * @param array<string, mixed> $_expectedWholeField
     */
    #[DataProvider('mappingOutputProvider')]
    public function testInlineMappingOutput(MappingSourceResolution $resolution, string $path, string $valueType, string $_component, string|int|float|bool $_fallback, array $_expectedWholeField, string $expectedInline): void
    {
        $candidate = new MappingCandidate($path, 'Value', '', 'basic', $valueType);
        $candidates = $this->createPartialMock(AbstractContentSystemMappingCandidateRegistry::class, ['getDecorated', 'forRootSource', 'cacheTagsForMapping', 'reset', 'resolveAdmittedSource']);
        $candidates->method('forRootSource')->willReturn([$path => $candidate]);
        $candidates->expects($this->once())->method('resolveAdmittedSource')->willReturn($resolution);
        $text = 'Hi {{map:' . $path . '}}!';
        $element = StoredElementBuilder::create('Sw:Content:Text', 'inline-1')->withProperty('text', $text)->build();

        $properties = $this->lowerMappingFixture($element, $candidates, ['inline-1' => ['text' => (new InlineMappingTokenParser())->parse($text)]]);

        static::assertSame(['text' => $expectedInline], $properties);
    }

    public function testWithdrawnWholeFieldMappingIsOmittedWithoutResolvingTheSource(): void
    {
        $candidates = $this->createPartialMock(AbstractContentSystemMappingCandidateRegistry::class, ['getDecorated', 'forRootSource', 'cacheTagsForMapping', 'reset', 'resolveAdmittedSource']);
        $candidates->method('forRootSource')->willReturn([]);
        $candidates->expects($this->never())->method('resolveAdmittedSource');
        $element = StoredElementBuilder::create('Sw:Content:Text', 'mapped-1')->withProperty('text', 'Fallback')
            ->withConsumer('text', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::root('product', 'name'))->build();

        static::assertSame([], $this->lowerMappingFixture($element, $candidates));
    }

    public function testWithdrawnInlineMappingIsOmittedWithoutResolvingTheSource(): void
    {
        $candidates = $this->createPartialMock(AbstractContentSystemMappingCandidateRegistry::class, ['getDecorated', 'forRootSource', 'cacheTagsForMapping', 'reset', 'resolveAdmittedSource']);
        $candidates->method('forRootSource')->willReturn([]);
        $candidates->expects($this->never())->method('resolveAdmittedSource');
        $text = 'Hi {{map:product.name}}!';
        $element = StoredElementBuilder::create('Sw:Content:Text', 'inline-1')->withProperty('text', $text)->build();

        static::assertSame(['text' => 'Hi !'], $this->lowerMappingFixture($element, $candidates, ['inline-1' => ['text' => (new InlineMappingTokenParser())->parse($text)]]));
    }

    /**
     * @return iterable<string, array{MappingSourceResolution, string, string, string, string|int|float|bool, array<string, mixed>, string}>
     */
    public static function mappingOutputProvider(): iterable
    {
        yield 'value' => [MappingSourceResolution::resolved('Shirt'), 'product.name', 'string', 'Sw:Content:Text', 'Fallback', ['text' => 'Shirt'], 'Hi Shirt!'];
        yield 'missing value' => [MappingSourceResolution::noValue(), 'product.name', 'string', 'Sw:Content:Text', 'Fallback', ['text' => 'Fallback'], 'Hi !'];
        yield 'empty string' => [MappingSourceResolution::resolved(''), 'product.name', 'string', 'Sw:Content:Text', 'Fallback', ['text' => 'Fallback'], 'Hi !'];
        yield 'explicit null' => [MappingSourceResolution::resolved(null), 'product.name', 'string', 'Sw:Content:Text', 'Fallback', ['text' => null], 'Hi !'];
        yield 'incompatible runtime value' => [MappingSourceResolution::resolved(42), 'product.name', 'string', 'Sw:Content:Text', 'Fallback', [], 'Hi !'];
        yield 'false is a value' => [MappingSourceResolution::resolved(false), 'product.active', 'boolean', 'Sw:MappedBoolean', true, ['text' => false], 'Hi 0!'];
        yield 'integer zero is a value' => [MappingSourceResolution::resolved(0), 'product.stock', 'integer', 'Sw:MappedInteger', 7, ['text' => 0], 'Hi 0!'];
        yield 'number zero is a value' => [MappingSourceResolution::resolved(0.0), 'product.price', 'number', 'Sw:MappedNumber', 1.0, ['text' => 0.0], 'Hi 0!'];
        yield 'inline escaping' => [MappingSourceResolution::resolved('<b>&"'), 'product.name', 'string', 'Sw:Content:Text', 'Fallback', ['text' => '<b>&"'], 'Hi &lt;b&gt;&amp;&quot;!'];
    }

    public function testUnknownInlineSourceDoesNotLoadDataOrDisableCaching(): void
    {
        $loader = $this->loader();
        $loader->expects($this->never())->method('load');
        $text = 'Message {{map:plugin:missing.value}}';
        $element = StoredElementBuilder::create('Sw:Content:Text', 'text-1')->withProperty('text', $text)->build();
        $cacheContext = new RenderingCacheContext();

        $rendered = $this->lowering($loader)->lower(
            [$element],
            RenderingMode::FULL,
            Generator::generateSalesChannelContext(),
            new Request(),
            $cacheContext,
            [],
            virtualRoot: null,
            rootSource: 'header',
            inlineMappings: new InlineMappingMetadata([
                'text-1' => ['text' => (new InlineMappingTokenParser())->parse($text)],
            ]),
        )->tree;

        static::assertSame(['text' => 'Message '], $rendered[0]->properties);
        static::assertFalse($cacheContext->isDisabled());
        static::assertSame([], $cacheContext->getTags());
    }

    /**
     * An effort-negative claim: the never-expectation is the behaviour under test, not decoration. A skeleton
     * is a structural answer, so neither the element's declared data requirement nor the page-level one may
     * reach a loader, and the rendered properties must stay empty rather than being filled from anywhere. The
     * page-level requirement and the wrapper are supplied in full precisely so the ambient path has
     * everything it needs and still must not run. The two cache facts are whole-value assertions because
     * absence is the claim: a run would disable the context on an uncacheable result and would leave a tag
     * behind, so either fact appearing proves a loader ran.
     */
    #[TestDox('renders structure with empty properties and leaves the cache context untouched in skeleton mode without running any loader')]
    public function testSkeletonModeRendersStructureWithoutRunningAnyLoader(): void
    {
        $loader = $this->loader();
        $loader->expects($this->never())->method('load');
        $cacheContext = new RenderingCacheContext();

        $lowered = $this->lowering($loader)->lower(
            [$this->rootOverRequiringChild()],
            RenderingMode::SKELETON,
            static::createStub(SalesChannelContext::class),
            new Request(),
            $cacheContext,
            [new DataRequirement('language', 'entity', new StubLoaderConfig())],
            $this->virtualRoot(),
            rootSource: null,
            inlineMappings: new InlineMappingMetadata(),
        );

        $tree = $lowered->tree;

        // A skeleton mints no properties, so it records no provenance either: there is nothing to file.
        static::assertSame([], $lowered->provenance);
        static::assertSame('root-1', $tree[0]->id);
        static::assertSame('Sw:Section', $tree[0]->component);
        static::assertSame([], $tree[0]->properties);
        static::assertSame(['main'], array_keys($tree[0]->slots));
        static::assertSame('child-1', $tree[0]->slots['main'][0]->id);
        static::assertSame('Sw:Product', $tree[0]->slots['main'][0]->component);
        static::assertSame([], $tree[0]->slots['main'][0]->properties);
        static::assertFalse($cacheContext->isDisabled());
        static::assertSame([], $cacheContext->getTags());
    }

    /**
     * The data walk descends: the requirement sits two levels below the root, so a walk that only visits the
     * roots resolves nothing and the grandchild renders an empty property map.
     */
    #[TestDox('resolves a data requirement held by an element below the roots in full mode')]
    public function testFullModeResolvesDataForAnElementBelowTheRoots(): void
    {
        $loaded = new StubStruct();
        $grandchild = StoredElementBuilder::create('Sw:Product', 'grandchild-1')
            ->withDataRequirement('product', 'entity', new StubLoaderConfig())
            ->build();
        $child = StoredElementBuilder::create('Sw:Section', 'child-1')
            ->withSlot('inner', [$grandchild])
            ->build();
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [$child])
            ->build();

        $tree = $this->lower($this->loaderReturning(ContentDataLoaderResult::cached($loaded)), [$root]);

        static::assertSame(
            ['product' => $loaded],
            $tree[0]->slots['main'][0]->slots['inner'][0]->properties
        );
    }

    /**
     * The ordering claim: loading completes over the whole forest before any distribution starts. The parent
     * stores no `product` of its own, so the only thing that can reach the child is the value the parent's
     * loader produced — and it is compared by identity, so no stored value could stand in for it. Compute the
     * deliveries before the loads and the parent distributes nothing, leaving the child's map empty.
     */
    #[TestDox('delivers a parent loader resolved value to its consuming child in full mode')]
    public function testFullModeDeliversAParentLoadedValueToItsConsumingChild(): void
    {
        $loaded = new StubStruct();
        $child = StoredElementBuilder::create('Sw:Box', 'child-1')
            ->withConsumer('product', ContextType::Single)
            ->build();
        $parent = StoredElementBuilder::create('Sw:Section', 'parent-1')
            ->withDataRequirement('product', 'entity', new StubLoaderConfig())
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$child])
            ->build();

        $tree = $this->lower($this->loaderReturning(ContentDataLoaderResult::cached($loaded)), [$parent]);

        static::assertSame(['product' => $loaded], $tree[0]->slots['main'][0]->properties);
    }

    /**
     * A required consumer with a dot path pulls a nested property off the value it is delivered, which needs
     * a Struct to traverse. A provider that hands over a bare scalar leaves the path unresolvable, and a
     * required consumer must fail rather than silently deliver null.
     */
    #[TestDox('throws when a required consumer resolves a dot path into a provided value that is not a struct')]
    public function testFullModeThrowsWhenRequiredConsumerPathIsUnresolvable(): void
    {
        $child = StoredElementBuilder::create('Sw:Box', 'child-1')
            ->withConsumer('product.manufacturer', ContextType::Single, required: true)
            ->build();
        $parent = StoredElementBuilder::create('Sw:Section', 'parent-1')
            ->withProperty('product', 'T-shirt')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$child])
            ->build();

        $this->expectExceptionObject(ContentSystemException::contextPathNotResolvable(
            'product.manufacturer',
            'child-1',
            'Context data is not a Struct instance'
        ));

        $this->lower($this->stubLoader(), [$parent]);
    }

    /**
     * The ambient path end to end at this seam: the page-level requirement belongs to no element, and the
     * consumer that receives it is three nodes below the wrapper with nothing wired in between. The
     * once-expectation is part of the claim rather than decoration — the delivered value alone cannot tell a
     * single ambient load from one ambient load plus a second run somewhere else.
     */
    #[TestDox('resolves a page-level data requirement exactly once and delivers it to a root-scoped consumer below')]
    public function testFullModeDeliversAPageLevelValueToARootScopedConsumer(): void
    {
        $pageData = new StubStruct();
        $loader = $this->loader();
        $loader->expects($this->once())
            ->method('load')
            ->willReturn(ContentDataLoaderResult::cached($pageData));

        $consumer = StoredElementBuilder::create('Sw:Box', 'child-1')
            ->withConsumer('language', ContextType::Single, scope: ConsumerScope::Root)
            ->build();
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [$consumer])
            ->build();
        $wrapper = $this->virtualRoot($root);

        // Fixture guard: nothing in the forest declares a data requirement or a provider, so the one load
        // and the one delivered value can only have come through the page-level requirement.
        static::assertSame([], $consumer->dataRequirements);
        static::assertSame([], $root->contextDefinitions->getAllProviders());
        static::assertSame([], $wrapper->dataRequirements);
        static::assertSame([], $wrapper->contextDefinitions->getAllProviders());

        $tree = $this->lower(
            $loader,
            [$wrapper],
            [new DataRequirement('language', 'entity', new StubLoaderConfig())],
            $wrapper
        );

        $delivered = $tree[0]->slots['__page_roots__'][0]->slots['main'][0];
        static::assertSame(['language' => $pageData], $delivered->properties);
        // The wrapper renders none of it: it declares no data requirement, so the ambient values filed under
        // its id reach the mint through no tier at all.
        static::assertSame([], $tree[0]->properties);
    }

    /**
     * The no-wrapper arm. A preparation subscriber can leave a forest the preparation refuses to wrap while
     * the specification still carries page-level requirements, and that combination must resolve nothing
     * rather than reaching for an element to dereference inputs against.
     */
    #[TestDox('runs no page-level loader when the preparation minted no wrapper')]
    public function testFullModeSkipsTheAmbientRunWithoutAWrapper(): void
    {
        $loader = $this->loader();
        $loader->expects($this->never())->method('load');

        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [
                StoredElementBuilder::create('Sw:Box', 'child-1')
                    ->withConsumer('language', ContextType::Single, scope: ConsumerScope::Root)
                    ->build(),
            ])
            ->build();

        $tree = $this->lower(
            $loader,
            [$root],
            [new DataRequirement('language', 'entity', new StubLoaderConfig())],
            null
        );

        static::assertSame([], $tree[0]->slots['main'][0]->properties);
    }

    /**
     * The wrapper-present arm: a page-level requirement no root-scoped consumer in the forest matches is
     * never loaded, so it runs no loader and leaves the cache context untouched. The forest carries a root
     * consumer for a different key, so the skip is per requirement key rather than all-or-nothing.
     */
    #[TestDox('runs no page-level loader and leaves the cache untouched when no consumer uses the requirement')]
    public function testFullModeSkipsAnUnconsumedPageLevelRequirement(): void
    {
        $loader = $this->loader();
        $loader->expects($this->never())->method('load');
        $cacheContext = new RenderingCacheContext();

        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [
                StoredElementBuilder::create('Sw:Box', 'child-1')
                    ->withConsumer('language', ContextType::Single, scope: ConsumerScope::Root)
                    ->build(),
            ])
            ->build();
        $wrapper = $this->virtualRoot($root);

        $this->lowering($loader)->lower(
            [$wrapper],
            RenderingMode::FULL,
            static::createStub(SalesChannelContext::class),
            new Request(),
            $cacheContext,
            [new DataRequirement('product', 'entity', new StubLoaderConfig())],
            $wrapper,
            rootSource: null,
            inlineMappings: new InlineMappingMetadata(),
        );

        static::assertFalse($cacheContext->isDisabled());
        static::assertSame([], $cacheContext->getTags());
    }

    /**
     * A dotted root-scoped consumer reads a path INTO a page value (`product.cover` off the `product`
     * requirement), so the requirement is consumed and must be loaded. Exact-key matching would drop it,
     * diverging from the delivery predicate — this guards against that regression.
     */
    #[TestDox('resolves a page-level requirement consumed only through a dotted root-scoped consumer')]
    public function testFullModeResolvesARequirementConsumedByADottedRootConsumer(): void
    {
        $loader = $this->loader();
        $loader->expects($this->once())
            ->method('load')
            ->willReturn(ContentDataLoaderResult::cached(new StubStruct()));

        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [
                StoredElementBuilder::create('Sw:Box', 'child-1')
                    ->withConsumer('product.cover', ContextType::Single, required: false, scope: ConsumerScope::Root)
                    ->build(),
            ])
            ->build();
        $wrapper = $this->virtualRoot($root);

        $this->lower(
            $loader,
            [$wrapper],
            [new DataRequirement('product', 'entity', new StubLoaderConfig())],
            $wrapper
        );
    }

    #[TestDox('resolves a page-level requirement referenced by an inline mapping token')]
    public function testFullModeResolvesARequirementConsumedByAnInlineMappingToken(): void
    {
        $loader = $this->loader();
        $loader->expects($this->once())
            ->method('load')
            ->willReturn(ContentDataLoaderResult::cached(new StubStruct()));

        $text = StoredElementBuilder::create('Sw:Content:Text', 'text-1')
            ->withProperty('text', '{{map:product.name}}')
            ->build();
        $wrapper = $this->virtualRoot($text);

        $this->lower(
            $loader,
            [$wrapper],
            [new DataRequirement('product', 'entity', new StubLoaderConfig())],
            $wrapper,
            new InlineMappingMetadata([
                'text-1' => [
                    'text' => (new InlineMappingTokenParser())->parse('{{map:product.name}}'),
                ],
            ]),
            'product',
        );
    }

    /**
     * The match must keep the dot boundary: a `productId` consumer is not reading a path into the `product`
     * requirement, so the requirement stays unconsumed and must not load. A plain prefix match would wrongly
     * pull it in.
     */
    #[TestDox('does not resolve a page-level requirement a root consumer only prefix-matches without the dot boundary')]
    public function testFullModeDoesNotResolveARequirementPrefixMatchedWithoutTheDotBoundary(): void
    {
        $loader = $this->loader();
        $loader->expects($this->never())->method('load');

        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [
                StoredElementBuilder::create('Sw:Box', 'child-1')
                    ->withConsumer('productId', ContextType::Single, scope: ConsumerScope::Root)
                    ->build(),
            ])
            ->build();
        $wrapper = $this->virtualRoot($root);

        $this->lower(
            $loader,
            [$wrapper],
            [new DataRequirement('product', 'entity', new StubLoaderConfig())],
            $wrapper
        );
    }

    /**
     * Only a root-scoped consumer marks a page-level requirement consumed. A parent-scoped consumer of the
     * same key takes its value off the parent chain, never the root-ambient map, so the requirement must not
     * load on its account.
     */
    #[TestDox('does not resolve a page-level requirement read only by a parent-scoped consumer')]
    public function testFullModeDoesNotResolveARequirementReadOnlyByAParentScopedConsumer(): void
    {
        $loader = $this->loader();
        $loader->expects($this->never())->method('load');

        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [
                StoredElementBuilder::create('Sw:Box', 'child-1')
                    ->withConsumer('product', ContextType::Single)
                    ->build(),
            ])
            ->build();
        $wrapper = $this->virtualRoot($root);

        $this->lower(
            $loader,
            [$wrapper],
            [new DataRequirement('product', 'entity', new StubLoaderConfig())],
            $wrapper
        );
    }

    #[TestDox('resolves a page-level requirement named by a root-scoped mapping')]
    public function testFullModeResolvesARequirementNamedByARootScopedMapping(): void
    {
        $loader = $this->loader();
        $loader->expects($this->once())->method('load')->willReturn(ContentDataLoaderResult::notFound());

        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [
                StoredElementBuilder::create('Sw:Box', 'child-1')
                    ->withConsumer('title', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::root('product', 'name'))
                    ->build(),
            ])
            ->build();
        $wrapper = $this->virtualRoot($root);

        $this->lower(
            $loader,
            [$wrapper],
            [new DataRequirement('product', 'entity', new StubLoaderConfig())],
            $wrapper
        );
    }

    #[TestDox('does not resolve a page-level requirement named only by an item-scoped mapping')]
    public function testFullModeDoesNotResolveARequirementNamedOnlyByAnItemScopedMapping(): void
    {
        $loader = $this->loader();
        $loader->expects($this->never())->method('load');

        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [
                StoredElementBuilder::create('Sw:Box', 'child-1')
                    ->withConsumer('title', ContextType::Single, scope: ConsumerScope::Item, source: MappingSourceReference::root('product', 'name'))
                    ->build(),
            ])
            ->build();
        $wrapper = $this->virtualRoot($root);

        $this->lower(
            $loader,
            [$wrapper],
            [new DataRequirement('product', 'entity', new StubLoaderConfig())],
            $wrapper
        );
    }

    /**
     * Per requirement, not all-or-nothing: a page declaring two requirements where a root-scoped consumer
     * reads only one loads exactly that one, and its value is the one delivered to the consumer. The
     * unconsumed requirement never reaches a loader.
     */
    #[TestDox('resolves only the consumed requirement when a page declares several')]
    public function testFullModeResolvesOnlyTheConsumedOfSeveralRequirements(): void
    {
        $consumed = new StubStruct();
        $loader = $this->loader();
        $loader->expects($this->once())
            ->method('load')
            ->willReturn(ContentDataLoaderResult::cached($consumed));

        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [
                StoredElementBuilder::create('Sw:Box', 'child-1')
                    ->withConsumer('configuratorSettings', ContextType::Single, scope: ConsumerScope::Root)
                    ->build(),
            ])
            ->build();
        $wrapper = $this->virtualRoot($root);

        $tree = $this->lower(
            $loader,
            [$wrapper],
            [
                new DataRequirement('product', 'entity', new StubLoaderConfig()),
                new DataRequirement('configuratorSettings', 'entity', new StubLoaderConfig()),
            ],
            $wrapper
        );

        $delivered = $tree[0]->slots['__page_roots__'][0]->slots['main'][0];
        static::assertSame(['configuratorSettings' => $consumed], $delivered->properties);
    }

    /**
     * Why the wrapper is the input source rather than an arbitrary element: a page-level requirement's
     * `propertyReference` input names a stored key, and the keys it can name are the placeholder values the
     * wrapper carries. The loader receives the placeholder's VALUE, so a run that dereferenced against
     * anything else would hand it null.
     */
    #[TestDox('dereferences a page-level property reference input against the wrapper placeholder values')]
    public function testAmbientPropertyReferenceInputResolvesFromThePlaceholderValues(): void
    {
        $captured = null;
        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('configSpecification')->willReturn(new LoaderConfigSpecification([
            new ConfigKeySpecification('entity', ConfigKeyKind::EntityName, 'string', required: true),
            new ConfigKeySpecification('activeProperty', ConfigKeyKind::PropertyReference, 'string', required: false),
        ]));
        $loader->method('load')->willReturnCallback(
            static function (LoaderInputs $inputs) use (&$captured): ContentDataLoaderResult {
                $captured = $inputs;

                return ContentDataLoaderResult::cached(new StubStruct());
            }
        );

        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withConsumer('product', ContextType::Single, scope: ConsumerScope::Root)
            ->build();
        $wrapper = $this->virtualRoot($root);

        // Fixture guard: the placeholder key the config references really is on the wrapper, and its value
        // is the one the assertion below expects to arrive at the loader.
        static::assertSame('placeholder-product', $wrapper->property('productId')?->asString());

        $this->lowering($loader, new TestNavigationShapedLoaderConfigSerializer())->lower(
            [$wrapper],
            RenderingMode::FULL,
            static::createStub(SalesChannelContext::class),
            new Request(),
            new RenderingCacheContext(),
            [new DataRequirement(
                'product',
                'entity',
                new TestNavigationShapedLoaderConfig(entity: 'product', activeProperty: 'productId')
            )],
            $wrapper,
            rootSource: null,
            inlineMappings: new InlineMappingMetadata()
        );

        static::assertInstanceOf(LoaderInputs::class, $captured);
        static::assertSame('placeholder-product', $captured->get('activeProperty'));
    }

    /**
     * @param array<string, array<string, list<InlineMappingToken>>> $metadata
     *
     * @return array<string, mixed>
     */
    private function lowerMappingFixture(StoredElement $element, AbstractContentSystemMappingCandidateRegistry $candidates, array $metadata = []): array
    {
        $loader = $this->loader();
        $loader->expects($this->never())->method('load');
        $result = $this->lowering($loader, candidates: $candidates)->lower(
            [$element],
            RenderingMode::FULL,
            Generator::generateSalesChannelContext(),
            new Request(),
            new RenderingCacheContext(),
            [],
            virtualRoot: null,
            rootSource: 'product',
            inlineMappings: new InlineMappingMetadata($metadata),
        );

        return $result->tree[0]->properties;
    }

    /**
     * The page-level requirements are what the pipeline supplies from the rendering specification, and the
     * wrapper is the element their loader inputs dereference against. A run with no page-level data passes
     * the empty list and no wrapper, which is what a layout without page-level requirements produces.
     *
     * @param AbstractContentDataLoader<Struct>&Stub $loader
     * @param list<StoredElement> $forest
     * @param list<DataRequirement> $pageDataRequirements
     *
     * @return list<RenderedElement>
     */
    private function lower(
        AbstractContentDataLoader&Stub $loader,
        array $forest,
        array $pageDataRequirements = [],
        ?StoredElement $virtualRoot = null,
        InlineMappingMetadata $inlineMappings = new InlineMappingMetadata(),
        ?string $rootSource = null,
    ): array {
        return $this->lowering($loader)->lower(
            $forest,
            RenderingMode::FULL,
            static::createStub(SalesChannelContext::class),
            new Request(),
            new RenderingCacheContext(),
            $pageDataRequirements,
            $virtualRoot,
            $rootSource,
            $inlineMappings,
        )->tree;
    }

    /**
     * The wrapper as {@see VirtualRootWrapper::wrap()} mints it after this change: the placeholder values as
     * stored properties, no data requirements of its own, no context definitions. It is built here rather
     * than through the wrapper so this test stays about the lowering.
     */
    private function virtualRoot(StoredElement ...$roots): StoredElement
    {
        return new StoredElement(
            VirtualRootWrapper::VIRTUAL_ROOT_ID,
            'Sw:Internal:PageContext',
            [],
            ['productId' => StoredValue::ofString('placeholder-product')],
            ['__page_roots__' => array_values($roots)],
        );
    }

    /**
     * A root over a child that declares two data requirements, so a loader run in skeleton mode would be
     * visible both as a `load()` call and as a contribution to the cache context.
     */
    private function rootOverRequiringChild(): StoredElement
    {
        $child = StoredElementBuilder::create('Sw:Product', 'child-1')
            ->withDataRequirement('product', 'entity', new StubLoaderConfig())
            ->withDataRequirement('category', 'entity', new StubLoaderConfig())
            ->build();

        return StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [$child])
            ->build();
    }

    /**
     * The config serializer is a parameter because the identity factory hashes each requirement's config
     * through it, so a fixture carrying a differently shaped config needs the serializer that speaks it.
     *
     * @param AbstractContentDataLoader<Struct>&Stub $loader
     */
    private function lowering(
        AbstractContentDataLoader&Stub $loader,
        ?AbstractContentDataLoaderConfigSerializer $configSerializer = null,
        ?AbstractContentSystemMappingCandidateRegistry $candidates = null,
    ): ElementLowering {
        $provider = static::createStub(DataLoaderProvider::class);
        $provider->method('get')->willReturn($loader);
        $configSerializer ??= new StubLoaderConfigSerializer();
        $types = $this->typeRegistry();
        if ($candidates === null) {
            $candidates = new TestMappingCandidateRegistry();
        }
        $parser = new InlineMappingTokenParser();
        $mappingInspector = MappingTestFactory::inspector($types, $candidates, $parser);

        return new ElementLowering(
            new ElementDataResolver(
                $provider,
                new LoaderInputResolver(),
                new LoaderValueIdentityFactory(
                    new DataLoaderConfigSerializerProvider(new ServiceLocator([
                        'entity' => static fn (): AbstractContentDataLoaderConfigSerializer => $configSerializer,
                    ])),
                    new ConfigCanonicalizer(),
                    new ValueFingerprinter(),
                ),
            ),
            new ContextDeliveryResolver(
                new ContextDistributor(new ContextPathResolver()),
                new ContextPathResolver(),
                new MappingRuntimeResolver(
                    $candidates,
                    $mappingInspector,
                ),
                new RepeatedSlotResolver($types),
                $this->inlineMappingExpander($candidates),
            ),
            new RenderedTreeFactory(new RenderedElementFactory($types)),
            $this->inlineMappingExpander($candidates),
            new MappingConsumers(),
            new ContextPathResolver(),
        );
    }

    /**
     * Inline expansion uses the same candidate catalogue as whole-field delivery.
     */
    private function inlineMappingExpander(AbstractContentSystemMappingCandidateRegistry $candidates): InlineMappingExpander
    {
        $parser = new InlineMappingTokenParser();
        $mappingInspector = MappingTestFactory::inspector($this->typeRegistry(), $candidates, $parser);

        $runtime = new MappingRuntimeResolver($candidates, $mappingInspector);

        return new InlineMappingExpander(
            $mappingInspector,
            $parser,
            new InlineMappingInterpolator($runtime),
            $runtime,
            new RepeatedSlotResolver($this->typeRegistry()),
        );
    }

    /**
     * @return AbstractContentDataLoader<Struct>&Stub
     */
    private function loaderReturning(ContentDataLoaderResult ...$results): AbstractContentDataLoader&Stub
    {
        $loader = $this->stubLoader();
        $loader->method('load')->willReturnOnConsecutiveCalls(...array_values($results));

        return $loader;
    }

    /**
     * @return AbstractContentDataLoader<Struct>&Stub
     */
    private function stubLoader(): AbstractContentDataLoader&Stub
    {
        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('configSpecification')->willReturn(new LoaderConfigSpecification([]));

        return $loader;
    }

    /**
     * @return AbstractContentDataLoader<Struct>&MockObject
     */
    private function loader(): AbstractContentDataLoader&MockObject
    {
        $loader = $this->createMock(AbstractContentDataLoader::class);
        $loader->method('configSpecification')->willReturn(new LoaderConfigSpecification([]));

        return $loader;
    }

    private function typeRegistry(): AbstractContentSystemElementTypeRegistry
    {
        $specs = [
            'Sw:Section' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Section')->build(),
            'Sw:Box' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Box')->build(),
            'Sw:MappedText' => ContentSystemElementTypeSpecificationBuilder::create('Sw:MappedText')
                ->primitive('text', 'string', mappable: true)
                ->build(),
            'Sw:InlineProvider' => ContentSystemElementTypeSpecificationBuilder::create('Sw:InlineProvider')
                ->primitive('text', 'string', inlineMappable: true)
                ->build(),
            'Sw:InlineSelector' => ContentSystemElementTypeSpecificationBuilder::create('Sw:InlineSelector')
                ->primitive('data_key', 'string', inlineMappable: true)
                ->build(),
            'Sw:Product' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Product')
                ->reference('product', StubStruct::class)
                ->build(),
            'Sw:Content:Text' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Content:Text')
                ->primitive('text', 'string', mappable: true, inlineMappable: true)
                ->build(),
            'Sw:MappedBoolean' => ContentSystemElementTypeSpecificationBuilder::create('Sw:MappedBoolean')
                ->primitive('text', 'boolean', mappable: true)
                ->build(),
            'Sw:MappedInteger' => ContentSystemElementTypeSpecificationBuilder::create('Sw:MappedInteger')
                ->primitive('text', 'integer', mappable: true)
                ->build(),
            'Sw:MappedNumber' => ContentSystemElementTypeSpecificationBuilder::create('Sw:MappedNumber')
                ->primitive('text', 'number', mappable: true)
                ->build(),
            'Sw:Listing' => new ContentSystemElementTypeSpecification(
                'Sw:Listing',
                'Listing',
                '',
                null,
                null,
                new CopilotSpecification('', []),
                [],
                [new SlotSpecification('card', null, [], '', new SlotRepeatSpecification('products', 'product'))],
            ),
        ];

        $registry = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $registry->method('has')->willReturnCallback(static fn (string $name): bool => isset($specs[$name]));
        $registry->method('get')->willReturnCallback(
            static fn (string $name): ContentSystemElementTypeSpecification => $specs[$name]
        );

        return $registry;
    }
}
