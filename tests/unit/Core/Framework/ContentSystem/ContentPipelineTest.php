<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\ContentSystem\Cache\RenderingCacheContext;
use Shopware\Core\Framework\ContentSystem\ContentPipeline;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Event\ContentTreePreparationEvent;
use Shopware\Core\Framework\ContentSystem\Event\RenderedTreeFinalizationEvent;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextPathResolver;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextType;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\AbstractContentDataLoader;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ConfigCanonicalizer;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ContentDataLoaderResult;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderProvider;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\EntityLoader\EntityLoader;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\EntityLoader\EntityLoaderConfig;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\LoaderConfigSpecification;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\LoaderInputResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ContextDependencyAnalyzer;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\Distribution\BroadcastDistributionConfig;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ProviderDeliveryKeyResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Element\DataRequirement\DataRequirement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\ContentSystem\Layout\Scaffolding\StoredTreePreparer;
use Shopware\Core\Framework\ContentSystem\Layout\Scaffolding\VirtualRootWrapper;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\LayoutReference;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingExpander;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingTokenParser;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingCandidate;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingConsumers;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingRuntimeResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceResolution;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceResolutionContext;
use Shopware\Core\Framework\ContentSystem\Mapping\Provider\AbstractMappingCandidateProvider;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\AbstractContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\ContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\ContentSystem\Output\ElementTreePruner;
use Shopware\Core\Framework\ContentSystem\Output\Index\LoaderValueIdentityFactory;
use Shopware\Core\Framework\ContentSystem\Output\Index\ResolvedValueIndexFactory;
use Shopware\Core\Framework\ContentSystem\Output\Index\ValueFingerprinter;
use Shopware\Core\Framework\ContentSystem\Output\PartialRenderer;
use Shopware\Core\Framework\ContentSystem\Output\SubTreeExtractor;
use Shopware\Core\Framework\ContentSystem\PlaceholderValues;
use Shopware\Core\Framework\ContentSystem\RenderableLayout;
use Shopware\Core\Framework\ContentSystem\Rendering\ContextDeliveryResolver;
use Shopware\Core\Framework\ContentSystem\Rendering\ContextDistributor;
use Shopware\Core\Framework\ContentSystem\Rendering\ElementDataResolver;
use Shopware\Core\Framework\ContentSystem\Rendering\ElementLowering;
use Shopware\Core\Framework\ContentSystem\Rendering\RenderedElement;
use Shopware\Core\Framework\ContentSystem\Rendering\RenderedElementFactory;
use Shopware\Core\Framework\ContentSystem\Rendering\RenderedTreeFactory;
use Shopware\Core\Framework\ContentSystem\Rendering\WiringPlanner;
use Shopware\Core\Framework\ContentSystem\RenderingMode;
use Shopware\Core\Framework\ContentSystem\RenderingSpecification;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\System\Language\ContentSystem\DataLoader\LanguageLoaderConfig;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\ContentSystem\ContentSystemElementTypeSpecificationBuilder;
use Shopware\Core\Test\Stub\ContentSystem\MappingTestFactory;
use Shopware\Core\Test\Stub\ContentSystem\StoredElementBuilder;
use Shopware\Core\Test\Stub\ContentSystem\StubLoaderConfig;
use Shopware\Core\Test\Stub\ContentSystem\StubLoaderConfigSerializer;
use Shopware\Core\Test\Stub\ContentSystem\StubStruct;
use Shopware\Core\Test\Stub\ContentSystem\TestMappingCandidateRegistry;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentPipeline::class)]
class ContentPipelineTest extends TestCase
{
    private ElementLowering $lowering;

    private EventDispatcherInterface&Stub $eventDispatcher;

    private IdsCollection $ids;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->lowering = $this->createLowering([]);
        $this->eventDispatcher = static::createStub(EventDispatcherInterface::class);
    }

    #[DataProvider('supportsRenderingModeProvider')]
    #[TestDox('returns the rendered forest beside the layout reference triple in either rendering mode')]
    public function testLoadReturnsTheRenderedForestAndTheLayoutReference(RenderingMode $mode): void
    {
        $layoutId = $this->ids->get('layout');
        $layout = RenderableLayout::fromEntity($this->createLayoutEntity($layoutId, 'My Layout'));

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $pipeline = $this->createPipeline();
        $specification = new RenderingSpecification([], PlaceholderValues::from([]), new Request());

        $result = $pipeline->load($layout, $specification, new RenderingCacheContext(), $mode, false, Generator::generateSalesChannelContext());

        static::assertArrayHasKey(0, $result->tree);
        static::assertSame('section', $result->tree[0]->component);
        static::assertSame($layoutId, $result->reference->id);
        static::assertSame('My Layout', $result->reference->name);
        static::assertSame('1.0', $result->reference->version);
    }

    /**
     * @param array<string, array<string, mixed>> $expectedResolvedAssignments
     * @param list<string> $expectedIndexedValues
     */
    #[DataProvider('indexesRenderedPropertiesProvider')]
    #[TestDox('builds a value index when the format asks for one and none when it does not')]
    public function testLoadCollectsAValueIndexOnlyWhenAsked(
        RenderingMode $mode,
        array $expectedResolvedAssignments,
        array $expectedIndexedValues,
    ): void {
        $layout = $this->createSingleRootLayout(
            StoredElementBuilder::create('text', 'root-id')->withProperty('title', 'authored-title')->build()
        );

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $specification = new RenderingSpecification([], PlaceholderValues::from([]), new Request());
        $pipeline = $this->createPipeline();

        $requested = $pipeline->load($layout, $specification, new RenderingCacheContext(), $mode, true, Generator::generateSalesChannelContext());
        $notRequested = $pipeline->load($layout, $specification, new RenderingCacheContext(), $mode, false, Generator::generateSalesChannelContext());

        // The flag is a format question, so it decides alone: the index exists in either mode when it is asked
        // for, and never when it is not. What the index HOLDS is the mode's business, and that is what the two
        // rows discriminate, because SKELETON mints no property at all and so has nothing to index.
        $index = $requested->index;
        static::assertNotNull($index);

        // Refs are response-local, so the assignment map is read through the ref rather than asserted on it.
        // Resolving each one also ties the two halves together: an assignment map that lost its property keys
        // while the data map kept the value would satisfy either half read on its own.
        $resolved = [];
        foreach ($index->assignments() as $elementId => $refs) {
            foreach ($refs as $key => $ref) {
                $resolved[$elementId][$key] = $index->value($ref);
            }
        }

        static::assertSame($expectedResolvedAssignments, $resolved);
        // The data map holds nothing beyond what the assignments point at, so no orphan ref is served.
        static::assertSame($expectedIndexedValues, array_values($index->data()));
        static::assertNull($notRequested->index);
    }

    #[DataProvider('supportsRenderingModeProvider')]
    #[TestDox('renders the forest a preparation subscriber put back instead of the loaded layout')]
    public function testLoadRendersTreeReplacedDuringPreparation(RenderingMode $mode): void
    {
        $layout = RenderableLayout::fromEntity($this->createLayoutEntity($this->ids->get('layout')));

        // Fixture guard: the layout must not already contain the injected element.
        static::assertSame([], array_filter(
            $this->collectStoredIds($layout->elements),
            static fn (string $id): bool => $id === 'injected-id'
        ));

        $injected = StoredElementBuilder::create('injected', 'injected-id')->build();
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ContentTreePreparationEvent::class,
            static function (ContentTreePreparationEvent $event) use ($injected): void {
                $event->replaceTree([$injected]);
            }
        );

        $pipeline = $this->createPipeline($dispatcher);
        $specification = new RenderingSpecification([], PlaceholderValues::from([]), new Request());

        $result = $pipeline->load($layout, $specification, new RenderingCacheContext(), $mode, false, Generator::generateSalesChannelContext());

        $elements = $result->tree;
        static::assertCount(1, $elements);
        static::assertSame('injected-id', $elements[0]->id);
    }

    #[TestDox('exposes the layout roots to preparation subscribers, before the virtual-root wrap')]
    public function testPreparationSubscribersSeeTheRootsBeforeVirtualRootWrapping(): void
    {
        $layout = $this->createSingleRootLayout(StoredElementBuilder::create('section', 'root-id')->build());
        $specification = new RenderingSpecification(
            [new DataRequirement('language', 'language', new LanguageLoaderConfig())],
            PlaceholderValues::from([]),
            new Request()
        );

        $observed = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ContentTreePreparationEvent::class,
            function (ContentTreePreparationEvent $event) use (&$observed): void {
                $observed = $this->collectStoredIds($event->tree());
            }
        );

        $this->createPipeline($dispatcher)->load(
            $layout,
            $specification,
            new RenderingCacheContext(),
            RenderingMode::SKELETON,
            false,
            Generator::generateSalesChannelContext()
        );

        // Fixture guard: without page-level data requirements the pipeline never wraps at all.
        static::assertTrue((new VirtualRootWrapper())->requiresWrapping($specification, $layout->elements));

        static::assertSame(['root-id'], $observed);
    }

    public function testFullRenderPreservesOversizedLiteralMappingText(): void
    {
        $tree = $this->renderOversizedLiteralMappingText(null);
        static::assertSame('Product prod-1', $this->renderedElement($tree, 'target-id')->properties['title']);
        static::assertSame(str_repeat('x', InlineMappingTokenParser::MAX_INPUT_BYTES) . '{{map:product.name}}', $this->renderedElement($tree, 'sibling-id')->properties['literal']);
    }

    public function testPartialRenderDropsTheOversizedLiteralSibling(): void
    {
        $tree = $this->renderOversizedLiteralMappingText('target-id');
        static::assertCount(1, $tree);
        static::assertSame('target-id', $tree[0]->id);
        static::assertSame('Product prod-1', $tree[0]->properties['title']);
    }

    public function testInlineParserFailureAbortsRendering(): void
    {
        $root = StoredElementBuilder::create('text', 'root-id')
            ->withProperty('title', '{{map:product.name}} {{map:' . str_repeat('x', 500) . '}}')
            ->build();
        $pipeline = $this->createPipeline();
        $layout = $this->createSingleRootLayout($root);
        $specification = new RenderingSpecification([], PlaceholderValues::from([]), new Request());
        $context = Generator::generateSalesChannelContext();
        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);
        $previousLimit = ini_get('pcre.backtrack_limit');
        static::assertNotFalse($previousLimit);
        static::assertNotFalse(ini_set('pcre.backtrack_limit', '100'));

        try {
            $this->expectExceptionObject(ContentSystemException::inlineMappingParsingFailed('scan tokens in', 'Backtrack limit exhausted'));

            $pipeline->load($layout, $specification, new RenderingCacheContext(), RenderingMode::FULL, false, $context);
        } finally {
            static::assertNotFalse(ini_set('pcre.backtrack_limit', $previousLimit));
        }
    }

    #[TestDox('exposes unresolved placeholders to preparation subscribers')]
    public function testPreparationSubscribersSeeUnresolvedPlaceholders(): void
    {
        $root = StoredElementBuilder::create('text', 'root-id')
            ->withProperty('title', '{{productId}}')
            ->build();
        $layout = $this->createSingleRootLayout($root);
        $specification = new RenderingSpecification(
            [],
            PlaceholderValues::from(['productId' => 'resolved-product']),
            new Request()
        );

        $observed = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ContentTreePreparationEvent::class,
            static function (ContentTreePreparationEvent $event) use (&$observed): void {
                $observed = $event->tree()[0]->property('title')?->asString();
            }
        );

        $result = $this->createPipeline($dispatcher)->load(
            $layout,
            $specification,
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        static::assertSame('{{productId}}', $observed);
        // Fixture guard: the placeholder really was resolvable, so the step ran after the dispatch.
        $elements = $result->tree;
        static::assertSame('resolved-product', $elements[0]->properties['title']);
    }

    #[TestDox('exposes an unreduced language map to preparation subscribers')]
    public function testPreparationSubscribersSeeTheLanguageMap(): void
    {
        $root = StoredElementBuilder::create('text', 'root-id')
            ->withProperty('headline', [Defaults::LANGUAGE_SYSTEM => 'anchor copy'])
            ->build();
        $layout = $this->createSingleRootLayout($root);

        $observed = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ContentTreePreparationEvent::class,
            static function (ContentTreePreparationEvent $event) use (&$observed): void {
                $observed = $event->tree()[0]->property('headline')?->jsonSerialize();
            }
        );

        $result = $this->createPipeline($dispatcher)->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request()),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        static::assertSame([Defaults::LANGUAGE_SYSTEM => 'anchor copy'], $observed);
        // Fixture guard: the map really was reducible, so the step ran after the dispatch.
        static::assertSame('anchor copy', $result->tree[0]->properties['headline']);
    }

    /**
     * The context is the pipeline's own argument rather than anything it derives, and only a chain the
     * default context does not carry can tell the two apart: reducing against a fabricated default would
     * serve the anchor entry here.
     */
    #[TestDox('reduces a language map against the sales-channel context load() received')]
    public function testLoadReducesAgainstTheContextItReceived(): void
    {
        $root = StoredElementBuilder::create('text', 'root-id')
            ->withProperty('headline', [
                Defaults::LANGUAGE_SYSTEM => 'anchor copy',
                'language-child' => 'child copy',
            ])
            ->build();
        $layout = $this->createSingleRootLayout($root);

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $result = $this->createPipeline()->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request()),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext(
                new Context(new SystemSource(), [], Defaults::CURRENCY, ['language-child', Defaults::LANGUAGE_SYSTEM])
            )
        );

        static::assertSame('child copy', $result->tree[0]->properties['headline']);
    }

    #[TestDox('parses listener-added text before placeholder substitution and uses its token to load page data')]
    public function testPreparationListenerTextIsParsedAndSubstitutedBeforeMappingDependenciesAreDerived(): void
    {
        $layout = $this->createSingleRootLayout(StoredElementBuilder::create('section', 'root-id')->build());
        $loader = $this->createMock(AbstractContentDataLoader::class);
        $loader->method('configSpecification')->willReturn(new LoaderConfigSpecification([]));
        $loader->expects($this->once())
            ->method('load')
            ->willReturn(ContentDataLoaderResult::cached(new StubStruct(), 'product-1'));
        $this->lowering = $this->createLowering(['product' => $loader]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ContentTreePreparationEvent::class,
            static function (ContentTreePreparationEvent $event): void {
                $event->replaceTree([
                    StoredElementBuilder::create('text', 'listener-text')
                        ->withProperty('title', '{{query}} {{map:product.name}}')
                        ->build(),
                ]);
            }
        );
        $specification = new RenderingSpecification(
            [new DataRequirement('product', 'product', new StubLoaderConfig())],
            PlaceholderValues::from(['query' => 'Listener text {{map:product.name}}']),
            new Request(),
            rootSource: 'product',
        );

        $result = $this->createPipeline($dispatcher)->load(
            $layout,
            $specification,
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext(),
        );

        static::assertSame('Listener text {{map:product.name}} ', $result->tree[0]->properties['title']);
    }

    #[TestDox('orders preparation, page loading, inline expansion, and finalization')]
    public function testInlineMappingRunsAfterPreparedTextAndPageRequirementsLoadBeforeFinalization(): void
    {
        $order = [];
        $source = MappingSourceReference::root('product', 'name');
        $candidate = new MappingCandidate('product.name', 'Product name', '', 'basic', 'string', source: $source);
        $candidateRegistry = new TestMappingCandidateRegistry(
            candidates: ['product.name' => $candidate],
            resolution: static function (string $rootSource, MappingSourceReference $source, MappingSourceResolutionContext $context) use (&$order): MappingSourceResolution {
                $order[] = 'inline expansion';

                return MappingSourceResolution::resolved('Mapped product');
            },
        );

        $loader = $this->createMock(AbstractContentDataLoader::class);
        $loader->method('configSpecification')->willReturn(new LoaderConfigSpecification([]));
        $loader->expects($this->once())
            ->method('load')
            ->willReturnCallback(static function () use (&$order): ContentDataLoaderResult {
                $order[] = 'page requirement loading';

                return ContentDataLoaderResult::cached(new StubStruct(), 'product-1');
            });
        $this->lowering = $this->createLowering(['product' => $loader], $candidateRegistry);

        $layout = $this->createSingleRootLayout(StoredElementBuilder::create('section', 'root-id')->build());
        $finalizedText = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ContentTreePreparationEvent::class, static function (ContentTreePreparationEvent $event) use (&$order): void {
            $order[] = 'preparation event';
            $event->replaceTree([
                StoredElementBuilder::create('text', 'listener-text')
                    ->withProperty('title', '{{greeting}} {{map:product.name}}')
                    ->build(),
            ]);
        });
        $dispatcher->addListener(RenderedTreeFinalizationEvent::class, static function (RenderedTreeFinalizationEvent $event) use (&$order, &$finalizedText): void {
            $order[] = 'rendered-tree finalization';
            $finalizedText = $event->tree()[0]->properties['title'];
        });

        $this->createPipeline($dispatcher)->load(
            $layout,
            new RenderingSpecification(
                [new DataRequirement('product', 'product', new StubLoaderConfig())],
                PlaceholderValues::from(['greeting' => 'Hello']),
                new Request(),
                rootSource: 'product',
            ),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext(),
        );

        static::assertSame('Hello Mapped product', $finalizedText);
        static::assertSame([
            'preparation event',
            'page requirement loading',
            'inline expansion',
            'rendered-tree finalization',
        ], $order);
    }

    /**
     * The selected entry is not the anchor and its token sits at another offset than the anchor's, so a span
     * captured before reduction, or on the anchor entry, cannot produce the served text.
     */
    #[TestDox('expands an inline mapping token inside the selected entry of a translatable property')]
    public function testInlineMappingExpandsInsideTheSelectedTranslationEntry(): void
    {
        $candidate = new MappingCandidate('product.name', 'Product name', '', 'basic', 'string', source: MappingSourceReference::root('product', 'name'));
        $this->lowering = $this->createLowering([], new TestMappingCandidateRegistry(
            candidates: ['product.name' => $candidate],
            resolution: MappingSourceResolution::resolved('Mapped product'),
        ));
        $layout = $this->createSingleRootLayout(
            StoredElementBuilder::create('text', 'root-id')
                ->withProperty('body', [
                    Defaults::LANGUAGE_SYSTEM => '{{map:product.name}} anchor copy',
                    'language-child' => 'Child copy for {{map:product.name}}!',
                ])
                ->build(),
        );

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $result = $this->createPipeline()->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request(), rootSource: 'product'),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext(
                new Context(new SystemSource(), [], Defaults::CURRENCY, ['language-child', Defaults::LANGUAGE_SYSTEM])
            ),
        );

        static::assertSame('Child copy for Mapped product!', $result->tree[0]->properties['body']);
    }

    public function testInlineMappingProviderErrorAbortsRendering(): void
    {
        $failure = new \TypeError('provider resolution failed');
        $provider = static::createStub(AbstractMappingCandidateProvider::class);
        $provider->method('supports')->willReturn(true);
        $provider->method('provide')->willReturn([new MappingCandidate('product.name', 'Product name', '', 'basic', 'string')]);
        $provider->method('resolveRootSource')->willThrowException($failure);
        $this->lowering = $this->createLowering([], new ContentSystemMappingCandidateRegistry([$provider], new NullLogger()));
        $layout = $this->createSingleRootLayout(
            StoredElementBuilder::create('text', 'root-id')->withProperty('title', 'Hello {{map:product.name}}!')->build(),
        );

        try {
            $this->createPipeline()->load(
                $layout,
                new RenderingSpecification([], PlaceholderValues::from([]), new Request(), rootSource: 'product'),
                new RenderingCacheContext(),
                RenderingMode::FULL,
                false,
                Generator::generateSalesChannelContext(),
            );
            static::fail('Expected the provider failure to escape unchanged.');
        } catch (\TypeError $exception) {
            static::assertSame($failure, $exception);
        }
    }

    public function testInlineMappingExpansionLimitAbortsRendering(): void
    {
        $provider = static::createStub(AbstractMappingCandidateProvider::class);
        $provider->method('supports')->willReturn(true);
        $provider->method('provide')->willReturn([new MappingCandidate('product.name', 'Product name', '', 'basic', 'string')]);
        $provider->method('resolveRootSource')->willReturn(MappingSourceResolution::resolved(str_repeat('x', 65536)));
        $this->lowering = $this->createLowering([], new ContentSystemMappingCandidateRegistry([$provider], new NullLogger()));
        $layout = $this->createSingleRootLayout(
            StoredElementBuilder::create('text', 'root-id')->withProperty('title', str_repeat('{{map:product.name}}', 17))->build(),
        );

        $this->expectExceptionObject(ContentSystemException::inlineMappingExpansionTooLarge(1048576, 'property'));

        $this->createPipeline()->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request(), rootSource: 'product'),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext(),
        );
    }

    #[TestDox('exposes unexpanded redistribute consumers to preparation subscribers')]
    public function testPreparationSubscribersSeeUnexpandedRedistributeConsumers(): void
    {
        // The child is what makes the derivation observable at all: the rendered model carries no context
        // wiring, so the only evidence a provider was derived is the value it delivered to a child.
        $child = StoredElementBuilder::create('text', 'child-id')
            ->withConsumer('product', ContextType::Single)
            ->build();
        $root = StoredElementBuilder::create('section', 'root-id')
            ->withConsumer('product', ContextType::Single, redistribute: true)
            ->withProperty('product', 'product-payload')
            ->withSlot('default', [$child])
            ->build();
        $layout = $this->createSingleRootLayout($root);

        $observed = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ContentTreePreparationEvent::class,
            static function (ContentTreePreparationEvent $event) use (&$observed): void {
                $observed = array_keys($event->tree()[0]->contextDefinitions->getAllProviders());
            }
        );

        $result = $this->createPipeline($dispatcher)->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request()),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        static::assertSame([], $observed);
        // Fixture guard: the consumer really did redistribute, so the step ran after the dispatch.
        static::assertSame('product-payload', $this->renderedElement($result->tree, 'child-id')->properties['product']);
    }

    #[TestDox('carries the expanded redistribute provider into the tree the pipeline renders')]
    public function testRedistributeExpansionResultReachesTheRenderedTree(): void
    {
        $consumer = StoredElementBuilder::create('text', 'consumer-id')
            ->withConsumer('product', ContextType::Single)
            ->build();
        $redistributor = StoredElementBuilder::create('section', 'redistributor-id')
            ->withConsumer('product', ContextType::Single, redistribute: true)
            ->withProperty('product', 'product-payload')
            ->withSlot('default', [$consumer])
            ->build();
        $layout = $this->createSingleRootLayout($redistributor);

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $result = $this->createPipeline()->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request()),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        // Fixture guard: the authored tree declares no provider at all, so the only way the payload
        // can reach the child is through the provider the expansion derives.
        static::assertSame([], $redistributor->contextDefinitions->getAllProviders());
        static::assertNull($consumer->property('product'));

        static::assertSame('product-payload', $this->renderedElement($result->tree, 'consumer-id')->properties['product']);
    }

    #[TestDox('carries context down a second redistribution hop to a grandchild')]
    public function testRedistributionChainsToAGrandchild(): void
    {
        $grandchild = StoredElementBuilder::create('text', 'grandchild-id')
            ->withConsumer('product', ContextType::Single)
            ->build();
        $middle = StoredElementBuilder::create('section', 'middle-id')
            ->withConsumer('product', ContextType::Single, redistribute: true)
            ->withSlot('default', [$grandchild])
            ->build();
        $layout = $this->createSingleRootLayout(
            StoredElementBuilder::create('section', 'root-id')
                ->withProvider('product', BroadcastDistributionConfig::simple())
                ->withProperty('product', 'product-payload')
                ->withSlot('default', [$middle])
                ->build()
        );

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $result = $this->createPipeline()->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request()),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        // Fixture guard: the middle element stores nothing of its own, so the only value it can
        // redistribute is the one the root delivers to it — this is a genuine two-hop chain.
        static::assertNull($middle->property('product'));

        static::assertSame('product-payload', $this->renderedElement($result->tree, 'grandchild-id')->properties['product']);
    }

    #[TestDox('carries context down a second redistribution hop that renames the key for children')]
    public function testRedistributionChainsToAGrandchildUnderAConsumerAlias(): void
    {
        $grandchild = StoredElementBuilder::create('text', 'grandchild-id')
            ->withConsumer('product', ContextType::Single)
            ->build();
        $middle = StoredElementBuilder::create('section', 'middle-id')
            ->withConsumer('featuredProduct', ContextType::Single, redistribute: true, consumerAlias: 'product')
            ->withSlot('default', [$grandchild])
            ->build();
        $layout = $this->createSingleRootLayout(
            StoredElementBuilder::create('section', 'root-id')
                ->withProvider('featuredProduct', BroadcastDistributionConfig::simple())
                ->withProperty('featuredProduct', 'product-payload')
                ->withSlot('default', [$middle])
                ->build()
        );

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $result = $this->createPipeline()->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request()),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        // Fixture guard: the middle element stores nothing of its own, so the derived provider has to
        // read back the value the root delivered under the accepted key, not under the alias.
        static::assertNull($middle->property('featuredProduct'));
        static::assertNull($middle->property('product'));

        static::assertSame('product-payload', $this->renderedElement($result->tree, 'grandchild-id')->properties['product']);
    }

    #[TestDox('delivers the same value whether a container redistributes or wires accept and provide by hand')]
    public function testRedistributeShorthandMatchesTheManualAcceptAndProvidePair(): void
    {
        $shorthandChild = StoredElementBuilder::create('text', 'shorthand-child-id')
            ->withConsumer('product', ContextType::Single)
            ->build();
        $shorthand = StoredElementBuilder::create('section', 'shorthand-id')
            ->withConsumer('featuredProduct', ContextType::Single, redistribute: true, consumerAlias: 'product')
            ->withSlot('default', [$shorthandChild])
            ->build();

        $manualChild = StoredElementBuilder::create('text', 'manual-child-id')
            ->withConsumer('product', ContextType::Single)
            ->build();
        $manual = StoredElementBuilder::create('section', 'manual-id')
            ->withConsumer('featuredProduct', ContextType::Single)
            ->withProvider('featuredProduct', BroadcastDistributionConfig::aliased('product'))
            ->withSlot('default', [$manualChild])
            ->build();

        $layout = $this->createSingleRootLayout(
            StoredElementBuilder::create('section', 'root-id')
                ->withProvider('featuredProduct', BroadcastDistributionConfig::simple())
                ->withProperty('featuredProduct', 'product-payload')
                ->withSlot('default', [$shorthand, $manual])
                ->build()
        );

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $result = $this->createPipeline()->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request()),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        // Fixture guard: the two containers differ only in how they are wired — neither holds a value.
        static::assertNull($shorthand->property('featuredProduct'));
        static::assertNull($manual->property('featuredProduct'));

        static::assertSame('product-payload', $this->renderedElement($result->tree, 'shorthand-child-id')->properties['product']);
        static::assertSame('product-payload', $this->renderedElement($result->tree, 'manual-child-id')->properties['product']);
    }

    /**
     * The derived provider carries an alias only where the redistributing consumer renamed the key, and the
     * rendered model shows that as the property key the grandchild receives the value under. A derivation
     * that always carried the alias would deliver nothing in the un-aliased case; one that never carried it
     * would deliver nothing in the aliased case.
     */
    #[DataProvider('derivesProviderKeyOnlyWhereAliasedProvider')]
    #[TestDox('derives a redistribute provider that renames the key for children only where an alias was declared')]
    public function testDerivedRedistributeProviderRenamesTheKeyOnlyWhereAliased(?string $consumerAlias, string $expectedDeliveredKey): void
    {
        $middle = StoredElementBuilder::create('section', 'middle-id')
            ->withConsumer('featuredProduct', ContextType::Single, redistribute: true, consumerAlias: $consumerAlias)
            ->withSlot('default', [
                StoredElementBuilder::create('text', 'grandchild-id')
                    ->withConsumer($consumerAlias ?? 'featuredProduct', ContextType::Single)
                    ->build(),
            ])
            ->build();
        $layout = $this->createSingleRootLayout(
            StoredElementBuilder::create('section', 'root-id')
                ->withProvider('featuredProduct', BroadcastDistributionConfig::simple())
                ->withProperty('featuredProduct', 'product-payload')
                ->withSlot('default', [$middle])
                ->build()
        );

        // Fixture guard: the middle element authors no provider, so the only provider that can appear
        // in the served response is the one the redistribution derivation produced.
        static::assertSame([], $middle->contextDefinitions->getAllProviders());

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $result = $this->createPipeline()->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request()),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        $grandchild = $this->renderedElement($result->tree, 'grandchild-id');

        static::assertArrayHasKey($expectedDeliveredKey, $grandchild->properties);
        static::assertSame('product-payload', $grandchild->properties[$expectedDeliveredKey]);
    }

    #[TestDox('exposes the unpruned layout tree to preparation subscribers, before the partial prune')]
    public function testPreparationSubscribersSeeTheUnprunedTree(): void
    {
        $observed = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ContentTreePreparationEvent::class,
            function (ContentTreePreparationEvent $event) use (&$observed): void {
                $observed = $this->collectStoredIds($event->tree());
            }
        );

        $specification = new RenderingSpecification([], PlaceholderValues::from([]), new Request(), 'target-id');

        $this->createPipeline($dispatcher)->load(
            $this->createPartialRenderLayout(),
            $specification,
            new RenderingCacheContext(),
            RenderingMode::SKELETON,
            false,
            Generator::generateSalesChannelContext()
        );

        // The sibling is what the prune drops: seeing it proves the prune had not run yet.
        static::assertSame(['root-id', 'target-id', 'sibling-id'], $observed);
    }

    #[TestDox('exposes the layout roots to finalization subscribers, after the virtual-root unwrap')]
    public function testFinalizationSubscribersSeeTheRootsAfterVirtualRootUnwrapping(): void
    {
        $layout = $this->createSingleRootLayout(StoredElementBuilder::create('section', 'root-id')->build());
        $specification = new RenderingSpecification(
            [new DataRequirement('language', 'language', new LanguageLoaderConfig())],
            PlaceholderValues::from([]),
            new Request()
        );

        $observed = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            RenderedTreeFinalizationEvent::class,
            function (RenderedTreeFinalizationEvent $event) use (&$observed): void {
                $observed = $this->collectRenderedIds($event->tree());
            }
        );

        $this->createPipeline($dispatcher)->load(
            $layout,
            $specification,
            new RenderingCacheContext(),
            RenderingMode::SKELETON,
            false,
            Generator::generateSalesChannelContext()
        );

        // Fixture guard: without page-level data requirements there is no virtual root to unwrap.
        static::assertTrue((new VirtualRootWrapper())->requiresWrapping($specification, $layout->elements));

        static::assertSame(['root-id'], $observed);
    }

    #[TestDox('exposes the extracted partial-render subtree to finalization subscribers')]
    public function testFinalizationSubscribersSeeTheExtractedSubtree(): void
    {
        $layout = $this->createPartialRenderLayout();

        $target = $this->findStoredChild($layout->elements[0], 'target-id');

        $observed = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            RenderedTreeFinalizationEvent::class,
            function (RenderedTreeFinalizationEvent $event) use (&$observed): void {
                $observed = $this->collectRenderedIds($event->tree());
            }
        );

        $specification = new RenderingSpecification([], PlaceholderValues::from([]), new Request(), 'target-id');

        $this->createPipeline($dispatcher)->load(
            $layout,
            $specification,
            new RenderingCacheContext(),
            RenderingMode::SKELETON,
            false,
            Generator::generateSalesChannelContext()
        );

        // Fixture guard: the target consumes context, so the prune keeps its ancestor and the
        // extract has an ancestor left to remove.
        static::assertNotNull($target);
        static::assertTrue((new ContextDependencyAnalyzer())->requiresParentData($target));

        static::assertSame(['target-id'], $observed);
    }

    #[TestDox('hands finalization subscribers the rendered element model')]
    public function testFinalizationSubscribersSeeTheRenderedModel(): void
    {
        $layout = $this->createSingleRootLayout(
            StoredElementBuilder::create('text', 'root-id')->withProperty('title', 'authored-title')->build()
        );

        $observed = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            RenderedTreeFinalizationEvent::class,
            static function (RenderedTreeFinalizationEvent $event) use (&$observed): void {
                $observed = array_map(
                    static fn (RenderedElement $element): array => [$element::class, $element->id, $element->component, $element->properties],
                    $event->tree()
                );
            }
        );

        $this->createPipeline($dispatcher)->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request()),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        // `tree()` declares a bare `array` return, so only the annotation says what is inside it: the element
        // class is carried in the projection because nothing at runtime guarantees it. `properties` beside it
        // is the rendered model's raw unwrapped value, which a StoredElement holds only wrapped and behind
        // `property()`, and the id separates the layout root from a virtual-root wrapper or another branch.
        static::assertSame(
            [[RenderedElement::class, 'root-id', 'text', ['title' => 'authored-title']]],
            $observed
        );
    }

    #[TestDox('serves the forest a finalization subscriber put back instead of the rendered one')]
    public function testLoadServesTheTreeReplacedDuringFinalization(): void
    {
        $root = StoredElementBuilder::create('text', 'root-id')
            ->withProperty('title', 'authored-title')
            ->build();
        $layout = $this->createSingleRootLayout($root);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            RenderedTreeFinalizationEvent::class,
            static function (RenderedTreeFinalizationEvent $event): void {
                $event->replaceTree([$event->tree()[0]->withProperty('title', 'replaced-title')]);
            }
        );

        $result = $this->createPipeline($dispatcher)->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request()),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        // Fixture guard: the authored value differs from the replacement, so the served title can only
        // read 'replaced-title' if the result carries the forest the subscriber handed back.
        static::assertSame('authored-title', $root->property('title')?->asString());

        $elements = $result->tree;
        static::assertCount(1, $elements);
        static::assertSame('replaced-title', $elements[0]->properties['title']);
    }

    #[TestDox('builds the value index over the forest a finalization subscriber put back')]
    public function testValueIndexIsBuiltOverTheTreeReplacedDuringFinalization(): void
    {
        $layout = $this->createSingleRootLayout(
            StoredElementBuilder::create('text', 'root-id')->withProperty('title', 'authored-title')->build()
        );

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            RenderedTreeFinalizationEvent::class,
            static function (RenderedTreeFinalizationEvent $event): void {
                $event->replaceTree([$event->tree()[0]->withProperty('title', 'replaced-title')]);
            }
        );

        $result = $this->createPipeline($dispatcher)->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request()),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            true,
            Generator::generateSalesChannelContext()
        );

        // The authored value differs from the replacement, so the index can only resolve 'replaced-title' if it
        // was built over the forest the subscriber handed back rather than the one the render produced.
        $index = $result->index;
        static::assertNotNull($index);
        static::assertSame('replaced-title', $index->value($index->assignments()['root-id']['title']));
    }

    #[TestDox('builds the value index over the extracted partial-render subtree only')]
    public function testValueIndexIsBuiltOverTheExtractedPartialRenderSubtree(): void
    {
        $target = StoredElementBuilder::create('text', 'target-id')
            ->withConsumer('product', ContextType::Single)
            ->withProperty('title', 'target-title')
            ->build();
        $sibling = StoredElementBuilder::create('text', 'sibling-id')->withProperty('title', 'sibling-title')->build();
        $root = StoredElementBuilder::create('text', 'root-id')
            ->withProperty('title', 'root-title')
            ->withSlot('default', [$target, $sibling])
            ->build();
        $layout = $this->createSingleRootLayout($root);

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $result = $this->createPipeline()->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request(), 'target-id'),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            true,
            Generator::generateSalesChannelContext()
        );

        // The target consumes context, so the prune keeps the root above it and the lowered tree still carries
        // that root and its title. Only the extract removes it, so an index over the lowered tree would
        // assign 'root-id' as well.
        $index = $result->index;
        static::assertNotNull($index);
        static::assertSame(['target-id'], array_keys($index->assignments()));
    }

    #[TestDox('serves an element a finalization subscriber added to the forest')]
    public function testLoadServesAnElementAddedDuringFinalization(): void
    {
        $layout = $this->createSingleRootLayout(StoredElementBuilder::create('text', 'root-id')->build());

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            RenderedTreeFinalizationEvent::class,
            static function (RenderedTreeFinalizationEvent $event): void {
                $event->replaceTree([
                    ...$event->tree(),
                    new RenderedElement('added-id', 'text', ['title' => 'added-title']),
                ]);
            }
        );

        $result = $this->createPipeline($dispatcher)->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request()),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        // Fixture guard: the added element exists nowhere in the stored tree, so it can only reach the result
        // by being minted inside the subscriber.
        static::assertSame(['root-id'], $this->collectStoredIds($layout->elements));

        static::assertSame(['root-id', 'added-id'], $this->collectRenderedIds($result->tree));
        static::assertSame('added-title', $this->renderedElement($result->tree, 'added-id')->properties['title']);
    }

    #[TestDox('delivers a derived redistribute provider to a child inside the surviving partial-render subtree')]
    public function testRedistributeDerivationSurvivesThePartialPrune(): void
    {
        $consumer = StoredElementBuilder::create('text', 'consumer-id')
            ->withConsumer('product', ContextType::Single)
            ->build();
        $redistributor = StoredElementBuilder::create('section', 'redistributor-id')
            ->withConsumer('product', ContextType::Single, redistribute: true)
            ->withProperty('product', 'product-payload')
            ->withSlot('default', [$consumer])
            ->build();
        $layout = $this->createSingleRootLayout(
            StoredElementBuilder::create('section', 'root-id')
                ->withSlot('default', [
                    $redistributor,
                    StoredElementBuilder::create('text', 'sibling-id')->build(),
                ])
                ->build()
        );

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $result = $this->createPipeline()->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request(), 'redistributor-id'),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        // Fixture guard: the authored tree declares no provider, so only the derived one can carry the
        // payload down, and the sibling proves the prune really ran.
        static::assertSame([], $redistributor->contextDefinitions->getAllProviders());

        // Why this test exists: the derivation moved from the pre-prune forest onto the surviving tree.
        // That is safe today only because the derivation is node-local and the prune never rewrites a
        // survivor's wiring. This test fails when a future change makes the derivation depend on a node
        // the prune has removed.
        static::assertSame(['redistributor-id', 'consumer-id'], $this->collectRenderedIds($result->tree));
        static::assertSame('product-payload', $this->renderedElement($result->tree, 'consumer-id')->properties['product']);
    }

    #[TestDox('never loads the data a subtree the partial prune discards would have required')]
    public function testPartialRenderDoesNotHydrateThePrunedAwaySibling(): void
    {
        $target = StoredElementBuilder::create('text', 'target-id')->build();
        $discarded = StoredElementBuilder::create('text', 'discarded-id')
            ->withDataRequirement('language', 'language', new LanguageLoaderConfig())
            ->build();
        $layout = $this->createSingleRootLayout(
            StoredElementBuilder::create('section', 'root-id')
                ->withSlot('default', [$target, $discarded])
                ->build()
        );

        $loads = 0;
        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('configSpecification')->willReturn(new LoaderConfigSpecification([]));
        $loader->method('load')->willReturnCallback(
            function () use (&$loads): ContentDataLoaderResult {
                ++$loads;

                return ContentDataLoaderResult::cached(new StubStruct(), 'language-1');
            }
        );
        $this->lowering = $this->createLowering(['language' => $loader]);

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $result = $this->createPipeline()->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request(), 'target-id'),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        // Fixture guard: the target needs no parent data, so the prune stops at it and the sibling
        // carrying the requirement is what the prune drops.
        static::assertFalse((new ContextDependencyAnalyzer())->requiresParentData($target));
        static::assertArrayHasKey('language', $discarded->dataRequirements);

        static::assertSame(['target-id'], $this->collectRenderedIds($result->tree));
        static::assertSame(0, $loads);
    }

    /**
     * The exclusivity pin at the pipeline seam, and the replacement for the virtual root's broadcast. The two
     * roots declare the SAME page-level key and differ only in consumer scope, so a run that still broadcast
     * page context from the wrapper would fill both maps and the second assertion would fail.
     */
    #[TestDox('delivers a page-level data requirement to a root-scoped consumer and not to a parent-scope one')]
    public function testPageLevelDataRequirementReachesARootScopedConsumerOnly(): void
    {
        $rootScoped = StoredElementBuilder::create('section', 'root-scoped-id')
            ->withConsumer('language', ContextType::Single, scope: ConsumerScope::Root)
            ->build();
        $parentScoped = StoredElementBuilder::create('section', 'parent-scoped-id')
            ->withConsumer('language', ContextType::Single)
            ->build();
        $layout = RenderableLayout::create(
            LayoutReference::create($this->ids->get('layout'), 'Scope Layout', '1.0'),
            [$rootScoped, $parentScoped],
            []
        );

        $pageData = new StubStruct();
        $this->lowering = $this->createLowering(['language' => $this->pageLoaderReturning($pageData)]);

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $result = $this->createPipeline()->load(
            $layout,
            $this->pageLevelSpecification(),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        // Fixture guard: neither root provides anything or holds a value under the consumed key, so the
        // page-level requirement is the only possible source for either of them.
        static::assertSame([], $rootScoped->contextDefinitions->getAllProviders());
        static::assertNull($rootScoped->property('language'));
        static::assertNull($parentScoped->property('language'));

        static::assertSame($pageData, $this->renderedElement($result->tree, 'root-scoped-id')->properties['language']);
        static::assertSame([], $this->renderedElement($result->tree, 'parent-scoped-id')->properties);
    }

    /**
     * The depth claim through the whole pipeline: two containers sit between the layout root and the
     * consumer, and neither carries any wiring at all. Under the broadcast mechanism this reached only the
     * top level and had to be relayed hop by hop.
     */
    #[TestDox('delivers a page-level data requirement to a root-scoped consumer three levels down')]
    public function testPageLevelDataRequirementReachesADeeplyNestedRootScopedConsumer(): void
    {
        $layout = $this->createSingleRootLayout($this->nestedRootScopedConsumerTree());

        $middle = $this->findStoredChild($layout->elements[0], 'middle-id');

        $pageData = new StubStruct();
        $this->lowering = $this->createLowering(['language' => $this->pageLoaderReturning($pageData)]);

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $result = $this->createPipeline()->load(
            $layout,
            $this->pageLevelSpecification(),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        // Fixture guard: every element between the root and the consumer is wiring-free, so nothing can
        // relay the value down a hop at a time.
        static::assertNotNull($middle);
        static::assertSame([], $middle->contextDefinitions->getAllConsumers());
        static::assertSame([], $middle->contextDefinitions->getAllProviders());

        static::assertSame($pageData, $this->renderedElement($result->tree, 'consumer-id')->properties['language']);
    }

    /**
     * The prune-independence pin. The partial render targets the deep consumer, and the prune keeps only the
     * path its `requiresParentData()` rule demands — so whether the wrapper survives into the rendered tree
     * is a question about the finishing steps, not about root context. The ambient map is read off the
     * PRE-prune forest, so the answer here must be the same as in a full render.
     */
    #[TestDox('delivers a page-level data requirement to a root-scoped consumer on a partial render')]
    public function testPageLevelDataRequirementSurvivesThePartialPrune(): void
    {
        $layout = $this->createSingleRootLayout($this->nestedRootScopedConsumerTree());
        $specification = new RenderingSpecification(
            [new DataRequirement('language', 'language', new LanguageLoaderConfig())],
            PlaceholderValues::from([]),
            new Request(),
            'consumer-id'
        );

        $preparation = (new StoredTreePreparer(
            $this->typeRegistry(),
            new VirtualRootWrapper(),
            new PartialRenderer(new ElementTreePruner(), new ContextDependencyAnalyzer(), new SubTreeExtractor()),
            $this->configSerializerProvider(),
            $this->dataLoaderProvider(),
            new InlineMappingTokenParser(),
        ))->prepare($layout->elements, $specification, RenderingMode::FULL, Generator::generateSalesChannelContext());

        $pageData = new StubStruct();
        $this->lowering = $this->createLowering(['language' => $this->pageLoaderReturning($pageData)]);

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $result = $this->createPipeline()->load(
            $layout,
            $specification,
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        // Fixture guard, and what makes this test discriminate: the prune stops at the wiring-free container
        // above the target, so the wrapper is NOT in the tree the render step lowers. A mechanism that read
        // root context off the rendered forest would find no wrapper here and deliver nothing.
        static::assertFalse($preparation->scaffolding->virtualRootSurvivedPrune);
        static::assertSame(['middle-id', 'consumer-id'], $this->collectStoredIds($preparation->tree));
        static::assertSame(VirtualRootWrapper::VIRTUAL_ROOT_ID, $preparation->prePruneForest[0]->id);

        // The extract really ran: the served forest is the bare target, with none of its ancestors.
        static::assertSame(['consumer-id'], $this->collectRenderedIds($result->tree));
        static::assertSame($pageData, $result->tree[0]->properties['language']);
    }

    /**
     * The no-double-loading pin. Under the broadcast mechanism the wrapper carried the page-level
     * requirements itself; the ambient path replaces that rather than adding to it, and only a call-count
     * expectation can tell one run from two — the served value is identical either way.
     */
    #[TestDox('runs each page-level data requirement exactly once per render')]
    public function testPageLevelDataRequirementsLoadExactlyOnce(): void
    {
        $root = StoredElementBuilder::create('section', 'root-id')
            ->withConsumer('language', ContextType::Single, scope: ConsumerScope::Root)
            ->build();
        $layout = $this->createSingleRootLayout($root);

        $loader = $this->createMock(AbstractContentDataLoader::class);
        $loader->method('configSpecification')->willReturn(new LoaderConfigSpecification([]));
        $loader->expects($this->once())
            ->method('load')
            ->willReturn(ContentDataLoaderResult::cached(new StubStruct(), 'language-1'));
        $this->lowering = $this->createLowering(['language' => $loader]);

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $this->createPipeline()->load(
            $layout,
            $this->pageLevelSpecification(),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );
    }

    /**
     * An exact-key root delivery hands on the loader's own instance, so the value index collapses every
     * element that received it onto ONE ref. Two consumers make the sharing observable: distinct refs would
     * mean the response carried the page entity twice.
     */
    #[TestDox('shares one value-index ref between two root-scoped consumers of the same page-level key')]
    public function testExactKeyRootDeliveriesShareOneValueIndexRef(): void
    {
        $layout = RenderableLayout::create(
            LayoutReference::create($this->ids->get('layout'), 'Shared Ref Layout', '1.0'),
            [
                StoredElementBuilder::create('section', 'first-id')
                    ->withConsumer('language', ContextType::Single, scope: ConsumerScope::Root)
                    ->build(),
                StoredElementBuilder::create('section', 'second-id')
                    ->withConsumer('language', ContextType::Single, scope: ConsumerScope::Root)
                    ->build(),
            ],
            []
        );

        $this->lowering = $this->createLowering(['language' => $this->pageLoaderReturning(new StubStruct())]);

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $result = $this->createPipeline()->load(
            $layout,
            $this->pageLevelSpecification(),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            true,
            Generator::generateSalesChannelContext()
        );

        $index = $result->index;
        static::assertNotNull($index);
        $assignments = $index->assignments();
        static::assertSame(
            $assignments['first-id']['language'],
            $assignments['second-id']['language']
        );
        // One ref in the data map, not two pointing at equal-looking values.
        static::assertCount(1, $index->data());
    }

    /**
     * The two finishing steps each early-return when their own scaffolding field is inert, so with only one
     * field live a swap of the two statements changes nothing and no other test in this file sets both. Run
     * in the inverted order the extract reduces the virtual-root-headed forest to the bare target, and the
     * unwrap then looks for a `__page_roots__` slot the target does not have and throws.
     */
    #[TestDox('unwraps the virtual root before extracting the partial-render target')]
    public function testUnwrapsTheVirtualRootBeforeExtractingThePartialTarget(): void
    {
        $target = StoredElementBuilder::create('text', 'target-id')
            ->withConsumer('product', ContextType::Single)
            ->build();
        // The root consumes too, so no element between the target and the virtual root is a context root and
        // the prune keeps the chain all the way up to the wrapper.
        $root = StoredElementBuilder::create('section', 'root-id')
            ->withConsumer('language', ContextType::Single)
            ->withSlot('default', [
                $target,
                StoredElementBuilder::create('text', 'sibling-id')->build(),
            ])
            ->build();
        $layout = $this->createSingleRootLayout($root);
        $specification = new RenderingSpecification(
            [new DataRequirement('language', 'language', new LanguageLoaderConfig())],
            PlaceholderValues::from([]),
            new Request(),
            'target-id'
        );

        $wrapper = new VirtualRootWrapper();

        $preparation = (new StoredTreePreparer(
            $this->typeRegistry(),
            $wrapper,
            new PartialRenderer(new ElementTreePruner(), new ContextDependencyAnalyzer(), new SubTreeExtractor()),
            $this->configSerializerProvider(),
            $this->dataLoaderProvider(),
            new InlineMappingTokenParser(),
        ))->prepare($layout->elements, $specification, RenderingMode::SKELETON, Generator::generateSalesChannelContext());

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $result = $this->createPipeline()->load(
            $layout,
            $specification,
            new RenderingCacheContext(),
            RenderingMode::SKELETON,
            false,
            Generator::generateSalesChannelContext()
        );

        // Fixture guard: without page-level data requirements the pipeline never wraps, and the unwrap step
        // is inert.
        static::assertTrue($wrapper->requiresWrapping($specification, $layout->elements));

        // Fixture guard, and what makes the order observable at all: both finishing steps are live, because
        // the prune left the virtual root heading the forest and the target it extracts is still under it.
        static::assertTrue($preparation->scaffolding->virtualRootSurvivedPrune);
        static::assertSame('target-id', $preparation->scaffolding->extractTargetId);
        static::assertSame(
            [VirtualRootWrapper::VIRTUAL_ROOT_ID, 'root-id', 'target-id'],
            $this->collectStoredIds($preparation->tree)
        );

        static::assertSame(['target-id'], $this->collectRenderedIds($result->tree));
        static::assertSame('text', $result->tree[0]->component);
    }

    #[DataProvider('supportsRenderingModeProvider')]
    #[TestDox('dispatches preparation and rendered-tree finalization lifecycle events in order in either rendering mode')]
    public function testLoadDispatchesLifecycleEventsInBothModes(RenderingMode $mode): void
    {
        $layout = RenderableLayout::fromEntity($this->createLayoutEntity($this->ids->get('layout')));

        $dispatchedEvents = [];
        $this->eventDispatcher->method('dispatch')->willReturnCallback(
            function (object $event) use (&$dispatchedEvents): object {
                $dispatchedEvents[] = $event::class;

                return $event;
            }
        );

        $pipeline = $this->createPipeline();
        $specification = new RenderingSpecification([], PlaceholderValues::from([]), new Request());

        $pipeline->load($layout, $specification, new RenderingCacheContext(), $mode, false, Generator::generateSalesChannelContext());

        static::assertSame([ContentTreePreparationEvent::class, RenderedTreeFinalizationEvent::class], $dispatchedEvents);
    }

    #[TestDox('distributes provider context into consumer children in FULL mode')]
    public function testLoadHydratesElementsInFullMode(): void
    {
        $consumer = StoredElementBuilder::create('text', 'consumer-id')
            ->withConsumer('product', ContextType::Single)
            ->build();
        $provider = StoredElementBuilder::create('section', 'provider-id')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withProperty('product', 'product-payload')
            ->withSlot('default', [$consumer])
            ->build();
        $layout = RenderableLayout::create(
            LayoutReference::create($this->ids->get('layout'), 'Context Layout', '1.0'),
            [$provider],
            []
        );

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $pipeline = $this->createPipeline();
        $specification = new RenderingSpecification([], PlaceholderValues::from([]), new Request());

        $result = $pipeline->load($layout, $specification, new RenderingCacheContext(), RenderingMode::FULL, false, Generator::generateSalesChannelContext());

        // Fixture guard: only a consumer that is still unfilled makes the hydration branch observable.
        static::assertArrayHasKey('product', $consumer->contextDefinitions->getAllConsumers());
        static::assertNull($consumer->property('product'));

        static::assertSame('product-payload', $this->renderedElement($result->tree, 'consumer-id')->properties['product']);
    }

    #[TestDox('serves an empty forest when a preparation subscriber replaces the tree with none')]
    public function testLoadServesAnEmptyForestWhenPreparationLeavesNoElements(): void
    {
        $layout = $this->createSingleRootLayout(StoredElementBuilder::create('text', 'root-id')->build());

        // Fixture guard: the loaded layout is not already empty, so an empty result can only come from the
        // forest the subscriber handed back.
        static::assertSame(['root-id'], $this->collectStoredIds($layout->elements));

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ContentTreePreparationEvent::class,
            static function (ContentTreePreparationEvent $event): void {
                $event->replaceTree([]);
            }
        );

        $result = $this->createPipeline($dispatcher)->load(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request()),
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext()
        );

        // What this discriminates: the virtual-root unwrap's early return on an inert scaffolding. Without it
        // the unwrap reads element zero of this empty forest and the render dies on an undefined offset.
        static::assertSame([], $result->tree);
    }

    #[DataProvider('supportsRenderingModeProvider')]
    #[TestDox('rejects a stored forest that repeats an element id across two roots, in either rendering mode')]
    public function testLoadRejectsARepeatedStoredElementId(RenderingMode $mode): void
    {
        $layout = $this->createTwinRootLayout('twin-id');

        // Fixture guard: the twins share an id and differ in everything else, so a passing run means the
        // id collision was detected rather than two indistinguishable nodes collapsing into one.
        $inRootA = $this->findStoredChild($layout->elements[0], 'twin-id');
        $inRootB = $this->findStoredChild($layout->elements[1], 'twin-id');
        static::assertNotNull($inRootA);
        static::assertNotNull($inRootB);
        static::assertSame('in-root-a', $inRootA->property('title')?->asString());
        static::assertSame('in-root-b', $inRootB->property('title')?->asString());

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $this->assertLoadFailsWithDuplicateId(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request()),
            $mode,
            'twin-id'
        );
    }

    #[TestDox('rejects twins straddling two roots on a partial render, which the finished forest no longer shows')]
    public function testLoadRejectsRepeatedStoredIdsStraddlingTwoRootsOnAPartialRender(): void
    {
        $layout = $this->createTwinRootLayout('twin-id');
        $specification = new RenderingSpecification([], PlaceholderValues::from([]), new Request(), 'twin-id');

        // Fixture guard, and what this test discriminates: the prune runs on EVERY root and keeps a survivor
        // from each one that holds the target, so both twins come through it (each as its own root here, the
        // twin needing no ancestor context). The later extract then returns the first match and discards the
        // other, so the FINISHED forest carries exactly one node under that id — a guard placed there sees
        // nothing wrong and serves one of two ambiguous elements. So this test pins "a check runs before the
        // extract", and no more: a check reading the post-prune tree still passes it. What pins the check to
        // the PRE-prune forest is testLoadRejectsARepeatedStoredIdWhoseTwinThePruneDiscards below.
        $pruned = (new PartialRenderer(new ElementTreePruner(), new ContextDependencyAnalyzer(), new SubTreeExtractor()))
            ->pruneToTarget($layout->elements, 'twin-id');
        static::assertSame(['twin-id', 'twin-id'], $this->collectStoredIds($pruned));

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $this->assertLoadFailsWithDuplicateId($layout, $specification, RenderingMode::FULL, 'twin-id');
    }

    #[TestDox('rejects a repeated element id whose twin the partial prune discards, which the pruned tree no longer shows')]
    public function testLoadRejectsARepeatedStoredIdWhoseTwinThePruneDiscards(): void
    {
        $layout = RenderableLayout::create(
            LayoutReference::create($this->ids->get('layout'), 'Discarded Twin Layout', '1.0'),
            [
                StoredElementBuilder::create('section', 'target-id')
                    ->withSlot('default', [
                        StoredElementBuilder::create('text', 'twin-id')
                            ->withProperty('title', 'under-the-target')
                            ->build(),
                    ])
                    ->build(),
                StoredElementBuilder::create('text', 'twin-id')
                    ->withProperty('title', 'in-the-discarded-root')
                    ->build(),
            ],
            []
        );
        $specification = new RenderingSpecification([], PlaceholderValues::from([]), new Request(), 'target-id');

        // Fixture guard: the pre-prune forest carries TWO twins, sharing an id and differing in the one
        // property `text` declares, so a pass means the collision was detected rather than two
        // indistinguishable nodes collapsing into one.
        static::assertSame(['target-id', 'twin-id', 'twin-id'], $this->collectStoredIds($layout->elements));

        // Fixture guard, and the whole point of this test: the extract target lives in one root only, so the
        // prune drops the OTHER root wholesale and the post-prune tree carries exactly ONE twin. A check
        // reading `$preparation->tree` — or running anywhere after the prune — sees a well-formed forest and
        // serves one of two ambiguous elements. Only a check on the pre-prune forest fails this render.
        $pruned = (new PartialRenderer(new ElementTreePruner(), new ContextDependencyAnalyzer(), new SubTreeExtractor()))
            ->pruneToTarget($layout->elements, 'target-id');
        static::assertSame(['target-id', 'twin-id'], $this->collectStoredIds($pruned));

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $this->assertLoadFailsWithDuplicateId($layout, $specification, RenderingMode::FULL, 'twin-id');
    }

    #[DataProvider('supportsRenderingModeProvider')]
    #[TestDox('rejects a repeated element id a finalization subscriber put into the forest, in either rendering mode')]
    public function testLoadRejectsARepeatedElementIdIntroducedDuringFinalization(RenderingMode $mode): void
    {
        $layout = $this->createSingleRootLayout(StoredElementBuilder::create('text', 'root-id')->build());

        // Fixture guard: the stored forest repeats nothing, so the check over it cannot be what fires — the
        // duplicate exists only in the forest the subscriber hands back.
        static::assertSame(['root-id'], $this->collectStoredIds($layout->elements));

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            RenderedTreeFinalizationEvent::class,
            static function (RenderedTreeFinalizationEvent $event): void {
                // The twins share an id and differ in their title, so the throw can only come from the
                // id collision and not from two identical nodes being folded together.
                $event->replaceTree([
                    new RenderedElement('twin-id', 'text', ['title' => 'first-twin']),
                    new RenderedElement('twin-id', 'text', ['title' => 'second-twin']),
                ]);
            }
        );

        $this->assertLoadFailsWithDuplicateId(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request()),
            $mode,
            'twin-id',
            $dispatcher
        );
    }

    #[TestDox('rejects a repeated element id a finalization subscriber buried inside a slot')]
    public function testLoadRejectsARepeatedElementIdNestedBySubscriber(): void
    {
        $layout = $this->createSingleRootLayout(StoredElementBuilder::create('text', 'root-id')->build());

        // Fixture guard: the stored forest repeats nothing, so the check over it cannot be what fires.
        static::assertSame(['root-id'], $this->collectStoredIds($layout->elements));

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            RenderedTreeFinalizationEvent::class,
            static function (RenderedTreeFinalizationEvent $event): void {
                // The second twin sits two slots deep, so only a walk that descends into `slots`
                // reaches it: a check that compared root ids alone would serve this forest. The two
                // share an id and differ in their title, so the throw is the collision and not two
                // identical nodes folding together.
                $event->replaceTree([
                    new RenderedElement('twin-id', 'text', ['title' => 'the-root-twin']),
                    new RenderedElement('holder-id', 'section', [], [
                        'default' => [
                            new RenderedElement('inner-id', 'section', [], [
                                'default' => [
                                    new RenderedElement('twin-id', 'text', ['title' => 'the-buried-twin']),
                                ],
                            ]),
                        ],
                    ]),
                ]);
            }
        );

        $this->assertLoadFailsWithDuplicateId(
            $layout,
            new RenderingSpecification([], PlaceholderValues::from([]), new Request()),
            RenderingMode::FULL,
            'twin-id',
            $dispatcher
        );
    }

    /**
     * The wrapper element is minted during rendering and never reaches a stored tree, so the write gate can
     * never see this collision: a layout authored under the reserved id passes every write and then fails
     * every render that wraps. This test is what pins the duplicate check to a position AFTER the wrap.
     */
    #[TestDox('rejects a stored element authored under the reserved virtual-root id')]
    public function testLoadRejectsAStoredElementAuthoredUnderTheReservedVirtualRootId(): void
    {
        $layout = $this->createSingleRootLayout(
            StoredElementBuilder::create('section', VirtualRootWrapper::VIRTUAL_ROOT_ID)->build()
        );
        $specification = new RenderingSpecification(
            [new DataRequirement('language', 'language', new LanguageLoaderConfig())],
            PlaceholderValues::from([]),
            new Request()
        );

        // Fixture guard: without a page-level data requirement the pipeline never wraps, nothing mints a
        // second element under the reserved id, and there is no collision to reject.
        static::assertTrue((new VirtualRootWrapper())->requiresWrapping($specification, $layout->elements));

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        $this->assertLoadFailsWithDuplicateId(
            $layout,
            $specification,
            RenderingMode::FULL,
            VirtualRootWrapper::VIRTUAL_ROOT_ID
        );
    }

    #[TestDox('rejects a partial render whose target element is in no root of the layout')]
    public function testLoadRejectsAPartialRenderWhoseTargetIsInNoRoot(): void
    {
        $layout = $this->createPartialRenderLayout();
        $specification = new RenderingSpecification([], PlaceholderValues::from([]), new Request(), 'absent-id');

        // Fixture guard: the target really is in no root, so the prune leaves an empty forest and the extract
        // is the step that has to report it.
        static::assertNotContains('absent-id', $this->collectStoredIds($layout->elements));

        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);

        try {
            $this->createPipeline()->load(
                $layout,
                $specification,
                new RenderingCacheContext(),
                RenderingMode::FULL,
                false,
                Generator::generateSalesChannelContext()
            );
            static::fail('Expected ContentSystemException was not thrown.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::ELEMENT_NOT_FOUND, $exception->getErrorCode());
            static::assertStringContainsString(
                'Element with ID "absent-id" not found in layout',
                $exception->getMessage()
            );
        }
    }

    #[DataProvider('supportsRenderingModeProvider')]
    #[TestDox('appends the layout root associations to the page requirement before the preparation event and leaves the rest of the specification as it was')]
    public function testPreparationSubscribersSeeTheRootAssociationsAfterThePageRequirementsOwn(RenderingMode $mode): void
    {
        $language = new DataRequirement('language', 'language', new LanguageLoaderConfig());
        $manufacturer = new DataRequirement('manufacturer', EntityLoader::SOURCE, new EntityLoaderConfig('product_manufacturer', 'manufacturerId', ['media']));
        $request = new Request();
        $placeholderValues = PlaceholderValues::from(['productId' => 'prod-1']);
        $specification = new RenderingSpecification(
            [
                $language,
                new DataRequirement('product', EntityLoader::SOURCE, new EntityLoaderConfig('product', 'productId', ['cover'])),
                $manufacturer,
            ],
            $placeholderValues,
            $request,
            'target-id',
            ['product-tag'],
            'product',
        );

        $observed = $this->specificationSeenByPreparation(['manufacturer.media', 'properties.group'], $specification, $mode);

        static::assertEquals(
            new RenderingSpecification(
                [
                    $language,
                    new DataRequirement('product', EntityLoader::SOURCE, new EntityLoaderConfig('product', 'productId', ['cover', 'manufacturer.media', 'properties.group'])),
                    $manufacturer,
                ],
                $placeholderValues,
                $request,
                'target-id',
                ['product-tag'],
                'product',
            ),
            $observed,
        );
        static::assertSame($language, $observed->dataRequirements[0]);
        static::assertSame($manufacturer, $observed->dataRequirements[2]);
        static::assertSame($request, $observed->request);
        static::assertEquals(
            new EntityLoaderConfig('product', 'productId', ['cover']),
            $specification->dataRequirements[1]->config,
            'the specification the caller passed is left as it was',
        );
    }

    #[DataProvider('supportsRenderingModeProvider')]
    #[TestDox('hands the given specification to the preparation event unchanged when the layout lists no root associations')]
    public function testEmptyRootAssociationsPassTheSpecificationThrough(RenderingMode $mode): void
    {
        $specification = new RenderingSpecification(
            [new DataRequirement('product', EntityLoader::SOURCE, new EntityLoaderConfig('product', 'productId', []))],
            PlaceholderValues::from([]),
            new Request(),
            rootSource: 'product',
        );

        static::assertSame($specification, $this->specificationSeenByPreparation([], $specification, $mode));
    }

    #[DataProvider('malformedRootAssociationProvider')]
    #[TestDox('fails the render before the preparation event for a layout whose root association is $_dataName')]
    public function testMalformedRootAssociationsFailTheRender(string $path): void
    {
        $prepared = false;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ContentTreePreparationEvent::class,
            static function () use (&$prepared): void {
                $prepared = true;
            }
        );
        $specification = new RenderingSpecification(
            [new DataRequirement('product', EntityLoader::SOURCE, new EntityLoaderConfig('product', 'productId', []))],
            PlaceholderValues::from([]),
            new Request(),
            rootSource: 'product',
        );

        try {
            $this->createPipeline($dispatcher)->load(
                $this->createRootAssociationLayout([$path]),
                $specification,
                new RenderingCacheContext(),
                RenderingMode::SKELETON,
                false,
                Generator::generateSalesChannelContext(),
            );
            static::fail('A malformed root association must not render.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::INVALID_FIELD_VALUE_TYPE, $exception->getErrorCode());
        }

        static::assertFalse($prepared);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedRootAssociationProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'an empty segment' => ['manufacturer..media'];
        yield 'a leading dot' => ['.manufacturer'];
    }

    #[DataProvider('rootAssociationsWithoutPageRequirementProvider')]
    #[TestDox('fails the render before the preparation event when $_dataName')]
    public function testRootAssociationsWithoutAPageRequirementFailTheRender(RenderingSpecification $specification, RenderingMode $mode): void
    {
        $prepared = false;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ContentTreePreparationEvent::class,
            static function () use (&$prepared): void {
                $prepared = true;
            }
        );

        try {
            $this->createPipeline($dispatcher)->load(
                $this->createRootAssociationLayout(['manufacturer.media']),
                $specification,
                new RenderingCacheContext(),
                $mode,
                false,
                Generator::generateSalesChannelContext(),
            );
            static::fail('A layout with root associations and no page requirement must not render.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::ROOT_ASSOCIATIONS_WITHOUT_ENTITY_REQUIREMENT, $exception->getErrorCode());
            static::assertSame(500, $exception->getStatusCode());
        }

        static::assertFalse($prepared);
    }

    /**
     * @return iterable<string, array{RenderingSpecification, RenderingMode}>
     */
    public static function rootAssociationsWithoutPageRequirementProvider(): iterable
    {
        $cases = [
            'no requirement is named after the root source' => new RenderingSpecification(
                [new DataRequirement('category', EntityLoader::SOURCE, new EntityLoaderConfig('category', 'categoryId', []))],
                PlaceholderValues::from([]),
                new Request(),
                rootSource: 'product',
            ),
            'the requirement named after the root source is loaded by another loader' => new RenderingSpecification(
                [new DataRequirement('product', 'stub', new StubLoaderConfig())],
                PlaceholderValues::from([]),
                new Request(),
                rootSource: 'product',
            ),
            'the specification has no root source' => new RenderingSpecification(
                [new DataRequirement('product', EntityLoader::SOURCE, new EntityLoaderConfig('product', 'productId', []))],
                PlaceholderValues::from([]),
                new Request(),
            ),
        ];

        foreach ($cases as $name => $specification) {
            yield $name . ' in SKELETON mode' => [$specification, RenderingMode::SKELETON];
            yield $name . ' in FULL mode' => [$specification, RenderingMode::FULL];
        }
    }

    /**
     * @return iterable<string, array{RenderingMode}>
     */
    public static function supportsRenderingModeProvider(): iterable
    {
        yield 'SKELETON mode' => [RenderingMode::SKELETON];
        yield 'FULL mode' => [RenderingMode::FULL];
    }

    /**
     * @return iterable<string, array{RenderingMode, array<string, array<string, mixed>>, list<string>}>
     */
    public static function indexesRenderedPropertiesProvider(): iterable
    {
        yield 'SKELETON mode indexes nothing, because it mints no property' => [RenderingMode::SKELETON, [], []];
        yield 'FULL mode indexes the rendered property of the root' => [
            RenderingMode::FULL,
            ['root-id' => ['title' => 'authored-title']],
            ['authored-title'],
        ];
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function derivesProviderKeyOnlyWhereAliasedProvider(): iterable
    {
        yield 'no alias keeps the redistributed key' => [null, 'featuredProduct'];
        yield 'alias renames the key for children' => ['product', 'product'];
    }

    /**
     * @return list<RenderedElement>
     */
    private function renderOversizedLiteralMappingText(?string $targetElementId): array
    {
        $literal = str_repeat('x', InlineMappingTokenParser::MAX_INPUT_BYTES) . '{{map:product.name}}';
        $root = StoredElementBuilder::create('section', 'root-id')
            ->withSlot('default', [
                StoredElementBuilder::create('text', 'target-id')->withProperty('title', 'Product {{productId}}')->build(),
                StoredElementBuilder::create('text', 'sibling-id')->withProperty('literal', $literal)->build(),
            ])
            ->build();
        $this->eventDispatcher->method('dispatch')->willReturnArgument(0);
        $specification = new RenderingSpecification(
            [],
            PlaceholderValues::from(['productId' => 'prod-1', 'map:product.name' => 'query supplied text']),
            new Request(),
            $targetElementId,
        );

        $result = $this->createPipeline()->load(
            $this->createSingleRootLayout($root),
            $specification,
            new RenderingCacheContext(),
            RenderingMode::FULL,
            false,
            Generator::generateSalesChannelContext(),
        );

        return $result->tree;
    }

    private function configSerializerProvider(): DataLoaderConfigSerializerProvider
    {
        $locator = static::createStub(ServiceLocator::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn(new StubLoaderConfigSerializer());

        return new DataLoaderConfigSerializerProvider($locator);
    }

    private function dataLoaderProvider(): DataLoaderProvider
    {
        // These pipeline fixtures do not carry placeholder-bearing loader configs, so an empty
        // Literal-key set is enough: placeholder substitution short-circuits before touching the config.
        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('configSpecification')->willReturn(new LoaderConfigSpecification([]));

        $locator = static::createStub(ServiceLocator::class);
        $locator->method('has')->willReturn(true);
        $locator->method('get')->willReturn($loader);

        return new DataLoaderProvider($locator);
    }

    private function createPipeline(?EventDispatcherInterface $dispatcher = null): ContentPipeline
    {
        return new ContentPipeline(
            $dispatcher ?? $this->eventDispatcher,
            new StoredTreePreparer(
                $this->typeRegistry(),
                new VirtualRootWrapper(),
                new PartialRenderer(new ElementTreePruner(), new ContextDependencyAnalyzer(), new SubTreeExtractor()),
                $this->configSerializerProvider(),
                $this->dataLoaderProvider(),
                new InlineMappingTokenParser(),
            ),
            new WiringPlanner(new ProviderDeliveryKeyResolver()),
            $this->lowering,
            new VirtualRootWrapper(),
            new PartialRenderer(new ElementTreePruner(), new ContextDependencyAnalyzer(), new SubTreeExtractor()),
            new ResolvedValueIndexFactory($this->typeRegistry(), new ValueFingerprinter()),
            new RootAssociationPathRule(),
        );
    }

    /**
     * The render layers are real below the loader seam and the element type registry: a real
     * `ElementDataResolver` over a real `LoaderInputResolver`, a real `ContextDeliveryResolver` over a real
     * `ContextDistributor`, and a real `RenderedTreeFactory` over a real `RenderedElementFactory`. Only the
     * data loaders and the type registry are doubles, so what the pipeline serves is what those layers
     * actually produced.
     *
     * @param array<string, AbstractContentDataLoader<Struct>> $loaders keyed by loader source
     */
    private function createLowering(array $loaders, ?AbstractContentSystemMappingCandidateRegistry $candidateRegistry = null): ElementLowering
    {
        $factories = [];
        $serializers = [];
        foreach ($loaders as $source => $loader) {
            $factories[$source] = static fn (): AbstractContentDataLoader => $loader;
            // Every stubbed source gets a config serializer, because the render path now hashes each
            // requirement's config to build the value's dedup identity — a source without one is a
            // misconfiguration the real provider refuses, not a case these fixtures should model.
            $serializers[$source] = static fn (): StubLoaderConfigSerializer => new StubLoaderConfigSerializer();
        }

        $types = $this->typeRegistry();
        if ($candidateRegistry === null) {
            $candidates = new TestMappingCandidateRegistry();
        } else {
            $candidates = $candidateRegistry;
        }
        $parser = new InlineMappingTokenParser();
        $mappingInspector = MappingTestFactory::inspector($types, $candidates, $parser);

        return new ElementLowering(
            new ElementDataResolver(
                new DataLoaderProvider(new ServiceLocator($factories)),
                new LoaderInputResolver(),
                new LoaderValueIdentityFactory(
                    new DataLoaderConfigSerializerProvider(new ServiceLocator($serializers)),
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
            ),
            new RenderedTreeFactory(new RenderedElementFactory($types)),
            $this->inlineMappingExpander($candidates),
            new MappingConsumers(),
            new ContextPathResolver(),
        );
    }

    /**
     * Uses the real expander: inline-mappable fixtures can supply a populated registry to exercise expansion.
     * Without one, the empty catalogue makes authored text tokens unavailable; unflagged properties remain literal.
     */
    private function inlineMappingExpander(?AbstractContentSystemMappingCandidateRegistry $candidates = null): InlineMappingExpander
    {
        if ($candidates === null) {
            $candidates = new TestMappingCandidateRegistry();
        }
        $types = $this->typeRegistry();
        $parser = new InlineMappingTokenParser();
        $mappingInspector = MappingTestFactory::inspector($types, $candidates, $parser);

        return new InlineMappingExpander(
            $mappingInspector,
            $parser,
            MappingTestFactory::interpolator($candidates, $mappingInspector),
        );
    }

    /**
     * A rendered property map is derived from the element's type, not copied from storage, so a stored key
     * only renders where the type declares it. `text` therefore declares the primitives whose stored values
     * the tests below read back off the served element: a plain one, an inline-mappable one, a translatable
     * one and a translatable inline-mappable one. Every other component these fixtures use stores nothing it
     * serves and stays unregistered, which is also the shape the virtual root is in.
     */
    private function typeRegistry(): AbstractContentSystemElementTypeRegistry
    {
        $specs = [
            'text' => ContentSystemElementTypeSpecificationBuilder::create('text')
                ->primitive('title', 'string', inlineMappable: true)
                ->primitive('literal', 'string')
                ->primitive('headline', 'string', translatable: true)
                ->primitive('body', 'string', translatable: true, inlineMappable: true)
                ->build(),
        ];

        $registry = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $registry->method('has')->willReturnCallback(static fn (string $name): bool => isset($specs[$name]));
        $registry->method('get')->willReturnCallback(
            static fn (string $name): ContentSystemElementTypeSpecification => $specs[$name]
        );

        return $registry;
    }

    private function pageLevelSpecification(): RenderingSpecification
    {
        return new RenderingSpecification(
            [new DataRequirement('language', 'language', new LanguageLoaderConfig())],
            PlaceholderValues::from([]),
            new Request()
        );
    }

    /**
     * @return AbstractContentDataLoader<Struct>&Stub
     */
    private function pageLoaderReturning(Struct $data): AbstractContentDataLoader&Stub
    {
        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('configSpecification')->willReturn(new LoaderConfigSpecification([]));
        $loader->method('load')->willReturn(ContentDataLoaderResult::cached($data, 'language-1'));

        return $loader;
    }

    /**
     * A root over a container over the consumer, so the consumer sits three levels below the layout root and
     * four below the virtual root, with no wiring anywhere on the path.
     */
    private function nestedRootScopedConsumerTree(): StoredElement
    {
        $consumer = StoredElementBuilder::create('section', 'consumer-id')
            ->withConsumer('language', ContextType::Single, scope: ConsumerScope::Root)
            ->build();
        $middle = StoredElementBuilder::create('section', 'middle-id')
            ->withSlot('default', [$consumer])
            ->build();

        return StoredElementBuilder::create('section', 'root-id')
            ->withSlot('default', [$middle])
            ->build();
    }

    /**
     * The specification the preparation event carries. The listener stops the render right after recording it,
     * so the page requirement needs no entity loader behind it.
     *
     * @param list<string> $rootAssociations
     */
    private function specificationSeenByPreparation(array $rootAssociations, RenderingSpecification $specification, RenderingMode $mode): RenderingSpecification
    {
        $observed = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ContentTreePreparationEvent::class,
            static function (ContentTreePreparationEvent $event) use (&$observed): void {
                $observed = $event->specification;

                throw new \LogicException('stop after the preparation event');
            }
        );

        try {
            $this->createPipeline($dispatcher)->load(
                $this->createRootAssociationLayout($rootAssociations),
                $specification,
                new RenderingCacheContext(),
                $mode,
                false,
                Generator::generateSalesChannelContext(),
            );
        } catch (\LogicException $exception) {
            static::assertSame('stop after the preparation event', $exception->getMessage());
        }

        static::assertInstanceOf(RenderingSpecification::class, $observed);

        return $observed;
    }

    /**
     * @param list<string> $rootAssociations
     */
    private function createRootAssociationLayout(array $rootAssociations): RenderableLayout
    {
        return RenderableLayout::create(
            LayoutReference::create($this->ids->get('layout'), 'Root Association Layout', '1.0'),
            [StoredElementBuilder::create('section', 'root-id')->build()],
            $rootAssociations,
        );
    }

    private function createSingleRootLayout(StoredElement $root): RenderableLayout
    {
        return RenderableLayout::create(
            LayoutReference::create($this->ids->get('layout'), 'Single Root Layout', '1.0'),
            [$root],
            []
        );
    }

    /**
     * Two roots, each holding one element under the same id, differing in the one property `text` declares.
     * Nothing between this array literal and `load()` validates ids, so the forest reaches the pipeline
     * corrupt exactly as a raw-SQL write or a preparation subscriber would leave it.
     */
    private function createTwinRootLayout(string $twinId): RenderableLayout
    {
        return RenderableLayout::create(
            LayoutReference::create($this->ids->get('layout'), 'Twin Layout', '1.0'),
            [
                StoredElementBuilder::create('section', 'root-a')
                    ->withSlot('default', [
                        StoredElementBuilder::create('text', $twinId)->withProperty('title', 'in-root-a')->build(),
                    ])
                    ->build(),
                StoredElementBuilder::create('section', 'root-b')
                    ->withSlot('default', [
                        StoredElementBuilder::create('text', $twinId)->withProperty('title', 'in-root-b')->build(),
                    ])
                    ->build(),
            ],
            []
        );
    }

    private function assertLoadFailsWithDuplicateId(
        RenderableLayout $layout,
        RenderingSpecification $specification,
        RenderingMode $mode,
        string $elementId,
        ?EventDispatcherInterface $dispatcher = null,
    ): void {
        try {
            $this->createPipeline($dispatcher)->load(
                $layout,
                $specification,
                new RenderingCacheContext(),
                $mode,
                false,
                Generator::generateSalesChannelContext()
            );
            static::fail('Expected ContentSystemException was not thrown.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::DUPLICATE_ELEMENT_ID, $exception->getErrorCode());
            static::assertStringContainsString(
                \sprintf('element ID "%s" appears more than once', $elementId),
                $exception->getMessage()
            );
        }
    }

    private function createPartialRenderLayout(): RenderableLayout
    {
        $target = StoredElementBuilder::create('text', 'target-id')
            ->withConsumer('product', ContextType::Single)
            ->build();
        $sibling = StoredElementBuilder::create('text', 'sibling-id')->build();
        $root = StoredElementBuilder::create('section', 'root-id')
            ->withSlot('default', [$target, $sibling])
            ->build();

        return RenderableLayout::create(
            LayoutReference::create($this->ids->get('layout'), 'Partial Layout', '1.0'),
            [$root],
            []
        );
    }

    private function findStoredChild(StoredElement $parent, string $childId): ?StoredElement
    {
        foreach ($parent->slots as $children) {
            foreach ($children as $child) {
                if ($child->id === $childId) {
                    return $child;
                }
            }
        }

        return null;
    }

    /**
     * @param list<RenderedElement> $elements
     */
    private function renderedElement(array $elements, string $childId): RenderedElement
    {
        $found = $this->findRenderedElement($elements, $childId);
        static::assertNotNull($found, \sprintf('No rendered element with id "%s" in the result.', $childId));

        return $found;
    }

    /**
     * @param list<RenderedElement> $elements
     */
    private function findRenderedElement(array $elements, string $childId): ?RenderedElement
    {
        foreach ($elements as $element) {
            if ($element->id === $childId) {
                return $element;
            }

            foreach ($element->slots as $children) {
                $found = $this->findRenderedElement($children, $childId);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * @param list<StoredElement> $tree
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function collectStoredIds(array $tree, array $ids = []): array
    {
        foreach ($tree as $element) {
            $ids[] = $element->id;
            foreach ($element->slots as $children) {
                $ids = $this->collectStoredIds($children, $ids);
            }
        }

        return $ids;
    }

    /**
     * @param list<RenderedElement> $tree
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function collectRenderedIds(array $tree, array $ids = []): array
    {
        foreach ($tree as $element) {
            $ids[] = $element->id;
            foreach ($element->slots as $children) {
                $ids = $this->collectRenderedIds($children, $ids);
            }
        }

        return $ids;
    }

    private function createLayoutEntity(string $layoutId, string $name = 'Test Layout'): ContentLayoutEntity
    {
        $element = StoredElementBuilder::create('section')->build();
        $entity = new ContentLayoutEntity();
        $entity->setId($layoutId);
        $entity->setName($name);
        $entity->setVersion('1.0');
        $entity->setLayout([$element]);
        $entity->setRootAssociations([]);

        return $entity;
    }
}
