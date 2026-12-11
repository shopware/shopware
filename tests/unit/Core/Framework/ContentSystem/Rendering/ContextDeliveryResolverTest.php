<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Rendering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductMappingCandidateProvider;
use Shopware\Core\Content\Product\Aggregate\ProductMedia\ProductMediaEntity;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\ContentSystem\Cache\RenderingCacheContext;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextPathResolver;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextType;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\Distribution\BroadcastDistributionConfig;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\Distribution\IndexedDistributionConfig;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\Distribution\KeyedDistributionConfig;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\CopilotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingExpander;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingExpansionBudget;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingInterpolator;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingMetadata;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingTokenParser;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingCandidate;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingRuntimeResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceResolution;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceResolutionContext;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\AbstractContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\ContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\ContentSystem\Mapping\StoredMappingInspector;
use Shopware\Core\Framework\ContentSystem\Rendering\ContextDeliveryIndex;
use Shopware\Core\Framework\ContentSystem\Rendering\ContextDeliveryResolver;
use Shopware\Core\Framework\ContentSystem\Rendering\ContextDistributor;
use Shopware\Core\Framework\ContentSystem\Rendering\ItemDelivery;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\ContentSystem\ContentSystemElementTypeSpecificationBuilder;
use Shopware\Core\Test\Stub\ContentSystem\MappingTestFactory;
use Shopware\Core\Test\Stub\ContentSystem\StoredElementBuilder;
use Shopware\Core\Test\Stub\ContentSystem\StubContextStruct;
use Shopware\Core\Test\Stub\ContentSystem\StubPathStruct;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeRegistry;
use Shopware\Core\Test\Stub\ContentSystem\TestMappingCandidateRegistry;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContextDeliveryResolver::class)]
class ContextDeliveryResolverTest extends TestCase
{
    public function testProductCoverMappingReceivesTheProvidersMediaValue(): void
    {
        $media = new MediaEntity();
        $media->setUniqueIdentifier(Uuid::randomHex());
        $cover = new ProductMediaEntity();
        $cover->setUniqueIdentifier(Uuid::randomHex());
        $cover->setMedia($media);
        $product = new SalesChannelProductEntity();
        $product->setCover($cover);

        $child = $this->mappedChild();
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')->withSlot('main', [$child])->build();
        $resolver = $this->deliveryResolver($registry = new ContentSystemMappingCandidateRegistry([new ProductMappingCandidateProvider(new ProductContentLayoutDefinition())], new NullLogger()), $this->mappingInspector($registry, MediaEntity::class), new RepeatedSlotResolver(TestElementTypeRegistry::of([])));

        $index = $resolver->resolve([$root], [], ['product' => $product], rootSource: 'product', cacheContext: new RenderingCacheContext(), inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['cover' => $media], $index->all()['child-1']->context);
    }

    #[TestDox('delivers a parent value to its own children')]
    public function testDeliversFromParentToItsChildren(): void
    {
        $child = $this->consumer('child-1', 'product');
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withProperty('product', 'product-data')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$child])
            ->build();

        $index = $this->resolver()->resolve([$root], [], [], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['product' => 'product-data'], $index->all()['child-1']->context);
    }

    #[TestDox('records an entry for every element, roots and non-receivers included')]
    public function testIndexIsTotalOverTheForest(): void
    {
        $bystander = StoredElementBuilder::create('Sw:Text', 'child-2')->build();
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withProperty('product', 'product-data')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$this->consumer('child-1', 'product'), $bystander])
            ->build();

        $index = $this->resolver()->resolve([$root], [], [], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['root-1', 'child-1', 'child-2'], array_keys($index->all()));
        static::assertSame([], $index->all()['root-1']->context);
        static::assertSame([], $index->all()['root-1']->distributionReferencedKeys);
        static::assertSame([], $index->all()['root-1']->mappingFallbackKeys);
        static::assertSame([], $index->all()['child-2']->context);
        static::assertSame([], $index->all()['child-2']->distributionReferencedKeys);
        static::assertSame([], $index->all()['child-2']->mappingFallbackKeys);
    }

    #[TestDox('covers every root of a multi-root forest')]
    public function testEveryRootOfTheForestIsWalked(): void
    {
        $forest = [
            $this->providerRoot('root-1', 'child-1', 'first-data'),
            $this->providerRoot('root-2', 'child-2', 'second-data'),
        ];

        $index = $this->resolver()->resolve($forest, [], [], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['product' => 'first-data'], $index->all()['child-1']->context);
        static::assertSame(['product' => 'second-data'], $index->all()['child-2']->context);
    }

    /**
     * The reason the walk is top-down. The middle element re-provides under `product` the value it received
     * under `product`, so its own delivery has to be in its working map before it distributes. Two hops is
     * the shortest chain that shows it: one hop works whatever the order.
     */
    #[TestDox('passes a received value on through a re-providing container, two hops down')]
    public function testChainedRedistributionReachesTheSecondHop(): void
    {
        $grandchild = $this->consumer('grandchild-1', 'product');
        $middle = StoredElementBuilder::create('Sw:Section', 'child-1')
            ->withConsumer('product', ContextType::Single)
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$grandchild])
            ->build();
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withProperty('product', 'product-data')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$middle])
            ->build();

        $index = $this->resolver()->resolve([$root], [], [], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['product' => 'product-data'], $index->all()['child-1']->context);
        static::assertSame(['product' => 'product-data'], $index->all()['grandchild-1']->context);
    }

    /**
     * The flattening contract `ContextDistributor` depends on and cannot check. Indexed distribution with
     * three distinct items is what makes the order observable — a broadcast fixture would pass under any
     * flattening, because every position carries the same value.
     */
    #[TestDox('flattens children slot by slot, in index order within each slot')]
    public function testChildrenAreFlattenedInSlotThenIndexOrder(): void
    {
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withProperty('items', ['first-item', 'second-item', 'third-item'])
            ->withProvider('items', IndexedDistributionConfig::simple())
            ->withSlot('left', [$this->consumer('child-1', 'items'), $this->consumer('child-2', 'items')])
            ->withSlot('right', [$this->consumer('child-3', 'items')])
            ->build();

        $index = $this->resolver()->resolve([$root], [], [], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['items' => 'first-item'], $index->all()['child-1']->context);
        static::assertSame(['items' => 'second-item'], $index->all()['child-2']->context);
        static::assertSame(['items' => 'third-item'], $index->all()['child-3']->context);
    }

    #[TestDox('distributes a loader resolved value when the provider key names one')]
    public function testLoaderValuesAreAvailableToDistribute(): void
    {
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$this->consumer('child-1', 'product')])
            ->build();

        $index = $this->resolver()->resolve([$root], ['root-1' => ['product' => 'loaded-data']], [], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['product' => 'loaded-data'], $index->all()['child-1']->context);
    }

    #[TestDox('prefers a loader resolved value over the stored value of the same key')]
    public function testLoaderValueOutranksTheStoredValue(): void
    {
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withProperty('product', 'stored-data')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$this->consumer('child-1', 'product')])
            ->build();

        $index = $this->resolver()->resolve([$root], ['root-1' => ['product' => 'loaded-data']], [], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['product' => 'loaded-data'], $index->all()['child-1']->context);
    }

    #[TestDox('prefers the context a parent received over its own stored value of the same key')]
    public function testReceivedContextOutranksTheStoredValue(): void
    {
        $grandchild = $this->consumer('grandchild-1', 'product');
        $middle = StoredElementBuilder::create('Sw:Section', 'child-1')
            ->withProperty('product', 'stored-data')
            ->withConsumer('product', ContextType::Single)
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$grandchild])
            ->build();
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withProperty('product', 'inherited-data')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$middle])
            ->build();

        $index = $this->resolver()->resolve([$root], [], [], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['product' => 'inherited-data'], $index->all()['grandchild-1']->context);
    }

    /**
     * A loader that ran and found nothing writes a present null over the stored value, and the null provider
     * gate then distributes nothing. The live hydrator instead leaves the stored value in place, so this is a
     * deliberate divergence: the stored value under a requirement key is a raw id the loader just failed to
     * resolve, and delivering it would put that id onto a CHILD's rendered element through the delivered
     * context tier — which is the outcome the declared-reference rule exists to prevent, one element over.
     */
    #[TestDox('distributes nothing when a loader found nothing under a key the element also stores')]
    public function testALoaderNullSuppressesTheStoredProviderValue(): void
    {
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withProperty('product', 'stored-product-id')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$this->consumer('child-1', 'product')])
            ->build();

        $index = $this->resolver()->resolve([$root], ['root-1' => ['product' => null]], [], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame([], $index->all()['child-1']->context);
    }

    /**
     * Keyed selection reads the consumer's STORED properties only, so a `keyProperty` that reaches the child
     * as delivered context selects nothing. The live path reads the child's post-load map and would select on
     * it, so the two implementations legitimately disagree here and this case is deliberately absent from the
     * differential harness.
     */
    #[TestDox('does not select a keyed consumer on a key property that arrived as delivered context')]
    public function testKeyedSelectionIgnoresADeliveredKeyProperty(): void
    {
        $child = StoredElementBuilder::create('Sw:Box', 'child-1')
            ->withConsumer('data_key', ContextType::Single)
            ->withConsumer('items', ContextType::Single)
            ->build();
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withProperty('data_key', 'present')
            ->withProperty('items', ['present' => 'present-item'])
            ->withProvider('data_key', BroadcastDistributionConfig::simple())
            ->withProvider('items', KeyedDistributionConfig::simple())
            ->withSlot('main', [$child])
            ->build();

        $index = $this->resolver()->resolve([$root], [], [], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['data_key' => 'present', 'items' => null], $index->all()['child-1']->context);
    }

    #[TestDox('carries the distribution referenced keys of a keyed provider through to the index')]
    public function testDistributionReferencedKeysReachTheIndex(): void
    {
        $child = StoredElementBuilder::create('Sw:Box', 'child-1')
            ->withProperty('data_key', 'present')
            ->withConsumer('items', ContextType::Single)
            ->build();
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withProperty('items', ['present' => 'present-item'])
            ->withProvider('items', KeyedDistributionConfig::simple())
            ->withSlot('main', [$child])
            ->build();

        $index = $this->resolver()->resolve([$root], [], [], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['data_key'], $index->all()['child-1']->distributionReferencedKeys);
    }

    #[TestDox('leaves the walked elements untouched')]
    public function testWalkedElementsAreNotMutated(): void
    {
        $child = $this->consumer('child-1', 'product');
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withProperty('product', 'product-data')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$child])
            ->build();

        $this->resolver()->resolve([$root], [], [], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame([], $child->properties());
        static::assertSame(['product' => 'product-data'], array_map(
            static fn ($value): mixed => $value->jsonSerialize(),
            $root->properties()
        ));
    }

    #[TestDox('returns an empty index for an empty forest')]
    public function testEmptyForestYieldsAnEmptyIndex(): void
    {
        $index = $this->resolver()->resolve([], [], [], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame([], $index->all());
    }

    #[TestDox('reports an element id it never walked as absent rather than as having received nothing')]
    public function testAnIdOutsideTheForestIsAbsentFromTheIndex(): void
    {
        $index = $this->resolver()->resolve([$this->providerRoot('root-1', 'child-1', 'product-data')], [], [], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertTrue($index->has('child-1'));
        static::assertFalse($index->has('not-in-this-forest'));
    }

    #[TestDox('throws when a required dotted consumer receives a provider value that is not a Struct')]
    public function testRequiredDottedConsumerRejectsANonStructProviderValue(): void
    {
        $child = StoredElementBuilder::create('Sw:Box', 'child-1')
            ->withConsumer('product.name', ContextType::Single, required: true)
            ->build();
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withProperty('product', 'not-a-struct')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$child])
            ->build();

        $this->expectExceptionObject(
            ContentSystemException::contextPathNotResolvable('product.name', 'child-1', 'Context data is not a Struct instance')
        );

        $this->resolver()->resolve([$root], [], [], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());
    }

    /**
     * The depth claim, and the reason the ambient map is an argument rather than a tree lookup: nothing
     * between the root and the grandchild is wired, so a mechanism that walked the tree to find root context
     * would have to stop at the first unwired ancestor and deliver nothing here.
     */
    #[TestDox('delivers a root-ambient value to a root-scoped consumer three levels down with no wiring in between')]
    public function testRootScopedConsumerReceivesAmbientContextAtDepth(): void
    {
        $grandchild = $this->rootScopedConsumer('grandchild-1', 'language');
        $middle = StoredElementBuilder::create('Sw:Section', 'child-1')
            ->withSlot('main', [$grandchild])
            ->build();
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [$middle])
            ->build();

        // Fixture guard: no element on the path declares a provider, so nothing can be handed down a hop
        // at a time and the ambient argument is the only possible source.
        static::assertSame([], $root->contextDefinitions->getAllProviders());
        static::assertSame([], $middle->contextDefinitions->getAllProviders());

        $index = $this->resolver()->resolve([$root], [], ['language' => 'page-language'], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['language' => 'page-language'], $index->all()['grandchild-1']->context);
        static::assertSame([], $index->all()['child-1']->context);
    }

    /**
     * The exclusivity pin. Both consumers name the same ambient key and differ only in scope, so a delivery
     * rule that ignored scope would fill both and this test would report the same map twice.
     */
    #[TestDox('fills a root-scoped consumer from the ambient map and leaves a parent-scope consumer of the same key empty')]
    public function testParentScopeConsumerReceivesNothingFromTheAmbientMap(): void
    {
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [
                $this->rootScopedConsumer('root-scoped-1', 'language'),
                $this->consumer('parent-scoped-1', 'language'),
            ])
            ->build();

        $index = $this->resolver()->resolve([$root], [], ['language' => 'page-language'], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['language' => 'page-language'], $index->all()['root-scoped-1']->context);
        static::assertSame([], $index->all()['parent-scoped-1']->context);
    }

    #[TestDox('resolves a dotted root-scoped consumer key through the ambient struct')]
    public function testDottedRootScopedConsumerResolvesThroughTheAmbientStruct(): void
    {
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [$this->rootScopedConsumer('child-1', 'product.cover')])
            ->build();

        $index = $this->resolver()->resolve(
            [$root],
            [],
            ['product' => new StubContextStruct('page-cover')],
            cacheContext: new RenderingCacheContext(),
            rootSource: null,
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget()
        );

        static::assertSame(['product.cover' => 'page-cover'], $index->all()['child-1']->context);
    }

    #[TestDox('throws naming the element when a required dotted root-scoped consumer cannot resolve its path')]
    public function testRequiredDottedRootScopedConsumerRejectsANonStructAmbientValue(): void
    {
        $child = StoredElementBuilder::create('Sw:Box', 'child-1')
            ->withConsumer('product.cover', ContextType::Single, required: true, scope: ConsumerScope::Root)
            ->build();
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [$child])
            ->build();

        $this->expectExceptionObject(ContentSystemException::contextPathNotResolvable(
            'product.cover',
            'child-1',
            'Context data is not a Struct instance'
        ));

        $this->resolver()->resolve([$root], [], ['product' => 'not-a-struct'], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());
    }

    /**
     * An ordinary optional consumer delivers a present null when traversal cannot resolve its path.
     */
    #[TestDox('writes null for an optional dotted root-scoped consumer over a non-Struct ambient value')]
    public function testOptionalDottedRootScopedConsumerWritesNullOverANonStructAmbientValue(): void
    {
        $child = StoredElementBuilder::create('Sw:Box', 'child-1')
            ->withConsumer('product.cover', ContextType::Single, required: false, scope: ConsumerScope::Root)
            ->build();
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [$child])
            ->build();

        $index = $this->resolver()->resolve([$root], [], ['product' => 'not-a-struct'], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['product.cover' => null], $index->all()['child-1']->context);
    }

    /**
     * Resolving no leaf still writes a present null for ordinary context wiring.
     */
    #[TestDox('writes null when an ordinary dotted root-scoped consumer resolves to null')]
    public function testAnOrdinaryDottedRootScopedConsumerResolvingToNullWritesNull(): void
    {
        $child = StoredElementBuilder::create('Sw:Box', 'child-1')
            ->withConsumer('product.cover', ContextType::Single, required: false, scope: ConsumerScope::Root)
            ->build();
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [$child])
            ->build();

        $index = $this->resolver()->resolve([$root], [], ['product' => new StubContextStruct()], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['product.cover' => null], $index->all()['child-1']->context);
    }

    /**
     * The scoping guard. The no-delivery rule is keyed on the consumer key being dotted, so an EXACT ambient
     * key match must keep delivering whatever the ambient map holds — including a value that is itself
     * falsy. Without this, a narrowing of the rule to "any null-ish delivered value" would pass every test
     * above while quietly dropping legitimate exact-key deliveries.
     */
    #[TestDox('still delivers an exact-key root-scoped value that is falsy rather than treating it as unresolved')]
    public function testAnExactKeyRootDeliveryOfAFalsyValueIsStillWritten(): void
    {
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [$this->rootScopedConsumer('child-1', 'language')])
            ->build();

        $index = $this->resolver()->resolve([$root], [], ['language' => ''], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['language' => ''], $index->all()['child-1']->context);
    }

    /**
     * Present-null and key-absent are different states, so this asserts the WHOLE map rather than that the
     * key holds null: a rendered null means a resolution ran and found nothing, and an ambient null must not
     * be able to manufacture one.
     */
    #[TestDox('writes no key at all when the ambient value under a root-scoped consumer key is null')]
    public function testAmbientNullDeliversNothingAndWritesNoKey(): void
    {
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [$this->rootScopedConsumer('child-1', 'language')])
            ->build();

        $index = $this->resolver()->resolve([$root], [], ['language' => null], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame([], $index->all()['child-1']->context);
    }

    #[TestDox('lands a root-ambient value under the property alias when the root-scoped consumer declares one')]
    public function testRootScopedConsumerLandsUnderItsPropertyAlias(): void
    {
        $child = StoredElementBuilder::create('Sw:Box', 'child-1')
            ->withConsumer('language', ContextType::Single, propertyAlias: 'pageLanguage', scope: ConsumerScope::Root)
            ->build();
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [$child])
            ->build();

        $index = $this->resolver()->resolve([$root], [], ['language' => 'page-language'], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['pageLanguage' => 'page-language'], $index->all()['child-1']->context);
    }

    /**
     * The ordering pin: the root-scoped overlay is applied to an element's delivery BEFORE its working map is
     * read, so a value it received ambiently is in the map its own providers distribute from. Apply the
     * overlay after — or record the pre-overlay delivery and distribute from that — and the middle element
     * hands its child nothing, while its own map still reads correctly.
     */
    #[TestDox('lets an element re-provide a value it received through its own root-scoped consumer')]
    public function testARootDeliveredValueEntersTheWorkingMapItsProvidersDistributeFrom(): void
    {
        $grandchild = $this->consumer('grandchild-1', 'language');
        $middle = StoredElementBuilder::create('Sw:Section', 'child-1')
            ->withConsumer('language', ContextType::Single, scope: ConsumerScope::Root)
            ->withProvider('language', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$grandchild])
            ->build();
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [$middle])
            ->build();

        // Fixture guard: the middle element stores nothing under the key it provides, so the only value it
        // can hand on is the one the ambient overlay put into its working map.
        static::assertNull($middle->property('language'));

        $index = $this->resolver()->resolve([$root], [], ['language' => 'page-language'], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['language' => 'page-language'], $index->all()['child-1']->context);
        static::assertSame(['language' => 'page-language'], $index->all()['grandchild-1']->context);
    }

    /**
     * The overlay replaces the delivery object, so everything the parent's distribution round put on it
     * has to survive the swap. `distributionReferencedKeys` is the field that can silently vanish: it
     * decides which stored keys the child renders, and an overlay that rebuilt the delivery from the
     * context map alone would drop it while every delivered value still looked right. The child here
     * needs BOTH halves — a keyed distribution names `data_key` against it, and a root-scoped consumer
     * overlays it — because a child with only one of the two never exercises the swap.
     */
    #[TestDox('keeps the distribution referenced keys of a child whose delivery the root overlay replaced')]
    public function testTheRootOverlayPreservesDistributionReferencedKeys(): void
    {
        $child = StoredElementBuilder::create('Sw:Box', 'child-1')
            ->withProperty('data_key', 'present')
            ->withConsumer('items', ContextType::Single)
            ->withConsumer('language', ContextType::Single, scope: ConsumerScope::Root)
            ->build();
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withProperty('items', ['present' => 'present-item'])
            ->withProvider('items', KeyedDistributionConfig::simple())
            ->withSlot('main', [$child])
            ->build();

        $delivery = $this->resolver()->resolve([$root], [], ['language' => 'page-language'], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget())->all()['child-1'];

        // Fixture guard: the overlay really did run, so the delivery really was replaced.
        static::assertSame(
            ['items' => 'present-item', 'language' => 'page-language'],
            $delivery->context
        );
        static::assertSame(['data_key'], $delivery->distributionReferencedKeys);
        static::assertSame('child-1', $delivery->elementId);
    }

    public function testOneMappedSourceCanFillSeveralProperties(): void
    {
        $child = StoredElementBuilder::create('Sw:Card', 'child-1')
            ->withConsumer('title', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::fromRootPath('product.cover'))
            ->withConsumer('subtitle', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::fromRootPath('product.cover'))
            ->build();

        $index = $this->resolve($child, new StubContextStruct('page-cover'));

        static::assertSame([
            'title' => 'page-cover',
            'subtitle' => 'page-cover',
        ], $index->all()['child-1']->context);
    }

    public function testMappingCanReadACataloguedCustomField(): void
    {
        $child = StoredElementBuilder::create('Sw:Content:Text', 'child-1')
            ->withConsumer('text', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::fromRootPath('product.customFields.material'))
            ->build();

        $index = $this->resolve($child, new StubPathStruct(customFields: ['material' => 'Leather']));

        static::assertSame(['text' => 'Leather'], $index->all()['child-1']->context);
    }

    public function testPresentNullFromAMappedSourceIsDeliveredAsPresentNull(): void
    {
        $child = StoredElementBuilder::create('Sw:Content:Text', 'child-1')
            ->withConsumer('text', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::fromRootPath('product.customFields.material'))
            ->build();

        $index = $this->resolve($child, new StubPathStruct(customFields: ['material' => null]));

        static::assertArrayHasKey('text', $index->all()['child-1']->context);
        static::assertNull($index->all()['child-1']->context['text']);
    }

    public function testMappingWithoutARootSourceSkipsResolutionAndAuthoredFallback(): void
    {
        $mappingSources = $this->createPartialMock(AbstractContentSystemMappingCandidateRegistry::class, ['getDecorated', 'forRootSource', 'cacheTagsForMapping', 'reset', 'resolveAdmittedSource']);
        $mappingSources->expects($this->never())->method('forRootSource');
        $mappingSources->expects($this->never())->method('resolveAdmittedSource');
        $resolver = $this->deliveryResolver($mappingSources, $this->mappingInspector($mappingSources), new RepeatedSlotResolver(TestElementTypeRegistry::of([])));

        $delivery = $resolver->resolve([$this->mappedChild()], [], ['product' => new StubContextStruct('page-cover')], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget())->all()['child-1'];

        static::assertSame([], $delivery->context);
        static::assertSame([], $delivery->mappingFallbackKeys);
    }

    public function testProviderFailurePropagatesDuringMappingDelivery(): void
    {
        $failure = new \RuntimeException('provider failed');
        $candidate = new MappingCandidate('product.cover', 'cover', '', 'media', 'string');
        $mappingSources = new TestMappingCandidateRegistry(
            candidates: ['product.cover' => $candidate],
            resolution: static fn (): never => throw $failure,
        );
        $resolver = $this->deliveryResolver($mappingSources, $this->mappingInspector($mappingSources), new RepeatedSlotResolver(TestElementTypeRegistry::of([])));

        $this->expectExceptionObject($failure);

        $resolver->resolve(
            [$this->mappedChild()],
            [],
            ['product' => new StubContextStruct('page-cover')],
            rootSource: 'product',
            cacheContext: new RenderingCacheContext(),
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget(),
        );
    }

    public function testProductMappingUsesTheOwningProvidersActiveTranslation(): void
    {
        $product = new SalesChannelProductEntity();
        $product->setName('Raw variant name');
        $product->setTranslated(['name' => 'Inherited storefront name']);
        $child = StoredElementBuilder::create('Sw:Content:Text', 'child-1')
            ->withConsumer('text', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::root('product', 'name'))
            ->build();
        $resolver = $this->deliveryResolver($registry = new ContentSystemMappingCandidateRegistry([new ProductMappingCandidateProvider(new ProductContentLayoutDefinition())], new NullLogger()), $this->mappingInspector($registry), new RepeatedSlotResolver(TestElementTypeRegistry::of([])));

        $index = $resolver->resolve([$child], [], ['product' => $product], rootSource: 'product', cacheContext: new RenderingCacheContext(), inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame(['text' => 'Inherited storefront name'], $index->all()['child-1']->context);
    }

    public function testMissingCustomFieldProducesNoMappingDelivery(): void
    {
        $child = StoredElementBuilder::create('Sw:Content:Text', 'child-1')
            ->withConsumer('text', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::fromRootPath('product.customFields.material'))
            ->build();

        $index = $this->resolve($child, new StubPathStruct(customFields: []));

        static::assertSame([], $index->all()['child-1']->context);
        static::assertSame(['text'], $index->all()['child-1']->mappingFallbackKeys);
    }

    #[TestDox('marks an empty mapped value for authored fallback')]
    public function testEmptyMappingValueAllowsAuthoredFallback(): void
    {
        $index = $this->resolve($this->mappedChild(), new StubContextStruct(''));

        static::assertSame([], $index->all()['child-1']->context);
        static::assertSame(['cover'], $index->all()['child-1']->mappingFallbackKeys);
    }

    #[TestDox('marks an empty array mapping for authored fallback')]
    public function testEmptyArrayMappingValueAllowsAuthoredFallback(): void
    {
        $index = $this->resolve(
            $this->mappedChild(),
            new ArrayStruct(['cover' => new \ArrayObject()]),
            candidateValueType: \ArrayObject::class,
        );

        static::assertSame([], $index->all()['child-1']->context);
        static::assertSame(['cover'], $index->all()['child-1']->mappingFallbackKeys);
    }

    #[TestDox('delivers an explicit null mapping without enabling authored fallback')]
    public function testExplicitNullMappingDoesNotAllowAuthoredFallback(): void
    {
        $index = $this->resolve($this->mappedChild(), new StubContextStruct(null));

        static::assertArrayHasKey('cover', $index->all()['child-1']->context);
        static::assertNull($index->all()['child-1']->context['cover']);
        static::assertSame([], $index->all()['child-1']->mappingFallbackKeys);
    }

    #[TestDox('does not deliver a stored mapping after its source leaves the live candidate catalogue')]
    public function testRevokedRootCandidateProducesNoMappingDelivery(): void
    {
        $child = StoredElementBuilder::create('Sw:Content:Text', 'child-1')
            ->withConsumer('text', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::fromRootPath('product.customFields.material'))
            ->build();

        $index = $this->resolve($child, new StubPathStruct(customFields: ['material' => 'Leather']), candidatePaths: []);

        static::assertSame([], $index->all()['child-1']->context);
        static::assertSame([], $index->all()['child-1']->mappingFallbackKeys);
    }

    #[TestDox('omits a mapping whose live candidate declares a different effective value type')]
    public function testCandidateValueTypeDriftProducesNoMappingDelivery(): void
    {
        $child = $this->mappedChild();

        $index = $this->resolve($child, new StubContextStruct('page-cover'), candidateValueType: 'boolean', propertyValueType: 'string');

        static::assertSame([], $index->all()['child-1']->context);
        static::assertSame([], $index->all()['child-1']->mappingFallbackKeys);
    }

    public function testIncompatibleRuntimeValueOmitsMappingWithoutFallback(): void
    {
        $index = $this->resolve($this->mappedChild(), new StubContextStruct('page-cover'), candidateValueType: 'boolean');
        static::assertSame([], $index->all()['child-1']->context);
        static::assertSame([], $index->all()['child-1']->mappingFallbackKeys);
    }

    #[TestDox('does not resolve a stored mapping whose target property is no longer mappable')]
    public function testStoredMappingMustStillPassTheSharedTargetAdmissionRule(): void
    {
        $candidate = new MappingCandidate(
            path: 'product.cover',
            label: 'a label',
            description: 'a description',
            group: 'basic',
            valueType: 'string',
        );
        $candidates = $this->createPartialMock(AbstractContentSystemMappingCandidateRegistry::class, ['getDecorated', 'forRootSource', 'cacheTagsForMapping', 'reset', 'resolveAdmittedSource']);
        $candidates->method('forRootSource')->willReturn(['product.cover' => $candidate]);
        $candidates->expects($this->never())->method('resolveAdmittedSource');
        $resolver = $this->deliveryResolver($candidates, $this->mappingInspector($candidates, coverMappable: false), new RepeatedSlotResolver(TestElementTypeRegistry::of([])));

        $delivery = $resolver->resolve([$this->mappedChild()], [], ['product' => new StubContextStruct('page-cover')], rootSource: 'product', cacheContext: new RenderingCacheContext(), inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame([], $delivery->all()['child-1']->context);
    }

    #[TestDox('hands an exact-key root delivery the same instance the ambient map holds')]
    public function testExactKeyRootDeliveryHandsOnTheSameInstance(): void
    {
        $ambientValue = new StubContextStruct('page-cover');
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [$this->rootScopedConsumer('child-1', 'product')])
            ->build();

        $index = $this->resolver()->resolve([$root], [], ['product' => $ambientValue], cacheContext: new RenderingCacheContext(), rootSource: null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame($ambientValue, $index->all()['child-1']->context['product']);
    }

    /**
     * @param list<string> $candidatePaths
     * @param array<string, mixed> $loaded
     */
    #[DataProvider('rejectedProviderMappings')]
    public function testRejectedMappingsCannotProvideAuthoredOrLoadedValuesToChildren(array $candidatePaths, string $valueType, array $loaded): void
    {
        $child = StoredElementBuilder::create('Sw:Box', 'child')
            ->withConsumer('cover', ContextType::Single)
            ->withConsumer('title', ContextType::Single)
            ->build();
        $parent = StoredElementBuilder::create('Sw:Box', 'parent')
            ->withProperty('cover', 'Authored fallback')
            ->withProperty('title', 'Unrelated')
            ->withConsumer('cover', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::root('product', 'cover'))
            ->withProvider('cover', BroadcastDistributionConfig::simple())
            ->withProvider('title', BroadcastDistributionConfig::simple())
            ->withSlot('content', [$child])
            ->build();

        $index = $this->resolverWith($candidatePaths, $valueType)->resolve(
            [$parent],
            ['parent' => $loaded],
            ['product' => new StubContextStruct('Mapped value')],
            cacheContext: new RenderingCacheContext(),
            rootSource: 'product',
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget(),
        );

        static::assertSame([], $index->all()['parent']->context);
        static::assertSame([], $index->all()['parent']->mappingFallbackKeys);
        static::assertSame(['title' => 'Unrelated'], $index->all()['child']->context);
    }

    /**
     * @return iterable<string, array{list<string>, string, array<string, mixed>}>
     */
    public static function rejectedProviderMappings(): iterable
    {
        yield 'unavailable mapping with authored value' => [[], 'string', []];
        yield 'unavailable mapping with loaded value' => [[], 'string', ['cover' => 'Loaded fallback']];
        yield 'incompatible runtime value with authored value' => [['product.cover'], 'boolean', []];
        yield 'incompatible runtime value with loaded value' => [['product.cover'], 'boolean', ['cover' => 'Loaded fallback']];
    }

    /**
     * @param array<string, mixed> $parentContext
     * @param array<string, mixed> $childContext
     * @param list<string> $fallbackKeys
     */
    #[DataProvider('providedMappingOutcomes')]
    public function testAllowedMappingOutcomesKeepTheirDistributionBehavior(Struct $ambient, array $parentContext, array $childContext, array $fallbackKeys, ?string $loaded): void
    {
        $parent = StoredElementBuilder::create('Sw:Box', 'parent')
            ->withProperty('cover', 'Authored fallback')
            ->withConsumer('cover', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::root('product', 'cover'))
            ->withProvider('cover', BroadcastDistributionConfig::simple())
            ->withSlot('content', [$this->consumer('child', 'cover')])
            ->build();

        $index = $this->resolverWith()->resolve(
            [$parent],
            ['parent' => ['cover' => $loaded]],
            ['product' => $ambient],
            cacheContext: new RenderingCacheContext(),
            rootSource: 'product',
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget(),
        );

        static::assertSame($parentContext, $index->all()['parent']->context);
        static::assertSame($fallbackKeys, $index->all()['parent']->mappingFallbackKeys);
        static::assertSame($childContext, $index->all()['child']->context);
    }

    /**
     * @return iterable<string, array{Struct, array<string, mixed>, array<string, mixed>, list<string>, string|null}>
     */
    public static function providedMappingOutcomes(): iterable
    {
        yield 'resolved mapping wins' => [new StubContextStruct('Mapped value'), ['cover' => 'Mapped value'], ['cover' => 'Mapped value'], [], 'Loaded fallback'];
        yield 'missing source permits fallback' => [new ArrayStruct([]), [], ['cover' => 'Loaded fallback'], ['cover'], 'Loaded fallback'];
        yield 'empty source permits fallback' => [new StubContextStruct(''), [], ['cover' => 'Loaded fallback'], ['cover'], 'Loaded fallback'];
        yield 'explicit null suppresses fallback and is not distributed' => [new StubContextStruct(null), ['cover' => null], [], [], 'Loaded fallback'];
        yield 'missing source and null loader preserve authored fallback' => [new ArrayStruct([]), [], ['cover' => 'Authored fallback'], ['cover'], null];
        yield 'empty source and null loader preserve authored fallback' => [new StubContextStruct(''), [], ['cover' => 'Authored fallback'], ['cover'], null];
        yield 'resolved mapping wins over a null loader' => [new StubContextStruct('Mapped value'), ['cover' => 'Mapped value'], ['cover' => 'Mapped value'], [], null];
        yield 'explicit mapped null and null loader suppress authored fallback' => [new StubContextStruct(null), ['cover' => null], [], [], null];
    }

    public function testNullLoaderStillSuppressesAuthoredValuesWithoutAMapping(): void
    {
        $parent = StoredElementBuilder::create('Sw:Box', 'parent')
            ->withProperty('cover', 'Authored value')
            ->withProvider('cover', BroadcastDistributionConfig::simple())
            ->withSlot('content', [$this->consumer('child', 'cover')])
            ->build();

        $index = $this->resolver()->resolve(
            [$parent],
            ['parent' => ['cover' => null]],
            [],
            cacheContext: new RenderingCacheContext(),
            rootSource: null,
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget(),
        );

        static::assertSame([], $index->all()['parent']->mappingFallbackKeys);
        static::assertSame([], $index->all()['child']->context);
    }

    public function testItemMappingResolvesOncePerItemOfTheEnclosingRepeatedSlot(): void
    {
        $box = $this->itemMappedBox('box', 'product.name');
        $listing = $this->listing([StoredElementBuilder::create('Sw:Section', 'section')->withSlot('main', [$box])->build()]);

        $index = $this->itemResolver()->resolve(
            [$listing],
            ['listing' => ['products' => ['first' => new StubPathStruct(name: 'First'), 'second' => new StubPathStruct(name: 'Second')]]],
            [],
            new RenderingCacheContext(),
            'category',
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget(),
        );

        $delivery = $index->deliveryFor('box');
        static::assertSame([], $delivery->context);
        static::assertCount(2, $delivery->itemDeliveries);
        static::assertSame(['title' => 'First'], $delivery->itemDeliveries[0]->context);
        static::assertSame(['title' => 'Second'], $delivery->itemDeliveries[1]->context);
        static::assertSame([], $index->deliveryFor('section')->itemDeliveries);
    }

    public function testItemsOfATraversableCollectionFollowItsIterationOrder(): void
    {
        $listing = $this->listing([$this->itemMappedBox('box', 'product.name')]);

        $index = $this->itemResolver()->resolve(
            [$listing],
            ['listing' => ['products' => new \ArrayIterator(['a' => new StubPathStruct(name: 'A'), 'b' => new StubPathStruct(name: 'B')])]],
            [],
            new RenderingCacheContext(),
            null,
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget(),
        );

        $itemDeliveries = $index->deliveryFor('box')->itemDeliveries;
        static::assertSame(['title' => 'A'], $itemDeliveries[0]->context);
        static::assertSame(['title' => 'B'], $itemDeliveries[1]->context);
    }

    #[TestDox('takes the items of a search result from its entities, in their order, without iterating the result itself')]
    public function testItemsOfASearchResultAreItsEntities(): void
    {
        $products = new ProductCollection();
        foreach (['B', 'A'] as $name) {
            $product = new SalesChannelProductEntity();
            $product->setId(Uuid::randomHex());
            $product->setName($name);
            $products->add($product);
        }
        $listing = new ProductListingResult('product', 2, $products, null, new Criteria(), Context::createDefaultContext());
        $listing->getEntities()->sort(static fn (ProductEntity $first, ProductEntity $second): int => strcmp((string) $first->getName(), (string) $second->getName()));

        $index = $this->itemResolver()->resolve(
            [$this->listing([$this->itemMappedBox('box', 'product.name')])],
            ['listing' => ['products' => $listing]],
            [],
            new RenderingCacheContext(),
            'category',
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget(),
        );

        static::assertSame(
            [['title' => 'A'], ['title' => 'B']],
            array_map(static fn (ItemDelivery $delivery): array => $delivery->context, $index->deliveryFor('box')->itemDeliveries),
        );
    }

    /**
     * The product slider's loader resolves its products as an entity collection keyed by id, and its template loops
     * over that collection, so item `i` must be the `i`-th entity of its iteration, not of any id order.
     */
    #[TestDox('takes the items of a loaded entity collection in its iteration order')]
    public function testItemsOfALoadedEntityCollectionFollowItsIterationOrder(): void
    {
        $products = new SalesChannelProductCollection();
        foreach (['ff' => 'Last id', '00' => 'First id'] as $idDigits => $name) {
            $product = new SalesChannelProductEntity();
            $product->setId(str_repeat($idDigits, 16));
            $product->setName($name);
            $products->add($product);
        }

        $index = $this->itemResolver()->resolve(
            [$this->listing([$this->itemMappedBox('box', 'product.name')])],
            ['listing' => ['products' => $products]],
            [],
            new RenderingCacheContext(),
            null,
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget(),
        );

        static::assertSame(
            [['title' => 'Last id'], ['title' => 'First id']],
            array_map(static fn (ItemDelivery $delivery): array => $delivery->context, $index->deliveryFor('box')->itemDeliveries),
        );
    }

    /**
     * On a product page the root source and the item source are both `product` and offer the same source, so only
     * the stored scope tells the page's product from the current item.
     */
    #[TestDox('resolves an item mapping against each item and a root mapping in the same slot against the page product')]
    public function testRootAndItemMappingsOfTheSameSourceResolveAgainstTheirOwnScope(): void
    {
        $rootMapped = StoredElementBuilder::create('Sw:Box', 'root-box')
            ->withConsumer('title', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::fromRootPath('product.name'))
            ->build();

        $index = $this->itemResolver()->resolve(
            [$this->listing([$this->itemMappedBox('item-box', 'product.name'), $rootMapped])],
            ['listing' => ['products' => [new StubPathStruct(name: 'A'), new StubPathStruct(name: 'B')]]],
            ['product' => new StubPathStruct(name: 'Page')],
            new RenderingCacheContext(),
            'product',
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget(),
        );

        static::assertSame(
            [['title' => 'A'], ['title' => 'B']],
            array_map(static fn (ItemDelivery $delivery): array => $delivery->context, $index->deliveryFor('item-box')->itemDeliveries),
        );
        static::assertSame([], $index->deliveryFor('item-box')->context);
        static::assertSame(['title' => 'Page'], $index->deliveryFor('root-box')->context);
        static::assertSame([], $index->deliveryFor('root-box')->itemDeliveries);
    }

    #[TestDox('fails on a filled repeated slot inside a repeated slot that renders per item, which the write gate never admits')]
    public function testAFilledRepeatedSlotInsideItemsFails(): void
    {
        $inner = StoredElementBuilder::create('Sw:Listing', 'inner')->withSlot('card', [$this->itemMappedBox('inner-box', 'product.name')])->build();
        $outer = $this->listing([$this->itemMappedBox('box', 'product.name'), $inner]);

        $this->expectExceptionObject(ContentSystemException::nestedRepeatedSlotRendered('inner', 'card'));

        $this->itemResolver()->resolve(
            [$outer],
            ['listing' => ['products' => [new StubPathStruct(name: 'First')]], 'inner' => ['products' => []]],
            [],
            new RenderingCacheContext(),
            'category',
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget(),
        );
    }

    #[TestDox('walks no collection for a repeated slot whose content reads no item')]
    public function testARepeatedSlotWithoutItemMappingsWalksNoCollection(): void
    {
        $unwalkable = new class implements \IteratorAggregate {
            public function getIterator(): \Traversable
            {
                TestCase::fail('The collection must not be walked.');
            }
        };

        $index = $this->itemResolver()->resolve(
            [$this->listing([StoredElementBuilder::create('Sw:Box', 'box')->build()])],
            ['listing' => ['products' => $unwalkable]],
            [],
            new RenderingCacheContext(),
            null,
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget(),
        );

        static::assertSame([], $index->deliveryFor('box')->itemDeliveries);
    }

    #[TestDox('leaves the destination out for an item whose resolved value the candidate type rejects')]
    public function testAnIncompatibleItemValueIsLeftOutForThatItem(): void
    {
        $index = $this->itemResolver()->resolve(
            [$this->listing([$this->itemMappedBox('box', 'product.name')])],
            ['listing' => ['products' => [42, new StubPathStruct(name: 'A')]]],
            [],
            new RenderingCacheContext(),
            null,
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget(),
        );

        $itemDeliveries = $index->deliveryFor('box')->itemDeliveries;
        static::assertSame([], $itemDeliveries[0]->context);
        static::assertSame([], $itemDeliveries[0]->mappingFallbackKeys);
        static::assertSame(['title' => 'A'], $itemDeliveries[1]->context);
    }

    #[TestDox('delivers nothing per item when every item mapping of the element is rejected')]
    public function testOnlyRejectedItemMappingsDeliverNothingPerItem(): void
    {
        $index = $this->itemResolver()->resolve(
            [$this->listing([$this->itemMappedBox('box', 'product.missing')])],
            ['listing' => ['products' => [new StubPathStruct(name: 'A')]]],
            [],
            new RenderingCacheContext(),
            null,
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget(),
        );

        static::assertSame([], $index->deliveryFor('box')->itemDeliveries);
    }

    public function testAValueThatIsNoCollectionYieldsNoItems(): void
    {
        $listing = $this->listing([$this->itemMappedBox('box', 'product.name')]);

        $index = $this->itemResolver()->resolve([$listing], ['listing' => ['products' => 'not a collection']], [], new RenderingCacheContext(), null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame([], $index->deliveryFor('box')->itemDeliveries);
    }

    public function testItemMappingOutsideARepeatedSlotResolvesNothing(): void
    {
        $listing = StoredElementBuilder::create('Sw:Listing', 'listing')
            ->withSlot('header', [$this->itemMappedBox('box', 'product.name')])
            ->build();

        $index = $this->itemResolver()->resolve([$listing], ['listing' => ['products' => [new StubPathStruct(name: 'A')]]], [], new RenderingCacheContext(), null, inlineMappings: new InlineMappingMetadata(), expansionBudget: new InlineMappingExpansionBudget());

        static::assertSame([], $index->deliveryFor('box')->itemDeliveries);
        static::assertSame([], $index->deliveryFor('box')->context);
    }

    public function testItemOutcomesFollowTheRootMappingRules(): void
    {
        $box = StoredElementBuilder::create('Sw:Box', 'box')
            ->withConsumer('title', ContextType::Single, scope: ConsumerScope::Item, source: MappingSourceReference::root('product', 'name'))
            ->withConsumer('subtitle', ContextType::Single, scope: ConsumerScope::Item, source: MappingSourceReference::root('product', 'missing'))
            ->build();
        $listing = $this->listing([$box]);

        $index = $this->itemResolver()->resolve(
            [$listing],
            ['listing' => ['products' => [new StubPathStruct(name: ''), new StubPathStruct(), 'no struct']]],
            [],
            new RenderingCacheContext(),
            null,
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget(),
        );

        $itemDeliveries = $index->deliveryFor('box')->itemDeliveries;
        static::assertSame([], $itemDeliveries[0]->context);
        static::assertSame(['title'], $itemDeliveries[0]->mappingFallbackKeys);
        static::assertSame(['title' => null], $itemDeliveries[1]->context);
        static::assertSame([], $itemDeliveries[1]->mappingFallbackKeys);
        static::assertSame([], $itemDeliveries[2]->context);
        static::assertSame(['title'], $itemDeliveries[2]->mappingFallbackKeys);
    }

    public function testAnItemValueReachesNoProviderOfTheElement(): void
    {
        $box = StoredElementBuilder::create('Sw:Box', 'box')
            ->withConsumer('title', ContextType::Single, scope: ConsumerScope::Item, source: MappingSourceReference::root('product', 'name'))
            ->withProvider('title', BroadcastDistributionConfig::simple())
            ->withSlot('content', [$this->consumer('child', 'title')])
            ->build();

        $index = $this->itemResolver()->resolve(
            [$this->listing([$box])],
            ['listing' => ['products' => [new StubPathStruct(name: 'A')]]],
            [],
            new RenderingCacheContext(),
            null,
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget(),
        );

        static::assertSame(['title' => 'A'], $index->deliveryFor('box')->itemDeliveries[0]->context);
        static::assertArrayNotHasKey('title', $index->deliveryFor('child')->context);
    }

    public function testARootOverlayKeepsTheItemDeliveriesOfItsElement(): void
    {
        $box = StoredElementBuilder::create('Sw:Box', 'box')
            ->withConsumer('title', ContextType::Single, scope: ConsumerScope::Item, source: MappingSourceReference::root('product', 'name'))
            ->withConsumer('page', ContextType::Single, scope: ConsumerScope::Root)
            ->build();

        $index = $this->itemResolver()->resolve(
            [$this->listing([$box])],
            ['listing' => ['products' => [new StubPathStruct(name: 'A')]]],
            ['page' => 'Page'],
            new RenderingCacheContext(),
            null,
            inlineMappings: new InlineMappingMetadata(),
            expansionBudget: new InlineMappingExpansionBudget(),
        );

        $delivery = $index->deliveryFor('box');
        static::assertSame(['page' => 'Page'], $delivery->context);
        static::assertSame(['title' => 'A'], $delivery->itemDeliveries[0]->context);
    }

    #[TestDox('expands a text with an item token once per item, root tokens included, and keeps it out of the working map')]
    public function testItemTokenTextIsExpandedPerItemAndReachesNoProvider(): void
    {
        $text = StoredElementBuilder::create('Sw:Content:Text', 'text')
            ->withProperty('text', '{{map:category.name}}: {{map:item@product.name}}')
            ->withProvider('text', BroadcastDistributionConfig::simple())
            ->withSlot('content', [$this->consumer('child', 'text')])
            ->build();

        $index = $this->itemResolver()->resolve(
            [$this->listing([$text])],
            ['listing' => ['products' => [new StubPathStruct(name: 'A'), new StubPathStruct(name: '<B>')]]],
            ['category' => new StubPathStruct(name: 'Shoes')],
            new RenderingCacheContext(),
            'category',
            $this->inlineMappings([$text]),
            new InlineMappingExpansionBudget(),
        );

        $delivery = $index->deliveryFor('text');
        static::assertSame(['text'], $delivery->itemExpandedKeys);
        static::assertSame(
            [['text' => 'Shoes: A'], ['text' => 'Shoes: &lt;B&gt;']],
            array_map(static fn (ItemDelivery $itemDelivery): array => $itemDelivery->expandedProperties, $delivery->itemDeliveries),
        );
        static::assertSame([], $index->deliveryFor('child')->context);
    }

    #[TestDox('keeps a text expanded per item out of keyed selection, which matches its template text otherwise')]
    public function testKeyedSelectionDoesNotSeeATextExpandedPerItem(): void
    {
        $template = '{{map:item@product.name}}';
        $perItem = StoredElementBuilder::create('Sw:Content:Text', 'per-item')
            ->withProperty('text', $template)
            ->withConsumer('items', ContextType::Single)
            ->build();
        $plain = StoredElementBuilder::create('Sw:Content:Text', 'plain')
            ->withProperty('text', 'plain')
            ->withConsumer('items', ContextType::Single)
            ->build();
        $section = StoredElementBuilder::create('Sw:Section', 'section')
            ->withProperty('items', [$template => 'template-item', 'plain' => 'plain-item'])
            ->withProvider('items', KeyedDistributionConfig::fromArray(['keyProperty' => 'text']))
            ->withSlot('main', [$perItem, $plain])
            ->build();

        $index = $this->itemResolver()->resolve(
            [$this->listing([$section])],
            ['listing' => ['products' => [new StubPathStruct(name: 'A')]]],
            [],
            new RenderingCacheContext(),
            null,
            $this->inlineMappings([$perItem, $plain]),
            new InlineMappingExpansionBudget(),
        );

        static::assertSame(['items' => null], $index->deliveryFor('per-item')->context);
        static::assertSame(['text'], $index->deliveryFor('per-item')->itemExpandedKeys);
        static::assertSame(['items' => 'plain-item'], $index->deliveryFor('plain')->context);
    }

    #[TestDox('expands a text with an item token beside the item mappings of the same element')]
    public function testItemTokenTextAndItemMappingResolvePerItemTogether(): void
    {
        $card = StoredElementBuilder::create('Sw:Card', 'card')
            ->withProperty('caption', '{{map:item@product.name}}!')
            ->withConsumer('title', ContextType::Single, scope: ConsumerScope::Item, source: MappingSourceReference::root('product', 'name'))
            ->build();

        $index = $this->itemResolver()->resolve(
            [$this->listing([$card])],
            ['listing' => ['products' => [new StubPathStruct(name: 'A')]]],
            [],
            new RenderingCacheContext(),
            null,
            $this->inlineMappings([$card]),
            new InlineMappingExpansionBudget(),
        );

        $itemDelivery = $index->deliveryFor('card')->itemDeliveries[0];
        static::assertSame(['title' => 'A'], $itemDelivery->context);
        static::assertSame(['caption' => 'A!'], $itemDelivery->expandedProperties);
    }

    #[TestDox('leaves a text that context is delivered to unexpanded, because delivered context outranks authored text')]
    public function testDeliveredContextOutranksATextWithAnItemToken(): void
    {
        $text = StoredElementBuilder::create('Sw:Content:Text', 'text')
            ->withProperty('text', '{{map:item@product.name}}')
            ->withConsumer('text', ContextType::Single)
            ->build();
        $section = StoredElementBuilder::create('Sw:Section', 'section')
            ->withProperty('text', 'Delivered')
            ->withProvider('text', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$text])
            ->build();

        $index = $this->itemResolver()->resolve(
            [$this->listing([$section])],
            ['listing' => ['products' => [new StubPathStruct(name: 'A')]]],
            [],
            new RenderingCacheContext(),
            null,
            $this->inlineMappings([$text]),
            new InlineMappingExpansionBudget(),
        );

        $delivery = $index->deliveryFor('text');
        static::assertSame(['text' => 'Delivered'], $delivery->context);
        static::assertSame([], $delivery->itemExpandedKeys);
        static::assertSame([], $delivery->itemDeliveries);
    }

    #[TestDox('expands each item against the budget it is handed, so exhaustion aborts the render')]
    public function testPerItemExpansionConsumesTheRenderBudget(): void
    {
        $text = StoredElementBuilder::create('Sw:Content:Text', 'text')->withProperty('text', '{{map:item@product.name}}')->build();
        $item = new StubPathStruct(name: str_repeat('x', InlineMappingExpansionBudget::MAX_PROPERTY_BYTES));

        $this->expectExceptionObject(ContentSystemException::inlineMappingExpansionTooLarge(InlineMappingExpansionBudget::MAX_RENDER_BYTES, 'render'));

        $this->itemResolver()->resolve(
            [$this->listing([$text])],
            ['listing' => ['products' => array_fill(0, 5, $item)]],
            [],
            new RenderingCacheContext(),
            null,
            $this->inlineMappings([$text]),
            new InlineMappingExpansionBudget(),
        );
    }

    /**
     * The authored spans of the elements' string properties, as preparation captures them.
     *
     * @param list<StoredElement> $elements
     */
    private function inlineMappings(array $elements): InlineMappingMetadata
    {
        $tokens = [];
        foreach ($elements as $element) {
            foreach ($element->properties() as $key => $value) {
                $tokens[$element->id][(string) $key] = (new InlineMappingTokenParser())->parse($value->asString());
            }
        }

        return new InlineMappingMetadata($tokens);
    }

    private function itemResolver(): ContextDeliveryResolver
    {
        $candidate = new MappingCandidate('product.name', 'name', '', 'basic', 'string');
        $mappingSources = new TestMappingCandidateRegistry(
            candidates: static fn (string $rootSource): array => match ($rootSource) {
                'product' => ['product.name' => $candidate],
                'category' => ['category.name' => new MappingCandidate('category.name', 'name', '', 'basic', 'string')],
                default => [],
            },
            resolution: static function (string $rootSource, MappingSourceReference $source, MappingSourceResolutionContext $context): MappingSourceResolution {
                $item = $context->rootValues[$source->id] ?? null;
                if (\is_int($item)) {
                    return MappingSourceResolution::resolved($item);
                }

                if ($item instanceof SalesChannelProductEntity) {
                    return MappingSourceResolution::resolved($item->getName());
                }

                if (!$item instanceof StubPathStruct) {
                    return MappingSourceResolution::noValue();
                }

                return MappingSourceResolution::resolved($item->name);
            },
        );
        $listing = new ContentSystemElementTypeSpecification(
            'Sw:Listing',
            'Listing',
            '',
            null,
            null,
            new CopilotSpecification('', []),
            [],
            [
                new SlotSpecification('header', null, [], ''),
                new SlotSpecification('card', null, [], '', new SlotRepeatSpecification('products', 'product')),
            ],
        );

        return $this->deliveryResolver($mappingSources, $this->mappingInspector($mappingSources), new RepeatedSlotResolver(TestElementTypeRegistry::of(['Sw:Listing' => $listing])));
    }

    /**
     * @param list<StoredElement> $cards
     */
    private function listing(array $cards): StoredElement
    {
        return StoredElementBuilder::create('Sw:Listing', 'listing')->withSlot('card', $cards)->build();
    }

    private function itemMappedBox(string $id, string $path): StoredElement
    {
        return StoredElementBuilder::create('Sw:Box', $id)
            ->withConsumer('title', ContextType::Single, scope: ConsumerScope::Item, source: MappingSourceReference::fromRootPath($path))
            ->build();
    }

    private function resolver(): ContextDeliveryResolver
    {
        return $this->resolverWith();
    }

    /**
     * @param list<string> $candidatePaths
     */
    private function resolverWith(array $candidatePaths = [
        'product.cover',
        'product.customFields.material',
        'product.child',
    ], string $candidateValueType = 'string', ?string $propertyValueType = null): ContextDeliveryResolver
    {
        $candidates = [];
        foreach ($candidatePaths as $path) {
            $candidate = new MappingCandidate(
                path: $path,
                label: 'a label',
                description: 'a description',
                group: 'basic',
                valueType: $candidateValueType,
            );
            $candidates[$candidate->source->displayName()] = $candidate;
        }

        $mappingSources = new TestMappingCandidateRegistry(
            candidates: $candidates,
            resolution: static function (string $rootSource, MappingSourceReference $source, MappingSourceResolutionContext $context): MappingSourceResolution {
                $root = $context->rootValues[$source->id] ?? null;
                if ($source->path === null) {
                    return $root === null ? MappingSourceResolution::noValue() : MappingSourceResolution::resolved($root);
                }

                if (!$root instanceof Struct) {
                    return MappingSourceResolution::noValue();
                }

                $result = (new ContextPathResolver())->resolveMappingPathWithPresence($root, explode('.', $source->path));

                return $result['found']
                    ? MappingSourceResolution::resolved($result['value'])
                    : MappingSourceResolution::noValue();
            },
        );

        return $this->deliveryResolver($mappingSources, $this->mappingInspector($mappingSources, $propertyValueType ?? $candidateValueType), new RepeatedSlotResolver(TestElementTypeRegistry::of([])));
    }

    private function deliveryResolver(
        AbstractContentSystemMappingCandidateRegistry $candidates,
        StoredMappingInspector $mappingInspector,
        RepeatedSlotResolver $repeatedSlots,
    ): ContextDeliveryResolver {
        $runtime = new MappingRuntimeResolver($candidates, $mappingInspector);

        return new ContextDeliveryResolver(
            new ContextDistributor(new ContextPathResolver()),
            new ContextPathResolver(),
            $runtime,
            $repeatedSlots,
            new InlineMappingExpander(
                $mappingInspector,
                new InlineMappingTokenParser(),
                new InlineMappingInterpolator($runtime),
                $runtime,
                $repeatedSlots,
            ),
        );
    }

    private function mappingInspector(
        AbstractContentSystemMappingCandidateRegistry $candidates,
        string $coverType = 'string',
        bool $coverMappable = true,
    ): StoredMappingInspector {
        $specifications = [
            'Sw:Section' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Section')->build(),
            'Sw:Box' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Box')
                ->primitive('cover', $coverType, mappable: $coverMappable)
                ->primitive('title', 'string', mappable: true)
                ->primitive('subtitle', 'string', mappable: true)
                ->primitive('text', 'string', mappable: true)
                ->build(),
            'Sw:Card' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Card')
                ->primitive('title', 'string', mappable: true)
                ->primitive('subtitle', 'string', mappable: true)
                ->primitive('caption', 'string', inlineMappable: true)
                ->build(),
            'Sw:Content:Text' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Content:Text')
                ->primitive('text', 'string', mappable: true, inlineMappable: true)
                ->build(),
        ];
        $types = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $types->method('has')->willReturnCallback(static fn (string $name): bool => isset($specifications[$name]));
        $types->method('get')->willReturnCallback(static fn (string $name): ContentSystemElementTypeSpecification => $specifications[$name]);

        return MappingTestFactory::inspector($types, $candidates);
    }

    /**
     * One child mapping `product.<member>` under a root, rendered
     * against a single ambient `product`.
     *
     * @param list<string> $candidatePaths
     */
    private function resolve(StoredElement $child, Struct $ambient, array $candidatePaths = [
        'product.cover',
        'product.customFields.material',
        'product.child',
    ], string $candidateValueType = 'string', ?string $propertyValueType = null): ContextDeliveryIndex
    {
        $root = StoredElementBuilder::create('Sw:Section', 'root-1')
            ->withSlot('main', [$child])
            ->build();

        return $this->resolverWith($candidatePaths, $candidateValueType, $propertyValueType)
            ->resolve(
                [$root],
                [],
                ['product' => $ambient],
                rootSource: 'product',
                cacheContext: new RenderingCacheContext(),
                inlineMappings: new InlineMappingMetadata(),
                expansionBudget: new InlineMappingExpansionBudget()
            );
    }

    private function mappedChild(): StoredElement
    {
        return StoredElementBuilder::create('Sw:Box', 'child-1')
            ->withConsumer(
                'cover',
                ContextType::Single,
                required: false,
                scope: ConsumerScope::Root,
                source: MappingSourceReference::fromRootPath('product.cover'),
            )
            ->build();
    }

    private function rootScopedConsumer(string $id, string $contextKey): StoredElement
    {
        return StoredElementBuilder::create('Sw:Box', $id)
            ->withConsumer($contextKey, ContextType::Single, scope: ConsumerScope::Root)
            ->build();
    }

    private function consumer(string $id, string $contextKey): StoredElement
    {
        return StoredElementBuilder::create('Sw:Box', $id)
            ->withConsumer($contextKey, ContextType::Single)
            ->build();
    }

    private function providerRoot(string $rootId, string $childId, string $value): StoredElement
    {
        return StoredElementBuilder::create('Sw:Section', $rootId)
            ->withProperty('product', $value)
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('main', [$this->consumer($childId, 'product')])
            ->build();
    }
}
