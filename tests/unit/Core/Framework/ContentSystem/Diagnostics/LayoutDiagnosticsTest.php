<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Diagnostics;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Diagnostics\DiagnosticsReport;
use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutAnalysis;
use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutDiagnostics;
use Shopware\Core\Framework\ContentSystem\Diagnostics\RootContextMapper;
use Shopware\Core\Framework\ContentSystem\Diagnostics\Violation;
use Shopware\Core\Framework\ContentSystem\Diagnostics\ViolationCode;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextPathResolver;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextType;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\AbstractContentDataLoader;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\AbstractContentDataLoaderConfig;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ConfigKeyKind;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ConfigKeySpecification;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderProvider;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\LoaderConfigSpecification;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\LoaderTypeCapability;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\Distribution\BroadcastDistributionConfig;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\Distribution\DistributionStrategy;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ProviderDeliveryKeyResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\ElementStyle;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Registry\AbstractContentSystemStyleOptionRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Specification\StyleOptionSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Specification\StyleOptionValueType;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\CopilotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingTokenParser;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingCandidate;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingConsumers;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingTypeCompatibility;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\AbstractContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\ContentSystem\Mapping\StoredMappingInspector;
use Shopware\Core\Framework\ContentSystem\Resolution\AvailableContextResolver;
use Shopware\Core\Framework\ContentSystem\Resolution\CandidateOrigin;
use Shopware\Core\Framework\ContentSystem\Resolution\ElementResolver;
use Shopware\Core\Framework\ContentSystem\Resolution\PropertyKind;
use Shopware\Core\Framework\ContentSystem\Resolution\PropertyResolution;
use Shopware\Core\Framework\ContentSystem\Resolution\ProvidedContext;
use Shopware\Core\Framework\ContentSystem\Resolution\ResolutionCandidate;
use Shopware\Core\Framework\ContentSystem\Schema\AbstractContentSystemDataLoaderMapResolver;
use Shopware\Core\Framework\ContentSystem\Schema\ContentSystemDataLoaderMap;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageLoaderInterface;
use Shopware\Core\Test\Stub\ContentSystem\ContentSystemElementTypeSpecificationBuilder;
use Shopware\Core\Test\Stub\ContentSystem\StoredElementBuilder;
use Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Specification\PropertyTypeTest;
use Shopware\Tests\Unit\Core\System\Language\Stubs\StaticLanguageLoader;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(LayoutDiagnostics::class)]
class LayoutDiagnosticsTest extends TestCase
{
    #[TestDox('produces no binding error when root-ambient context satisfies a required reference')]
    public function testRootAmbientSatisfiesRequired(): void
    {
        $tree = [new StoredElement('root-1', 'Sw:Block')];

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->reference('product', SalesChannelProductEntity::class, required: true)->build()])
            ->analyze($tree, $this->rootAmbientProductContext())->report;

        static::assertSame([], $report->bindingErrors());
    }

    #[TestDox('resolves a required reference via valid applied wiring, producing no unresolved_required binding error and keeping the element well-formed')]
    public function testValidAppliedWiringResolvesRequiredReferenceAndStaysWellFormed(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withDataRequirement('product', 'entity', static::createStub(AbstractContentDataLoaderConfig::class))
            ->build();

        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('resolveProducedType')->willReturn(SalesChannelProductEntity::class);

        $analysis = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->reference('product', SalesChannelProductEntity::class, required: true)->build()],
            // A Stored resolution implies a registered loader, so the map must carry the source's config
            // specification (here: no propertyReference keys, so unfilled_required_input never fires).
            map: $this->loaderConfigMap('entity', new LoaderConfigSpecification([])),
            loaderProvider: $this->loaderProvider($loader),
        )->analyze([$element], []);

        static::assertTrue($analysis->report->isWellFormed());
        static::assertSame([], $analysis->report->bindingErrors());
        static::assertNotNull($analysis->resolutions['el-1'][0]->resolved);
        static::assertSame(CandidateOrigin::Stored, $analysis->resolutions['el-1'][0]->resolved->origin);
    }

    #[TestDox('emits an orphaned_provider warning without blocking when a provider has no consumer in scope')]
    public function testOrphanedProviderWarning(): void
    {
        $root = StoredElementBuilder::create('Sw:Block', 'root-1')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('content', [new StoredElement('child-1', 'Sw:Block')])
            ->build();

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()])->analyze([$root], null)->report;

        static::assertTrue($report->isWellFormed());
        $warning = $this->single(array_filter($report->violations, static fn (Violation $v): bool => $v->code === ViolationCode::OrphanedProvider));
        static::assertSame('root-1', $warning->elementId);
    }

    #[TestDox('reports no property-type violation for a stored value matching its declared primitive type')]
    public function testConformingPropertyValueProducesNoViolation(): void
    {
        $tree = [StoredElementBuilder::create('Sw:Block', 'el-1')->withProperty('count', 5)->build()];

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('count', 'integer')->build()])
            ->analyze($tree, null)->report;

        static::assertTrue($report->isWellFormed());
        static::assertSame([], $report->intrinsicErrors());
    }

    #[TestDox('emits no unfilled_required_input when available context satisfies a required reference instead of stored wiring')]
    public function testContextSatisfiedReferenceDoesNotGateOnUnfilledInput(): void
    {
        // The element also carries a stored requirement for "product", but its loader produces CategoryEntity —
        // not the declared SalesChannelProductEntity — so ElementResolver's Stored candidate fails to resolve
        // and the sole matching context offer wins the pick instead. This isolates the "origin !== Stored"
        // guard: the stored requirement is genuinely present, so if that guard were removed, execution would
        // reach the unfilled-input check below and gate on the empty "productId", turning bindingErrors() non-empty.
        $element = StoredElementBuilder::create('Sw:Block', 'root-1')
            ->withDataRequirement('product', 'media_loader', static::createStub(AbstractContentDataLoaderConfig::class))
            ->build();

        $rootContext = $this->rootAmbientProductContext();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()
                ->reference('product', SalesChannelProductEntity::class, required: true)
                ->primitive('productId', 'string')
                ->build()],
            $this->loaderConfigMap('media_loader', new LoaderConfigSpecification([
                new ConfigKeySpecification('property', ConfigKeyKind::PropertyReference, 'string', required: true),
            ])),
            $this->encodingSerializers(['property' => 'productId']),
            $this->storedLoaderProvider(CategoryEntity::class),
        )->analyze([$element], $rootContext)->report;

        static::assertSame([], $report->bindingErrors());
    }

    #[TestDox('does not flag a deep required consumer when an intermediate redistributes matching element-provided context')]
    public function testRedistributingIntermediateSatisfiesDeepRequiredChain(): void
    {
        $level3 = StoredElementBuilder::create('Sw:Block', 'level-3')
            ->withConsumer('product', ContextType::Single, required: true)
            ->build();
        $level2 = StoredElementBuilder::create('Sw:Block', 'level-2')
            ->withConsumer('product', ContextType::Single, redistribute: true)
            ->withSlot('content', [$level3])
            ->build();
        $root = StoredElementBuilder::create('Sw:Provider', 'root-1')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withDataRequirement('product', 'entity', static::createStub(AbstractContentDataLoaderConfig::class))
            ->withSlot('content', [$level2])
            ->build();

        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('resolveProducedType')->willReturn(SalesChannelProductEntity::class);

        $report = $this->diagnostics(
            [
                'Sw:Provider' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Provider')->reference('product', SalesChannelProductEntity::class)->build(),
                'Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build(),
            ],
            map: $this->loaderConfigMap('entity', new LoaderConfigSpecification([])),
            loaderProvider: $this->loaderProvider($loader),
        )->analyze([$root], [])->report;

        static::assertSame([], $report->bindingErrors());
    }

    #[TestDox('produces a broken_required_chain binding error for a required parent-scope consumer whose key exists only in the root-ambient context')]
    public function testParentScopeConsumerIsNotSatisfiedByRootAmbientContext(): void
    {
        // The exclusivity pin. The uniform availability formula appends the root-ambient set at every depth, so
        // without the scope split this consumer would pass the gate and then render nothing: delivery hands a
        // root-ambient value to root-scoped consumers alone.
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withConsumer('product', ContextType::Single, required: true)
            ->build();

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()])
            ->analyze([$element], $this->rootAmbientProductContext())->report;

        $error = $this->onlyBindingError($report->bindingErrors());
        static::assertSame(ViolationCode::BrokenRequiredChain, $error->code);
        static::assertSame('product', $error->key);
        static::assertSame('Required context "product" is provided by no ancestor.', $error->message);
    }

    #[TestDox('does not flag a required root-scoped consumer whose key the root-ambient context supplies, at any depth')]
    public function testRootScopeConsumerIsSatisfiedByRootAmbientContextAtDepth(): void
    {
        $deep = StoredElementBuilder::create('Sw:Block', 'deep-1')
            ->withConsumer('product', ContextType::Single, required: true, scope: ConsumerScope::Root)
            ->build();
        $level2 = StoredElementBuilder::create('Sw:Block', 'level-2')
            ->withSlot('content', [$deep])
            ->build();
        $root = StoredElementBuilder::create('Sw:Block', 'root-1')
            ->withSlot('content', [$level2])
            ->build();

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()])
            ->analyze([$root], $this->rootAmbientProductContext())->report;

        static::assertSame([], $report->bindingErrors());
    }

    #[TestDox('produces a broken_required_chain binding error naming the root source for a required root-scoped consumer the bound source does not supply')]
    public function testRootScopeConsumerWithoutMatchingAmbientKeyIsBroken(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withConsumer('category', ContextType::Single, required: true, scope: ConsumerScope::Root)
            ->build();

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()])
            ->analyze([$element], $this->rootAmbientProductContext())->report;

        $error = $this->onlyBindingError($report->bindingErrors());
        static::assertSame(ViolationCode::BrokenRequiredChain, $error->code);
        static::assertSame('Required root-scoped context "category" is supplied by no bound source.', $error->message);
    }

    #[TestDox('produces a broken_required_chain binding error for a required root-scoped consumer whose key exists only as element-provided context')]
    public function testRootScopeConsumerIsNotSatisfiedByElementProvidedContext(): void
    {
        // The mirror of the exclusivity pin: a root-scoped consumer draws on the ambient half alone, so an
        // ancestor providing the same key answers for nothing.
        $child = StoredElementBuilder::create('Sw:Block', 'child-1')
            ->withConsumer('product', ContextType::Single, required: true, scope: ConsumerScope::Root)
            ->build();
        $root = StoredElementBuilder::create('Sw:Provider', 'root-1')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withDataRequirement('product', 'entity', static::createStub(AbstractContentDataLoaderConfig::class))
            ->withSlot('content', [$child])
            ->build();

        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('resolveProducedType')->willReturn(SalesChannelProductEntity::class);

        $report = $this->diagnostics(
            [
                'Sw:Provider' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Provider')->reference('product', SalesChannelProductEntity::class)->build(),
                'Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build(),
            ],
            map: $this->loaderConfigMap('entity', new LoaderConfigSpecification([])),
            loaderProvider: $this->loaderProvider($loader),
        )->analyze([$root], [])->report;

        $error = $this->onlyBindingError($report->bindingErrors());
        static::assertSame(ViolationCode::BrokenRequiredChain, $error->code);
        static::assertSame('child-1', $error->elementId);
    }

    #[TestDox('treats a required dotted parent-scope consumer whose base segment names an ancestor-provided key as satisfied')]
    public function testDottedParentScopeConsumerIsSatisfiedByItsBaseKey(): void
    {
        // The exact-key comparison this replaces false-positived every required dotted consumer that delivery
        // would in fact resolve through the base struct. No root-ambient set is passed, so only the
        // element-provided half can satisfy this consumer.
        $child = StoredElementBuilder::create('Sw:Block', 'child-1')
            ->withConsumer('product.manufacturer', ContextType::Single, required: true)
            ->build();
        $root = StoredElementBuilder::create('Sw:Provider', 'root-1')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withDataRequirement('product', 'entity', static::createStub(AbstractContentDataLoaderConfig::class))
            ->withSlot('content', [$child])
            ->build();

        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('resolveProducedType')->willReturn(SalesChannelProductEntity::class);

        $report = $this->diagnostics(
            [
                'Sw:Provider' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Provider')->reference('product', SalesChannelProductEntity::class)->build(),
                'Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build(),
            ],
            map: $this->loaderConfigMap('entity', new LoaderConfigSpecification([])),
            loaderProvider: $this->loaderProvider($loader),
        )->analyze([$root], [])->report;

        static::assertSame([], $report->bindingErrors());
    }

    #[TestDox('treats a required dotted root-scoped consumer whose base segment names a root-ambient key as satisfied')]
    public function testDottedRootScopeConsumerIsSatisfiedByItsBaseKey(): void
    {
        // The root half of the same rule, and no element in this tree provides anything, so the ambient entry is
        // the only thing that can satisfy the consumer. A fixture that also carried an ancestor-provided
        // `product` would pass even with the scope filter removed, proving nothing about the root half.
        $child = StoredElementBuilder::create('Sw:Block', 'child-1')
            ->withConsumer('product.manufacturer', ContextType::Single, required: true, scope: ConsumerScope::Root)
            ->build();
        $root = StoredElementBuilder::create('Sw:Block', 'root-1')
            ->withSlot('content', [$child])
            ->build();

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()])
            ->analyze([$root], $this->rootAmbientProductContext())->report;

        static::assertSame([], $report->bindingErrors());
    }

    #[TestDox('emits an orphaned_provider warning for a provider whose only consumer in scope is root-scoped')]
    public function testProviderConsumedOnlyByARootScopedConsumerIsOrphaned(): void
    {
        // A root-scoped consumer takes its value from the layout's bound source, so the provider under the same
        // key feeds nothing and is as orphaned as one with no consumer at all.
        $child = StoredElementBuilder::create('Sw:Block', 'child-1')
            ->withConsumer('product', ContextType::Single, scope: ConsumerScope::Root)
            ->build();
        $root = StoredElementBuilder::create('Sw:Block', 'root-1')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('content', [$child])
            ->build();

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()])->analyze([$root], null)->report;

        $warning = $this->single(array_filter($report->violations, static fn (Violation $v): bool => $v->code === ViolationCode::OrphanedProvider));
        static::assertSame('root-1', $warning->elementId);
        static::assertSame('product', $warning->key);
    }

    #[TestDox('emits an orphaned_provider warning for a provider whose only consumer in scope is an item mapping')]
    public function testProviderConsumedOnlyByAnItemMappingIsOrphaned(): void
    {
        $child = StoredElementBuilder::create('Sw:Block', 'child-1')
            ->withConsumer('product', ContextType::Single, scope: ConsumerScope::Item, source: MappingSourceReference::root('product'))
            ->build();
        $root = StoredElementBuilder::create('Sw:Block', 'root-1')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('content', [$child])
            ->build();

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()])->analyze([$root], null)->report;

        $warning = $this->single(array_filter($report->violations, static fn (Violation $v): bool => $v->code === ViolationCode::OrphanedProvider));
        static::assertSame('root-1', $warning->elementId);
    }

    #[TestDox('emits no orphaned_provider warning for a provider whose key a grandchild consumes')]
    public function testProviderConsumedByAGrandchildIsNotOrphaned(): void
    {
        $grandchild = StoredElementBuilder::create('Sw:Block', 'grandchild-1')
            ->withConsumer('product', ContextType::Single)
            ->build();
        $child = StoredElementBuilder::create('Sw:Block', 'child-1')
            ->withSlot('content', [$grandchild])
            ->build();
        $root = StoredElementBuilder::create('Sw:Block', 'root-1')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('content', [$child])
            ->build();

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()])->analyze([$root], null)->report;

        static::assertSame([], array_values(array_filter($report->violations, static fn (Violation $v): bool => $v->code === ViolationCode::OrphanedProvider)));
    }

    /**
     * @return iterable<string, array{list<ProvidedContext>|null}>
     */
    public static function rootContextWithoutRootSourceProvider(): iterable
    {
        yield 'no root context either' => [null];
        yield 'a root context without its source id' => [[]];
    }

    /**
     * @param list<ProvidedContext>|null $rootContext
     */
    #[DataProvider('rootContextWithoutRootSourceProvider')]
    #[TestDox('reports an item mapping outside every repeated slot as invalid_mapping without a bound root source')]
    public function testReportsAMisplacedItemMappingWithoutARootSource(?array $rootContext): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withConsumer('product', ContextType::Single, scope: ConsumerScope::Item, source: MappingSourceReference::root('product'))
            ->build();

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->reference('product', SalesChannelProductEntity::class, mappable: true)->build()])
            ->analyze([$element], $rootContext)->report;

        $violation = $this->single(array_filter($report->violations, static fn (Violation $v): bool => $v->code === ViolationCode::InvalidMapping));
        static::assertSame('el-1', $violation->elementId);
        static::assertSame('product', $violation->key);
        static::assertSame(ContentSystemException::itemMappingOutsideRepeatedSlot('product', 'product')->getMessage(), $violation->message);
    }

    /**
     * @param list<ProvidedContext>|null $rootContext
     * @param list<string> $expectedMessages
     */
    #[DataProvider('itemTokensWithoutRootSourceProvider')]
    #[TestDox('judges item tokens against their item source without a bound root source, and root tokens only without a root context')]
    public function testJudgesItemTokensWithoutARootSource(?array $rootContext, array $expectedMessages): void
    {
        $text = StoredElementBuilder::create('Sw:Content:Text', 'el-1')
            ->withProperties(['text' => '{{map:product.name}} {{map:item@item.name}} {{map:item@item.missing}}'])
            ->build();
        $loop = StoredElementBuilder::create('Sw:Loop', 'loop')->withSlot('card', [$text])->build();

        $report = $this->diagnostics(
            [
                'Sw:Content:Text' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Content:Text')
                    ->primitive('text', 'string', inlineMappable: true)
                    ->build(),
                'Sw:Loop' => new ContentSystemElementTypeSpecification('Sw:Loop', 'Loop', '', null, null, new CopilotSpecification('', []), [], [
                    new SlotSpecification('card', null, [], '', repeat: new SlotRepeatSpecification('items', 'item')),
                ]),
            ],
            candidates: ['item.name' => new MappingCandidate('item.name', 'Name', '', 'basic', 'string')],
        )->analyze([$loop], $rootContext)->report;

        $violations = array_values(array_filter($report->violations, static fn (Violation $v): bool => $v->code === ViolationCode::InvalidMapping));
        static::assertSame($expectedMessages, array_map(static fn (Violation $v): string => $v->message, $violations));
        static::assertSame(['el-1'], array_values(array_unique(array_map(static fn (Violation $v): string => $v->elementId, $violations))));
    }

    /**
     * @return iterable<string, array{list<ProvidedContext>|null, list<string>}>
     */
    public static function itemTokensWithoutRootSourceProvider(): iterable
    {
        $unknownItemPath = ContentSystemException::unknownInlineItemMappingPath('item.missing', 'item')->getMessage();

        yield 'no root context either' => [null, [ContentSystemException::inlineMappingRequiresRootSource('product.name', 'text')->getMessage(), $unknownItemPath]];
        yield 'a root context without its source id' => [[], [$unknownItemPath]];
    }

    /**
     * @param list<ProvidedContext>|null $rootContext
     */
    #[DataProvider('rootContextWithoutRootSourceProvider')]
    #[TestDox('leaves every root-scoped mapping unjudged without a bound root source, one onto an undeclared property included')]
    public function testLeavesRootScopedMappingsUnjudgedWithoutARootSource(?array $rootContext): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withConsumer('nonexistent', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::root('product'))
            ->withConsumer('product', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::root('product', 'unknown'))
            ->build();

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->reference('product', SalesChannelProductEntity::class, mappable: true)->build()])
            ->analyze([$element], $rootContext)->report;

        static::assertSame([], array_values(array_filter($report->violations, static fn (Violation $v): bool => $v->code === ViolationCode::InvalidMapping)));
    }

    #[TestDox('counts no Item candidate as usable, so two of them leave a required reference unresolved_required rather than ambiguous_required')]
    public function testTwoItemCandidatesAreUnresolvedRequired(): void
    {
        $registry = $this->registry(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->reference('product', SalesChannelProductEntity::class, required: true)->build()]);
        $elementResolver = static::createStub(ElementResolver::class);
        $elementResolver->method('resolve')->willReturn([new PropertyResolution(
            key: 'product',
            kind: PropertyKind::Reference,
            required: true,
            fqcn: SalesChannelProductEntity::class,
            candidates: [
                new ResolutionCandidate(origin: CandidateOrigin::Item, contextKey: 'product'),
                new ResolutionCandidate(origin: CandidateOrigin::Item, contextKey: 'product.parent'),
            ],
        )]);
        $typeResolver = static::createStub(AbstractContentSystemDataLoaderMapResolver::class);
        $typeResolver->method('resolve')->willReturn(new ContentSystemDataLoaderMap([], []));
        $loaderProvider = static::createStub(DataLoaderProvider::class);
        $diagnostics = new LayoutDiagnostics(
            static::createStub(AvailableContextResolver::class),
            $elementResolver,
            $registry,
            new RootContextMapper($loaderProvider),
            $typeResolver,
            static::createStub(DataLoaderConfigSerializerProvider::class),
            $this->styleOptionRegistry([]),
            new ContextPathResolver(),
            $this->languageLoader(),
            new MappingConsumers(),
            $this->mappingInspector($registry, []),
            new RepeatedSlotResolver($registry),
        );

        $report = $diagnostics->analyze([new StoredElement('el-1', 'Sw:Block')], [])->report;

        static::assertSame(ViolationCode::UnresolvedRequired, $this->onlyBindingError($report->bindingErrors())->code);
    }

    #[TestDox('counts a Root candidate as usable, so two competing root-ambient offers are ambiguous_required rather than unresolved_required')]
    public function testTwoRootCandidatesAreAmbiguousRequired(): void
    {
        $tree = [new StoredElement('el-1', 'Sw:Block')];

        $rootContext = [
            $this->rootAmbientProductContext()[0],
            new ProvidedContext(
                contextKey: 'featuredProduct',
                fqcn: SalesChannelProductEntity::class,
                contextType: ContextType::Single,
                providerElementId: null,
                distribution: DistributionStrategy::Broadcast,
                root: true,
            ),
        ];

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->reference('product', SalesChannelProductEntity::class, required: true)->build()])
            ->analyze($tree, $rootContext)->report;

        $error = $this->onlyBindingError($report->bindingErrors());
        static::assertSame(ViolationCode::AmbiguousRequired, $error->code);
        // Pins that both candidates really carry the Root origin. Without it the test also passes when the flag
        // mapping misclassifies them as Parent, which would leave the Root arm of the usable filter untested.
        static::assertSame(
            [CandidateOrigin::Root, CandidateOrigin::Root],
            array_map(static fn (ResolutionCandidate $candidate): CandidateOrigin => $candidate->origin, $error->candidates),
        );
    }

    #[TestDox('backs a declared provider via valid applied wiring so a descendant consumer requiring that context is no longer broken_required_chain')]
    public function testAppliedWiringBacksDeclaredProviderAndSatisfiesDescendantChain(): void
    {
        $child = StoredElementBuilder::create('Sw:Block', 'child-1')
            ->withConsumer('product', ContextType::Single, required: true)
            ->build();
        $root = StoredElementBuilder::create('Sw:Provider', 'root-1')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withDataRequirement('product', 'entity', static::createStub(AbstractContentDataLoaderConfig::class))
            ->withSlot('content', [$child])
            ->build();

        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('resolveProducedType')->willReturn(SalesChannelProductEntity::class);

        $analysis = $this->diagnostics(
            [
                'Sw:Provider' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Provider')->reference('product', SalesChannelProductEntity::class)->build(),
                'Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build(),
            ],
            loaderProvider: $this->loaderProvider($loader),
        )->analyze([$root], []);

        static::assertSame([], $analysis->report->bindingErrors());
        static::assertNotNull($analysis->resolutions['root-1'][0]->resolved);
        static::assertSame(CandidateOrigin::Stored, $analysis->resolutions['root-1'][0]->resolved->origin);
    }

    #[TestDox('accepts an unsatisfied required reference in the well-formedness subset, emits no binding errors and exposes the analysed element in the resolutions map')]
    public function testWellFormednessSubsetIgnoresBinding(): void
    {
        $tree = [new StoredElement('el-1', 'Sw:Block')];

        $analysis = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->reference('product', SalesChannelProductEntity::class, required: true)->build()])
            ->analyze($tree, null);

        static::assertTrue($analysis->report->isWellFormed());
        static::assertSame([], $analysis->report->bindingErrors());
        static::assertArrayHasKey('el-1', $analysis->resolutions);
    }

    #[TestDox('reports a required reference whose only candidates are incomplete loaders as unresolved_required, not ambiguous_required')]
    public function testIncompleteLoaderCandidatesAreUnresolvedNotAmbiguous(): void
    {
        $tree = [new StoredElement('el-1', 'Sw:Block')];

        // Each loader's specification requires a "property" config key its empty template does not fill, so the
        // derived residual is non-empty and both candidates are incomplete.
        $requiresProperty = new LoaderConfigSpecification([
            new ConfigKeySpecification('property', ConfigKeyKind::PropertyReference, 'string', required: true),
        ]);

        $map = new ContentSystemDataLoaderMap(
            [
                'category_a' => [new LoaderTypeCapability(CategoryEntity::class)],
                'category_b' => [new LoaderTypeCapability(CategoryEntity::class)],
            ],
            [
                'category_a' => $requiresProperty,
                'category_b' => $requiresProperty,
            ],
        );

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->reference('category', CategoryEntity::class, required: true)->build()],
            $map,
        )->analyze($tree, [])->report;

        $error = $this->onlyBindingError($report->bindingErrors());
        static::assertSame(ViolationCode::UnresolvedRequired, $error->code);
        static::assertCount(2, $error->candidates);
    }

    #[TestDox('produces a broken_required_chain binding error for a required acceptsContext with no provider')]
    public function testBrokenRequiredChain(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withConsumer('product', ContextType::Single, required: true)
            ->build();

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()])->analyze([$element], [])->report;

        static::assertSame(ViolationCode::BrokenRequiredChain, $this->onlyBindingError($report->bindingErrors())->code);
    }

    #[TestDox('flags a deep required consumer reached only through a non-redistributing intermediate as broken_required_chain at that consumer, leaving the intermediate satisfied')]
    public function testNonRedistributingIntermediateBreaksDeepRequiredChain(): void
    {
        $level3 = StoredElementBuilder::create('Sw:Block', 'level-3')
            ->withConsumer('product', ContextType::Single, required: true)
            ->build();
        $level2 = StoredElementBuilder::create('Sw:Block', 'level-2')
            ->withConsumer('product', ContextType::Single, required: true)
            ->withSlot('content', [$level3])
            ->build();
        $root = StoredElementBuilder::create('Sw:Provider', 'root-1')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('content', [$level2])
            ->build();

        $report = $this->diagnostics(
            [
                'Sw:Provider' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Provider')->reference('product', SalesChannelProductEntity::class)->build(),
                'Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build(),
            ],
            new ContentSystemDataLoaderMap(
                ['product_loader' => [new LoaderTypeCapability(SalesChannelProductEntity::class)]],
                ['product_loader' => new LoaderConfigSpecification([])],
            ),
            $this->decodingSerializers(),
        )->analyze([$root], [])->report;

        $error = $this->onlyBindingError($report->bindingErrors());
        static::assertSame(ViolationCode::BrokenRequiredChain, $error->code);
        static::assertSame('level-3', $error->elementId);
    }

    #[TestDox('flags a descendant requiring a declared provider whose own property does not resolve on the providing element as broken_required_chain')]
    public function testUnbackedDeclaredProviderBreaksDescendantChain(): void
    {
        $child = StoredElementBuilder::create('Sw:Block', 'child-1')
            ->withConsumer('product', ContextType::Single, required: true)
            ->build();
        $root = StoredElementBuilder::create('Sw:Provider', 'root-1')
            ->withProvider('product', BroadcastDistributionConfig::simple())
            ->withSlot('content', [$child])
            ->build();

        $report = $this->diagnostics([
            'Sw:Provider' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Provider')->reference('product', SalesChannelProductEntity::class)->build(),
            'Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build(),
        ])->analyze([$root], [])->report;

        $error = $this->onlyBindingError($report->bindingErrors());
        static::assertSame(ViolationCode::BrokenRequiredChain, $error->code);
        static::assertSame('child-1', $error->elementId);
    }

    #[TestDox('reports a duplicate element id across roots as an intrinsic error')]
    public function testDuplicateElementId(): void
    {
        $tree = [new StoredElement('dup', 'Sw:Block'), new StoredElement('dup', 'Sw:Block')];

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()])->analyze($tree, null)->report;

        static::assertFalse($report->isWellFormed());
        static::assertSame(ViolationCode::DuplicateElementId, $this->onlyIntrinsicError($report->intrinsicErrors())->code);
    }

    #[TestDox('reports an unregistered component as an intrinsic error')]
    public function testUnregisteredComponent(): void
    {
        $tree = [new StoredElement('el-1', 'Sw:Missing')];

        $report = $this->diagnostics([])->analyze($tree, null)->report;

        static::assertFalse($report->isWellFormed());
        static::assertSame(ViolationCode::UnregisteredComponent, $this->onlyIntrinsicError($report->intrinsicErrors())->code);
    }

    public function testReportsAFilledRepeatedSlotInsideAnotherRepeatedSlotOnItsOwner(): void
    {
        $inner = StoredElementBuilder::create('Sw:Loop', 'inner')->withSlot('card', [new StoredElement('text', 'Sw:Block')])->build();
        $wrapper = StoredElementBuilder::create('Sw:Loop', 'wrapper')->withSlot('plain', [$inner])->build();
        $outer = StoredElementBuilder::create('Sw:Loop', 'outer')->withSlot('card', [$wrapper])->build();

        $report = $this->repeatingDiagnostics()->analyze([$outer], null)->report;

        static::assertFalse($report->isWellFormed());
        $error = $this->onlyIntrinsicError($report->intrinsicErrors());
        static::assertSame(ViolationCode::NestedRepeatedSlot, $error->code);
        static::assertSame('inner', $error->elementId);
        static::assertNull($error->key);
        static::assertSame('Repeated slot "card" is filled inside another repeated slot. Nested repeated slots are not supported.', $error->message);
    }

    /**
     * @return iterable<string, array{StoredElement}>
     */
    public static function repeatedSlotWithoutNestingProvider(): iterable
    {
        yield 'a filled repeated slot with a plain slot below it' => [
            StoredElementBuilder::create('Sw:Loop', 'outer')->withSlot('card', [
                StoredElementBuilder::create('Sw:Loop', 'inner')->withSlot('plain', [new StoredElement('text', 'Sw:Block')])->build(),
            ])->build(),
        ];

        yield 'an empty repeated slot inside a repeated slot' => [
            StoredElementBuilder::create('Sw:Loop', 'outer')->withSlot('card', [
                StoredElementBuilder::create('Sw:Loop', 'inner')->withSlot('card', [])->build(),
            ])->build(),
        ];

        yield 'two repeated slots side by side' => [
            StoredElementBuilder::create('Sw:Loop', 'outer')->withSlot('plain', [
                StoredElementBuilder::create('Sw:Loop', 'first')->withSlot('card', [new StoredElement('a', 'Sw:Block')])->build(),
                StoredElementBuilder::create('Sw:Loop', 'second')->withSlot('card', [new StoredElement('b', 'Sw:Block')])->build(),
            ])->build(),
        ];
    }

    #[DataProvider('repeatedSlotWithoutNestingProvider')]
    public function testAcceptsRepeatedSlotsThatDoNotNest(StoredElement $root): void
    {
        $report = $this->repeatingDiagnostics()->analyze([$root], null)->report;

        static::assertTrue($report->isWellFormed());
        static::assertSame([], $report->violations);
    }

    public function testReportsOnlyTheUnregisteredComponentInsideARepeatedSlot(): void
    {
        $outer = StoredElementBuilder::create('Sw:Loop', 'outer')->withSlot('card', [
            StoredElementBuilder::create('Sw:Missing', 'missing')->withSlot('card', [new StoredElement('text', 'Sw:Block')])->build(),
        ])->build();

        $report = $this->repeatingDiagnostics()->analyze([$outer], null)->report;

        static::assertSame(ViolationCode::UnregisteredComponent, $this->onlyIntrinsicError($report->intrinsicErrors())->code);
    }

    #[TestDox('reports a stored value disagreeing with its declared primitive type as an intrinsic error naming the key and both types')]
    public function testMismatchedPropertyTypeIsIntrinsicError(): void
    {
        $tree = [StoredElementBuilder::create('Sw:Block', 'el-1')->withProperty('count', 'not-an-int')->build()];

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('count', 'integer')->build()])
            ->analyze($tree, null)->report;

        $violation = $this->onlyIntrinsicError($report->intrinsicErrors());

        static::assertFalse($report->isWellFormed());
        static::assertSame(ViolationCode::MismatchedPropertyType, $violation->code);
        static::assertSame('el-1', $violation->elementId);
        static::assertSame('count', $violation->key);
        static::assertSame('Property "count" is declared as "integer" but carries a value of type "string".', $violation->message);
    }

    #[TestDox('reports a collision per declaring element, so the repeat suppression does not collapse two elements')]
    public function testProviderDeliveryCollisionsOnDistinctElementsAreReportedSeparately(): void
    {
        // Dedup discrimination: each owner carries a child, so each collision is raised twice and the
        // suppression has to fire — but it is keyed on the declaring element, not on the violation code
        // alone, so the two owners still report separately. A key too broad to tell them apart would
        // report once and pass every other collision test in this file.
        $ownerA = StoredElementBuilder::create('Sw:Block', 'el-owner-a')
            ->withProvider('product', BroadcastDistributionConfig::aliased('item'))
            ->withProvider('category', BroadcastDistributionConfig::aliased('item'))
            ->withSlot('content', [StoredElementBuilder::create('Sw:Block', 'el-child-a')->build()])
            ->build();
        $ownerB = StoredElementBuilder::create('Sw:Block', 'el-owner-b')
            ->withProvider('manufacturer', BroadcastDistributionConfig::aliased('box'))
            ->withProvider('media', BroadcastDistributionConfig::aliased('box'))
            ->withSlot('content', [StoredElementBuilder::create('Sw:Block', 'el-child-b')->build()])
            ->build();

        $violations = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()])
            ->analyze([$ownerA, $ownerB], null)->report->intrinsicErrors();

        static::assertSame(
            ['el-owner-a', 'el-owner-b'],
            array_map(static fn (Violation $violation): string => $violation->elementId, $violations),
        );
    }

    #[TestDox('produces an unresolved_required binding error for a required reference with no candidate')]
    public function testUnresolvedRequired(): void
    {
        $tree = [new StoredElement('el-1', 'Sw:Block')];

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->reference('product', SalesChannelProductEntity::class, required: true)->build()])
            ->analyze($tree, [])->report;

        static::assertSame(ViolationCode::UnresolvedRequired, $this->onlyBindingError($report->bindingErrors())->code);
    }

    #[TestDox('produces an ambiguous_required binding error carrying candidates when two complete loaders match')]
    public function testAmbiguousRequired(): void
    {
        $tree = [new StoredElement('el-1', 'Sw:Block')];

        $map = new ContentSystemDataLoaderMap(
            [
                'category_a' => [new LoaderTypeCapability(CategoryEntity::class)],
                'category_b' => [new LoaderTypeCapability(CategoryEntity::class)],
            ],
            [
                'category_a' => new LoaderConfigSpecification([]),
                'category_b' => new LoaderConfigSpecification([]),
            ],
        );

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->reference('category', CategoryEntity::class, required: true)->build()],
            $map,
            $this->decodingSerializers(),
        )->analyze($tree, [])->report;

        $error = $this->onlyBindingError($report->bindingErrors());
        static::assertSame(ViolationCode::AmbiguousRequired, $error->code);
        static::assertCount(2, $error->candidates);
    }

    #[TestDox('emits an unresolved_optional warning naming the element and key for an optional reference with no candidate, without blocking resolvability')]
    public function testOptionalReferenceWithoutCandidateIsUnresolvedOptional(): void
    {
        $tree = [new StoredElement('el-1', 'Sw:Block')];

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->reference('product', SalesChannelProductEntity::class)->build()])
            ->analyze($tree, [])->report;

        $warning = $this->single($report->violations);
        static::assertSame(ViolationCode::UnresolvedOptional, $warning->code);
        static::assertSame('el-1', $warning->elementId);
        static::assertSame('product', $warning->key);
        static::assertSame('Optional property "product" has no source.', $warning->message);
        static::assertSame([], $warning->candidates);
        static::assertSame([], $report->bindingErrors());
    }

    #[TestDox('emits no unresolved_optional warning for an optional reference whose competing candidates leave it unresolved')]
    public function testOptionalReferenceWithAmbiguousCandidatesIsNotUnresolvedOptional(): void
    {
        $rootContext = [
            $this->rootAmbientProductContext()[0],
            new ProvidedContext(
                contextKey: 'featuredProduct',
                fqcn: SalesChannelProductEntity::class,
                contextType: ContextType::Single,
                providerElementId: null,
                distribution: DistributionStrategy::Broadcast,
                root: true,
            ),
        ];

        $analysis = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->reference('product', SalesChannelProductEntity::class)->build()])
            ->analyze([new StoredElement('el-1', 'Sw:Block')], $rootContext);

        // Pins the state this case turns on: the optional reference is unresolved while candidates exist, so only
        // the empty-candidates condition keeps the unresolved_optional warning from firing.
        static::assertNull($analysis->resolutions['el-1'][0]->resolved);
        static::assertCount(2, $analysis->resolutions['el-1'][0]->candidates);
        static::assertSame([], $analysis->report->violations);
    }

    #[TestDox('raises an independent mismatched_reference_type intrinsic violation and unresolved_required binding violation for a required reference whose applied wiring produces the wrong type')]
    public function testMismatchedAppliedWiringRaisesIntrinsicAndBindingViolationsIndependently(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withDataRequirement('product', 'entity', static::createStub(AbstractContentDataLoaderConfig::class))
            ->build();

        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('resolveProducedType')->willReturn(CategoryEntity::class);

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->reference('product', SalesChannelProductEntity::class, required: true)->build()],
            loaderProvider: $this->loaderProvider($loader),
        )->analyze([$element], [])->report;

        $mismatch = $this->onlyIntrinsicError($report->intrinsicErrors());

        static::assertFalse($report->isWellFormed());
        static::assertSame(ViolationCode::MismatchedReferenceType, $mismatch->code);
        static::assertSame('product', $mismatch->key);
        static::assertSame(
            \sprintf('Stored wiring for "product" produces "%s", which is not assignable to declared type "%s".', CategoryEntity::class, SalesChannelProductEntity::class),
            $mismatch->message,
        );
        static::assertSame(ViolationCode::UnresolvedRequired, $this->onlyBindingError($report->bindingErrors())->code);
    }

    #[TestDox('reports no intrinsic error for applied wiring whose produced type is a subclass of the declared reference type')]
    public function testAppliedWiringProducingASubclassOfTheDeclaredTypeIsWellFormed(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withDataRequirement('product', 'entity', static::createStub(AbstractContentDataLoaderConfig::class))
            ->build();

        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('resolveProducedType')->willReturn(SalesChannelProductEntity::class);

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->reference('product', ProductEntity::class)->build()],
            loaderProvider: $this->loaderProvider($loader),
        )->analyze([$element], null)->report;

        static::assertSame([], $report->intrinsicErrors());
    }

    /**
     * @param string|list<string> $declaredType
     */
    #[DataProvider('nonReferenceDeclarationProvider')]
    #[TestDox('reports no intrinsic error for applied wiring stored under a key declared as $_dataName')]
    public function testAppliedWiringUnderANonReferenceDeclarationIsWellFormed(string|array $declaredType): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withDataRequirement('product', 'entity', static::createStub(AbstractContentDataLoaderConfig::class))
            ->build();

        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('resolveProducedType')->willReturn(SalesChannelProductEntity::class);

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->declared('product', $declaredType)->build()],
            loaderProvider: $this->loaderProvider($loader),
        )->analyze([$element], null)->report;

        static::assertSame([], $report->intrinsicErrors());
    }

    #[TestDox('reports no intrinsic error for applied wiring stored under a key the component does not declare')]
    public function testAppliedWiringUnderAnUndeclaredKeyIsWellFormed(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withDataRequirement('product', 'entity', static::createStub(AbstractContentDataLoaderConfig::class))
            ->build();

        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('resolveProducedType')->willReturn(SalesChannelProductEntity::class);

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()],
            loaderProvider: $this->loaderProvider($loader),
        )->analyze([$element], null)->report;

        static::assertSame([], $report->intrinsicErrors());
    }

    #[TestDox('emits one unfilled_required_input per unfilled required propertyReference key for a multi-reference loader')]
    public function testMultiReferenceLoaderEmitsOneViolationPerUnfilledInput(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withDataRequirement('product', 'pair_loader', static::createStub(AbstractContentDataLoaderConfig::class))
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()
                ->reference('product', SalesChannelProductEntity::class, required: true)
                ->primitive('productId', 'string')
                ->primitive('productSku', 'string')
                ->build()],
            $this->loaderConfigMap('pair_loader', new LoaderConfigSpecification([
                new ConfigKeySpecification('idProperty', ConfigKeyKind::PropertyReference, 'string', required: true),
                new ConfigKeySpecification('skuProperty', ConfigKeyKind::PropertyReference, 'string', required: true),
            ])),
            $this->encodingSerializers(['idProperty' => 'productId', 'skuProperty' => 'productSku']),
            $this->storedLoaderProvider(SalesChannelProductEntity::class),
        )->analyze([$element], [])->report;

        $errors = $report->bindingErrors();
        static::assertCount(2, $errors);
        static::assertCount(2, array_filter($errors, static fn (Violation $v): bool => $v->code === ViolationCode::UnfilledRequiredInput));
        static::assertEqualsCanonicalizing(
            ['productId', 'productSku'],
            array_map(static fn (Violation $v): ?string => $v->key, $errors),
        );
    }

    #[TestDox('propagates a non-client-defect exception during config resolution instead of converting it to invalid_config')]
    public function testInternalFaultPropagates(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withDataRequirement('product', 'entity', static::createStub(AbstractContentDataLoaderConfig::class))
            ->build();

        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('resolveProducedType')->willThrowException(ContentSystemException::layoutNotFound('x'));

        $diagnostics = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()], loaderProvider: $this->loaderProvider($loader));

        $this->expectExceptionObject(ContentSystemException::layoutNotFound('x'));

        $diagnostics->analyze([$element], null);
    }

    /**
     * @param array<string, mixed>|string|null $value
     */
    #[DataProvider('rejectsTranslatableShapeProvider')]
    #[TestDox('reports $_dataName on a translatable property as an intrinsic mismatched_property_type error')]
    public function testMismatchedTranslatableShapeIsIntrinsicError(array|string|null $value, string $actualType): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')->withProperty('text', $value)->build();

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('text', 'string', translatable: true)->build()])
            ->analyze([$element], null)->report;

        $violation = $this->onlyIntrinsicError($report->intrinsicErrors());

        static::assertFalse($report->isWellFormed());
        static::assertSame(ViolationCode::MismatchedPropertyType, $violation->code);
        static::assertSame('text', $violation->key);
        static::assertSame(
            \sprintf('Property "text" is declared as "string (translatable)" but carries a value of type "%s".', $actualType),
            $violation->message,
        );
    }

    #[TestDox('reports a language map entry whose key names no existing language as a dangling_language warning naming the element, property and key')]
    public function testDanglingLanguageIsReportedPerUnknownKey(): void
    {
        $danglingLanguageId = Uuid::randomHex();
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withProperty('text', [Defaults::LANGUAGE_SYSTEM => 'Hallo', $danglingLanguageId => 'Ciao'])
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('text', 'string', translatable: true)->build()],
            languageLoader: $this->languageLoader(Defaults::LANGUAGE_SYSTEM),
        )->analyze([$element], null)->report;

        // single() also discriminates the anchor entry, whose language the loader reports as existing.
        $warning = $this->single(array_filter($report->violations, static fn (Violation $v): bool => $v->code === ViolationCode::DanglingLanguage));
        static::assertSame('el-1', $warning->elementId);
        static::assertSame('text', $warning->key);
        static::assertSame(
            \sprintf('Property "text" carries a translation for language "%s", which does not exist.', $danglingLanguageId),
            $warning->message,
        );
    }

    #[TestDox('keeps a layout carrying a dangling language entry well-formed')]
    public function testDanglingLanguageDoesNotBlockPersistence(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withProperty('text', [Defaults::LANGUAGE_SYSTEM => 'Hallo', Uuid::randomHex() => 'Ciao'])
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('text', 'string', translatable: true)->build()],
            languageLoader: $this->languageLoader(Defaults::LANGUAGE_SYSTEM),
        )->analyze([$element], null)->report;

        static::assertCount(1, $report->violations);
        static::assertSame(ViolationCode::DanglingLanguage, $report->violations[0]->code);
        static::assertTrue($report->isWellFormed());
        static::assertSame([], $report->intrinsicErrors());
    }

    #[TestDox('reports a language map under a non-translatable property as a property-type error only, never as a dangling_language warning')]
    public function testLanguageMapUnderANonTranslatablePropertyIsNotDangling(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withProperty('text', [Defaults::LANGUAGE_SYSTEM => 'Hallo', Uuid::randomHex() => 'Ciao'])
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('text', 'string')->build()],
            languageLoader: $this->languageLoader(Defaults::LANGUAGE_SYSTEM),
        )->analyze([$element], null)->report;

        static::assertSame(ViolationCode::MismatchedPropertyType, $this->single($report->violations)->code);
    }

    #[TestDox('reports a dangling_language warning for a translatable property that follows a non-translatable property')]
    public function testDanglingLanguageIsReportedForTranslatablePropertyAfterNonTranslatableProperty(): void
    {
        $danglingLanguageId = Uuid::randomHex();
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withProperty('headline', 'Hallo')
            ->withProperty('text', [Defaults::LANGUAGE_SYSTEM => 'Hallo', $danglingLanguageId => 'Ciao'])
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()
                ->primitive('headline', 'string')
                ->primitive('text', 'string', translatable: true)
                ->build()],
            languageLoader: $this->languageLoader(Defaults::LANGUAGE_SYSTEM),
        )->analyze([$element], null)->report;

        $warning = $this->single(array_filter($report->violations, static fn (Violation $v): bool => $v->code === ViolationCode::DanglingLanguage));
        static::assertSame('el-1', $warning->elementId);
        static::assertSame('text', $warning->key);
        static::assertSame(
            \sprintf('Property "text" carries a translation for language "%s", which does not exist.', $danglingLanguageId),
            $warning->message,
        );
    }

    #[TestDox('reports a dangling_language warning for a translatable property that follows a translatable property holding a bare value')]
    public function testDanglingLanguageIsReportedForTranslatablePropertyAfterNonMapTranslatableProperty(): void
    {
        $danglingLanguageId = Uuid::randomHex();
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withProperty('subtitle', 'Hallo')
            ->withProperty('text', [Defaults::LANGUAGE_SYSTEM => 'Hallo', $danglingLanguageId => 'Ciao'])
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()
                ->primitive('subtitle', 'string', translatable: true)
                ->primitive('text', 'string', translatable: true)
                ->build()],
            languageLoader: $this->languageLoader(Defaults::LANGUAGE_SYSTEM),
        )->analyze([$element], null)->report;

        $warning = $this->single(array_filter($report->violations, static fn (Violation $v): bool => $v->code === ViolationCode::DanglingLanguage));
        static::assertSame('text', $warning->key);
        static::assertSame(
            \sprintf('Property "text" carries a translation for language "%s", which does not exist.', $danglingLanguageId),
            $warning->message,
        );
    }

    #[TestDox('reports one dangling_language warning per unknown language key on a single element')]
    public function testDanglingLanguageIsReportedForEveryUnknownKeyOnAnElement(): void
    {
        $firstDanglingLanguageId = Uuid::randomHex();
        $secondDanglingLanguageId = Uuid::randomHex();
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withProperty('text', [Defaults::LANGUAGE_SYSTEM => 'Hallo', $firstDanglingLanguageId => 'Ciao', $secondDanglingLanguageId => 'Hola'])
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('text', 'string', translatable: true)->build()],
            languageLoader: $this->languageLoader(Defaults::LANGUAGE_SYSTEM),
        )->analyze([$element], null)->report;

        $warnings = array_values(array_filter($report->violations, static fn (Violation $v): bool => $v->code === ViolationCode::DanglingLanguage));
        static::assertCount(2, $warnings);
        static::assertSame(
            \sprintf('Property "text" carries a translation for language "%s", which does not exist.', $firstDanglingLanguageId),
            $warnings[0]->message,
        );
        static::assertSame(
            \sprintf('Property "text" carries a translation for language "%s", which does not exist.', $secondDanglingLanguageId),
            $warnings[1]->message,
        );
    }

    #[TestDox('reports no violation for a property key the component does not declare')]
    public function testPropertyUnderAnUndeclaredKeyProducesNoViolation(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withProperty('text', [Uuid::randomHex() => 'Ciao'])
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()],
            languageLoader: $this->languageLoader(Defaults::LANGUAGE_SYSTEM),
        )->analyze([$element], null)->report;

        static::assertSame([], $report->violations);
    }

    #[TestDox('never reads the language set for a tree carrying no translatable property')]
    public function testLanguageSetIsNotReadWithoutTranslatableProperties(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withProperty('headline', 'Hallo')
            ->build();

        $languageLoader = $this->createMock(LanguageLoaderInterface::class);
        $languageLoader->expects($this->never())->method('loadLanguages');

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('headline', 'string')->build()],
            languageLoader: $languageLoader,
        )->analyze([$element], null)->report;

        static::assertTrue($report->isWellFormed());
    }

    #[TestDox('reads the language set once per analysis and judges every element against that one set')]
    public function testLanguageSetIsReadOncePerAnalysis(): void
    {
        $danglingLanguageId = Uuid::randomHex();
        $first = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withProperty('text', [Defaults::LANGUAGE_SYSTEM => 'Hallo'])
            ->build();
        // The dangling key sits on the SECOND element, so the assertion fails if the memoized set is
        // not consulted past the first one.
        $second = StoredElementBuilder::create('Sw:Block', 'el-2')
            ->withProperty('text', [Defaults::LANGUAGE_SYSTEM => 'Ciao', $danglingLanguageId => 'Hola'])
            ->build();

        $languageLoader = $this->createMock(LanguageLoaderInterface::class);
        $languageLoader->expects($this->once())->method('loadLanguages')->willReturn($this->languageData(Defaults::LANGUAGE_SYSTEM));

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('text', 'string', translatable: true)->build()],
            languageLoader: $languageLoader,
        )->analyze([$first, $second], null)->report;

        static::assertCount(1, $report->violations);
        static::assertSame(ViolationCode::DanglingLanguage, $report->violations[0]->code);
        static::assertSame('el-2', $report->violations[0]->elementId);
        static::assertSame('text', $report->violations[0]->key);
    }

    #[TestDox('re-reads the language set on the next analysis, so a freshly created language stops reporting as dangling')]
    public function testLanguageSetIsReReadPerAnalysis(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withProperty('text', [Defaults::LANGUAGE_SYSTEM => 'Hallo'])
            ->build();

        $languageLoader = static::createStub(LanguageLoaderInterface::class);
        $languageLoader->method('loadLanguages')
            ->willReturnOnConsecutiveCalls([], $this->languageData(Defaults::LANGUAGE_SYSTEM));

        $diagnostics = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('text', 'string', translatable: true)->build()],
            languageLoader: $languageLoader,
        );

        $before = $diagnostics->analyze([$element], null)->report;
        $after = $diagnostics->analyze([$element], null)->report;

        static::assertCount(1, $before->violations);
        static::assertSame(ViolationCode::DanglingLanguage, $before->violations[0]->code);
        static::assertSame([], $after->violations);
    }

    #[TestDox('treats a required primitive carrying an authored value and no default as resolvable')]
    public function testRequiredPrimitiveWithAuthoredValueResolves(): void
    {
        $tree = [StoredElementBuilder::create('Sw:Block', 'el-1')->withProperty('headline', 'Authored headline')->build()];

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('headline', 'string', required: true)->build()])
            ->analyze($tree, [])->report;

        static::assertSame([], $report->bindingErrors());
    }

    #[DataProvider('acceptsFilledInputValueProvider')]
    #[TestDox('emits no unfilled_required_input, and stays resolvable, when the stored-wired input property carries a value')]
    public function testStoredRequiredReferenceWithFilledInputIsResolvable(string $storedValue): void
    {
        $element = $this->mediaLoaderWiredElement(['productId' => $storedValue]);

        $report = $this->analyzeMediaLoaderWiring($element);

        static::assertTrue($report->isResolvable());
        static::assertSame([], $report->bindingErrors());
    }

    #[TestDox('reports a colliding element with descendants exactly once, naming the element that declares the collision')]
    public function testProviderDeliveryCollisionOnAnElementWithDescendantsIsReportedOnce(): void
    {
        // Descendant axis: the collision sits on an element with three descendants. analyze() calls
        // resolve() once per element and resolve() re-validates the whole ancestor path from scratch, so
        // the same collision surfaces four times — once for the owner, once per descendant. The count is
        // the discriminating assertion: a presence assertion holds with all four entries present, three of
        // them naming a descendant that declares nothing.
        $grandchild = StoredElementBuilder::create('Sw:Block', 'el-grandchild')->build();
        $child = StoredElementBuilder::create('Sw:Block', 'el-child')->withSlot('content', [$grandchild])->build();
        $sibling = StoredElementBuilder::create('Sw:Block', 'el-sibling')->build();
        $owner = StoredElementBuilder::create('Sw:Block', 'el-owner')
            ->withProvider('product', BroadcastDistributionConfig::aliased('item'))
            ->withProvider('category', BroadcastDistributionConfig::aliased('item'))
            ->withSlot('content', [$child, $sibling])
            ->build();

        // The intrinsic ERROR subset: the owner's two providers are consumed by nobody, so the full list
        // also carries two orphaned_provider warnings that say nothing about the collision.
        $violations = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()])
            ->analyze([$owner], null)->report->intrinsicErrors();

        static::assertCount(1, $violations);
        static::assertSame('el-owner', $violations[0]->elementId);
        static::assertSame([], array_values(array_intersect(
            array_map(static fn (Violation $violation): string => $violation->elementId, $violations),
            ['el-child', 'el-grandchild', 'el-sibling'],
        )));
    }

    #[TestDox('produces an unresolved_required binding error for a required primitive whose key is absent from the stored property map')]
    public function testRequiredPrimitiveWithAbsentKeyIsUnresolved(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')->build();

        // Pins the fixture's state: an absent key, which the storage model reports as a null property.
        static::assertNull($element->property('headline'));

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('headline', 'string', required: true)->build()])
            ->analyze([$element], [])->report;

        static::assertSame(ViolationCode::UnresolvedRequired, $this->onlyBindingError($report->bindingErrors())->code);
    }

    #[TestDox('reports a required primitive carrying a type default but no authored value as unresolved_required')]
    public function testRequiredPrimitiveWithDefaultButNoValueIsUnresolved(): void
    {
        $tree = [new StoredElement('el-1', 'Sw:Block')];

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('headline', 'string', required: true, default: 'Default headline')->build()])
            ->analyze($tree, [])->report;

        static::assertSame(ViolationCode::UnresolvedRequired, $this->onlyBindingError($report->bindingErrors())->code);
    }

    #[TestDox('emits one unfilled_required_input keyed on the input property when the wired input key is absent from the stored property map')]
    public function testStoredRequiredReferenceWithAbsentInputKeyGates(): void
    {
        $element = $this->mediaLoaderWiredElement([]);

        $report = $this->analyzeMediaLoaderWiring($element);

        // Pins the fixture's state: an absent key, which the storage model reports as a null property.
        static::assertNull($element->property('productId'));
        static::assertFalse($report->isResolvable());
        $error = $this->onlyBindingError($report->bindingErrors());
        static::assertSame(ViolationCode::UnfilledRequiredInput, $error->code);
        static::assertSame('productId', $error->key);
        static::assertSame('Required property "product" is wired from "productId", which has no value.', $error->message);
    }

    #[TestDox('produces an unresolved_required binding error for a required translatable property whose key is absent from the stored property map')]
    public function testRequiredTranslatableWithAbsentKeyIsUnresolved(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')->build();

        // Pins the fixture's state: an absent key, which the storage model reports as a null property.
        static::assertNull($element->property('text'));

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('text', 'string', required: true, translatable: true)->build()],
            languageLoader: $this->languageLoader(Defaults::LANGUAGE_SYSTEM),
        )->analyze([$element], [])->report;

        $error = $this->onlyBindingError($report->bindingErrors());
        static::assertSame(ViolationCode::UnresolvedRequired, $error->code);
        static::assertSame('text', $error->key);
    }

    #[DataProvider('acceptsAnchorTranslationProvider')]
    #[TestDox('treats a required translatable property whose anchor entry matches the declared primitive as resolvable: $_dataName')]
    public function testRequiredTranslatableWithAnchorEntryResolves(string $declaredType, string|int|bool $anchorTranslation): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withProperty('text', [Defaults::LANGUAGE_SYSTEM => $anchorTranslation])
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('text', $declaredType, required: true, translatable: true)->build()],
            languageLoader: $this->languageLoader(Defaults::LANGUAGE_SYSTEM),
        )->analyze([$element], [])->report;

        static::assertSame([], $report->bindingErrors());
    }

    #[DataProvider('rejectsWrongPrimitiveAnchorProvider')]
    #[TestDox('produces an unresolved_required binding error for a required translatable property whose anchor entry is $_dataName')]
    public function testRequiredTranslatableWithWrongPrimitiveAnchorEntryIsUnresolved(string $declaredType, string|int|bool $anchorTranslation): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withProperty('text', [Defaults::LANGUAGE_SYSTEM => $anchorTranslation])
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('text', $declaredType, required: true, translatable: true)->build()],
            languageLoader: $this->languageLoader(Defaults::LANGUAGE_SYSTEM),
        )->analyze([$element], [])->report;

        static::assertSame(ViolationCode::UnresolvedRequired, $this->onlyBindingError($report->bindingErrors())->code);
    }

    #[TestDox('produces an unresolved_required binding error for a required translatable property whose language map carries no anchor entry')]
    public function testRequiredTranslatableWithAbsentAnchorEntryIsUnresolved(): void
    {
        $otherLanguageId = Uuid::randomHex();
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withProperty('text', [$otherLanguageId => 'Ciao'])
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('text', 'string', required: true, translatable: true)->build()],
            languageLoader: $this->languageLoader(Defaults::LANGUAGE_SYSTEM, $otherLanguageId),
        )->analyze([$element], [])->report;

        // Pins the state this case turns on: a present, non-empty map whose anchor key is ABSENT — the state a
        // present-and-not-null satisfaction test would credit as resolved.
        $stored = $element->property('text');
        static::assertNotNull($stored);
        static::assertArrayNotHasKey(Defaults::LANGUAGE_SYSTEM, $stored->asMap());
        static::assertSame(ViolationCode::UnresolvedRequired, $this->onlyBindingError($report->bindingErrors())->code);
    }

    #[TestDox('emits one unfilled_required_input when the stored-wired translatable input property carries no anchor entry')]
    public function testStoredRequiredReferenceWithAnchorlessTranslatableInputGates(): void
    {
        $otherLanguageId = Uuid::randomHex();
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withDataRequirement('product', 'media_loader', static::createStub(AbstractContentDataLoaderConfig::class))
            ->withProperty('productId', [$otherLanguageId => 'a-product-id'])
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()
                ->reference('product', SalesChannelProductEntity::class, required: true)
                ->primitive('productId', 'string', translatable: true)
                ->build()],
            $this->loaderConfigMap('media_loader', new LoaderConfigSpecification([
                new ConfigKeySpecification('property', ConfigKeyKind::PropertyReference, 'string', required: true),
            ])),
            $this->encodingSerializers(['property' => 'productId']),
            $this->storedLoaderProvider(SalesChannelProductEntity::class),
            languageLoader: $this->languageLoader(Defaults::LANGUAGE_SYSTEM, $otherLanguageId),
        )->analyze([$element], [])->report;

        $error = $this->onlyBindingError($report->bindingErrors());
        static::assertSame(ViolationCode::UnfilledRequiredInput, $error->code);
        static::assertSame('productId', $error->key);
        static::assertSame('Required property "product" is wired from "productId", which has no value.', $error->message);
    }

    /**
     * @param array<string, int|bool>|int $storedValue
     */
    #[DataProvider('rejectsInputOutsideReferencedTypeProvider')]
    #[TestDox('emits one unfilled_required_input keyed on the input property when the stored-wired input holds a value its string config key never hands the loader: $_dataName')]
    public function testStoredRequiredReferenceWithInputOutsideReferencedTypeGates(string $inputType, bool $translatable, array|int $storedValue): void
    {
        $element = $this->mediaLoaderWiredElement(['productId' => $storedValue]);

        $report = $this->analyzeMediaLoaderWiring($element, $inputType, $translatable);

        // Pins the state this case turns on: the stored value conforms to its declaration, so the stored-value
        // rule alone credits it as filled, while the loader is handed null for it.
        static::assertSame([], $report->intrinsicErrors());
        $error = $this->onlyBindingError($report->bindingErrors());
        static::assertSame(ViolationCode::UnfilledRequiredInput, $error->code);
        static::assertSame('productId', $error->key);
    }

    #[TestDox('emits no unfilled_required_input when the stored-wired translatable string input carries a string anchor entry')]
    public function testStoredRequiredReferenceWithTranslatableStringAnchorInputIsResolvable(): void
    {
        $element = $this->mediaLoaderWiredElement(['productId' => [Defaults::LANGUAGE_SYSTEM => 'a-product-id']]);

        $report = $this->analyzeMediaLoaderWiring($element, 'string', true);

        static::assertTrue($report->isResolvable());
        static::assertSame([], $report->bindingErrors());
    }

    #[TestDox('reports no style violation for an option the registry knows')]
    public function testRegisteredStyleOptionProducesNoViolation(): void
    {
        $tree = [new StoredElement('el-1', 'Sw:Block', style: new ElementStyle(['align-self' => ['xs' => 'center']]))];

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()],
            styleOptionRegistry: $this->styleOptionRegistry(['align-self']),
        )->analyze($tree, null)->report;

        static::assertTrue($report->isWellFormed());
        static::assertSame([], $report->intrinsicErrors());
    }

    #[TestDox('emits no unfilled_required_input for an optional reference that stored wiring resolves, even when its input property is empty')]
    public function testOptionalStoredReferenceDoesNotGateOnUnfilledInput(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withDataRequirement('product', 'media_loader', static::createStub(AbstractContentDataLoaderConfig::class))
            ->build();

        $analysis = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()
                ->reference('product', SalesChannelProductEntity::class, required: false)
                ->primitive('productId', 'string')
                ->build()],
            $this->loaderConfigMap('media_loader', new LoaderConfigSpecification([
                new ConfigKeySpecification('property', ConfigKeyKind::PropertyReference, 'string', required: true),
            ])),
            $this->encodingSerializers(['property' => 'productId']),
            $this->storedLoaderProvider(SalesChannelProductEntity::class),
        )->analyze([$element], []);

        // The Stored pick is the state the required/optional guard is being isolated from: without it, an
        // unresolved optional reference exits at the next guard and still reports no binding error.
        static::assertSame([], $analysis->report->bindingErrors());
        static::assertNotNull($analysis->resolutions['el-1'][0]->resolved);
        static::assertSame(CandidateOrigin::Stored, $analysis->resolutions['el-1'][0]->resolved->origin);
    }

    #[TestDox('does not gate a required reference whose loader declares an optional propertyReference key, mirroring the navigation shape')]
    public function testOptionalPropertyReferenceKeyNeverGates(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withDataRequirement('tree', 'navigation_loader', static::createStub(AbstractContentDataLoaderConfig::class))
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()
                ->reference('tree', SalesChannelProductEntity::class, required: true)
                ->primitive('activeProperty', 'string')
                ->build()],
            $this->loaderConfigMap('navigation_loader', new LoaderConfigSpecification([
                new ConfigKeySpecification('activeProperty', ConfigKeyKind::PropertyReference, 'string', required: false, hasDefault: true),
            ])),
            $this->encodingSerializers(['activeProperty' => 'activeProperty']),
            $this->storedLoaderProvider(SalesChannelProductEntity::class),
        )->analyze([$element], [])->report;

        static::assertSame([], $report->bindingErrors());
    }

    #[TestDox('emits no unfilled_required_input when a required propertyReference config value is not a string')]
    public function testNonStringConfiguredPropertyReferenceDoesNotGate(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withDataRequirement('product', 'media_loader', static::createStub(AbstractContentDataLoaderConfig::class))
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()
                ->reference('product', SalesChannelProductEntity::class, required: true)
                ->primitive('productId', 'string')
                ->build()],
            $this->loaderConfigMap('media_loader', new LoaderConfigSpecification([
                new ConfigKeySpecification('property', ConfigKeyKind::PropertyReference, 'string', required: true),
            ])),
            $this->encodingSerializers(['property' => ['not', 'a', 'string']]),
            $this->storedLoaderProvider(SalesChannelProductEntity::class),
        )->analyze([$element], [])->report;

        static::assertSame([], $report->bindingErrors());
    }

    #[TestDox('keys the violation on the reference property and names the configured key when the wired property is not declared on the type')]
    public function testUnfilledInputKeysOnReferenceWhenConfiguredPropertyUndeclared(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withDataRequirement('product', 'media_loader', static::createStub(AbstractContentDataLoaderConfig::class))
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()
                ->reference('product', SalesChannelProductEntity::class, required: true)
                ->build()],
            $this->loaderConfigMap('media_loader', new LoaderConfigSpecification([
                new ConfigKeySpecification('property', ConfigKeyKind::PropertyReference, 'string', required: true),
            ])),
            $this->encodingSerializers(['property' => 'ghostProperty']),
            $this->storedLoaderProvider(SalesChannelProductEntity::class),
        )->analyze([$element], [])->report;

        $error = $this->onlyBindingError($report->bindingErrors());
        static::assertSame(ViolationCode::UnfilledRequiredInput, $error->code);
        static::assertSame('product', $error->key);
        static::assertSame('Required property "product" is wired from "ghostProperty", which has no value.', $error->message);
    }

    #[TestDox('emits no unfilled_required_input when the wired property is not declared on the type but holds a stored value')]
    public function testStoredValueUnderUndeclaredWiredPropertySatisfiesInput(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withDataRequirement('product', 'media_loader', static::createStub(AbstractContentDataLoaderConfig::class))
            ->withProperty('ghostProperty', 'a-product-id')
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()
                ->reference('product', SalesChannelProductEntity::class, required: true)
                ->build()],
            $this->loaderConfigMap('media_loader', new LoaderConfigSpecification([
                new ConfigKeySpecification('property', ConfigKeyKind::PropertyReference, 'string', required: true),
            ])),
            $this->encodingSerializers(['property' => 'ghostProperty']),
            $this->storedLoaderProvider(SalesChannelProductEntity::class),
        )->analyze([$element], [])->report;

        static::assertTrue($report->isResolvable());
        static::assertSame([], $report->bindingErrors());
    }

    #[TestDox('reports a style option the registry does not know as an intrinsic error keyed on the option name')]
    public function testUnknownStyleOptionIsIntrinsicError(): void
    {
        $tree = [new StoredElement('el-1', 'Sw:Block', style: new ElementStyle(['gone-option' => ['xs' => 'x']]))];

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()],
            styleOptionRegistry: $this->styleOptionRegistry(['align-self']),
        )->analyze($tree, null)->report;

        $violation = $this->onlyIntrinsicError($report->intrinsicErrors());

        static::assertFalse($report->isWellFormed());
        static::assertSame(ViolationCode::UnknownStyleOption, $violation->code);
        static::assertSame('gone-option', $violation->key);
        static::assertSame('el-1', $violation->elementId);
    }

    #[TestDox('reports no property-type violation for a stored null under a declared primitive, leaving that to the required-input rule')]
    public function testStoredNullUnderAPrimitiveProducesNoPropertyTypeViolation(): void
    {
        $tree = [StoredElementBuilder::create('Sw:Block', 'el-1')->withProperty('count', null)->build()];

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('count', 'integer')->build()])
            ->analyze($tree, null)->report;

        static::assertTrue($report->isWellFormed());
        static::assertSame([], $report->intrinsicErrors());
    }

    #[TestDox('produces an unresolved_required binding error for a required primitive authored as an explicit null, which is a present stored value')]
    public function testRequiredPrimitiveAuthoredAsNullIsUnresolved(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')->withProperty('headline', null)->build();

        // Pins the state this case turns on: the key is PRESENT and its stored value's variant is null, which is
        // the state a single-term `property($key) === null` satisfaction test would silently credit as resolved.
        $stored = $element->property('headline');

        $report = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('headline', 'string', required: true)->build()])
            ->analyze([$element], [])->report;

        static::assertNotNull($stored);
        static::assertTrue($stored->isNull());
        static::assertSame(ViolationCode::UnresolvedRequired, $this->onlyBindingError($report->bindingErrors())->code);
    }

    #[TestDox('emits one unfilled_required_input keyed on the input property when the wired input is authored as an explicit null, which is a present stored value')]
    public function testStoredRequiredReferenceWithAuthoredNullInputGates(): void
    {
        $element = $this->mediaLoaderWiredElement(['productId' => null]);
        $stored = $element->property('productId');

        $report = $this->analyzeMediaLoaderWiring($element);

        // Pins the state this case turns on: the key is PRESENT and its stored value's variant is null, which is
        // the state a single-term `property($key) !== null` early return would silently credit as filled.
        static::assertNotNull($stored);
        static::assertTrue($stored->isNull());
        static::assertFalse($report->isResolvable());
        $error = $this->onlyBindingError($report->bindingErrors());
        static::assertSame(ViolationCode::UnfilledRequiredInput, $error->code);
        static::assertSame('productId', $error->key);
        static::assertSame('Required property "product" is wired from "productId", which has no value.', $error->message);
    }

    #[TestDox('produces an unresolved_required binding error for a required translatable property whose anchor entry holds the null variant')]
    public function testRequiredTranslatableWithNullAnchorEntryIsUnresolved(): void
    {
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withProperty('text', [Defaults::LANGUAGE_SYSTEM => null])
            ->build();

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->primitive('text', 'string', required: true, translatable: true)->build()],
            languageLoader: $this->languageLoader(Defaults::LANGUAGE_SYSTEM),
        )->analyze([$element], [])->report;

        // Pins the state this case turns on, and separates it from the absent-anchor case below: the anchor key
        // is PRESENT and its stored value's variant is null.
        $stored = $element->property('text');
        static::assertNotNull($stored);
        static::assertTrue($stored->asMap()[Defaults::LANGUAGE_SYSTEM]->isNull());
        static::assertSame(ViolationCode::UnresolvedRequired, $this->onlyBindingError($report->bindingErrors())->code);
    }

    #[TestDox('reports an undecodable applied config on a declared reference as invalid_config, never mismatched_reference_type')]
    public function testUndecodableConfigOnDeclaredReferenceIsInvalidConfigNotMismatch(): void
    {
        // The reference property is declared, so the mismatch check would run if the config resolved. It does
        // not: resolveType throws a client-defect, so the single intrinsic error must be InvalidConfig and
        // never MismatchedReferenceType.
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withDataRequirement('product', 'entity', static::createStub(AbstractContentDataLoaderConfig::class))
            ->build();

        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('resolveProducedType')->willThrowException(ContentSystemException::unknownLoaderEntity('prodct'));

        $report = $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->reference('product', SalesChannelProductEntity::class, required: true)->build()],
            loaderProvider: $this->loaderProvider($loader),
        )->analyze([$element], [])->report;

        static::assertFalse($report->isWellFormed());
        static::assertSame(ViolationCode::InvalidConfig, $this->onlyIntrinsicError($report->intrinsicErrors())->code);
    }

    #[TestDox('does not throw on colliding child-facing provider keys; reports them as invalid_config and gives the element no resolutions')]
    public function testProviderDeliveryCollisionIsEmbeddedAsInvalidConfig(): void
    {
        // Collision axis: distinct provider map keys whose broadcast configs both rename the matched child
        // key to 'item'. The context walk throws providerDeliveryCollision; analyze() must embed it as an
        // invalid_config violation (the write gate's verdict) instead of propagating the raw exception, and
        // the colliding element resolves nothing.
        $element = StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withProvider('product', BroadcastDistributionConfig::aliased('item'))
            ->withProvider('category', BroadcastDistributionConfig::aliased('item'))
            ->build();

        $analysis = $this->diagnostics(['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build()])
            ->analyze([$element], null);

        static::assertFalse($analysis->report->isWellFormed());
        $error = $this->onlyIntrinsicError($analysis->report->intrinsicErrors());
        static::assertSame(ViolationCode::InvalidConfig, $error->code);
        static::assertSame('el-1', $error->elementId);
        static::assertSame(
            'Child-facing key "item" is used by both "product" and "category". Each child-facing key must be unique within an element.',
            $error->message,
        );
        static::assertArrayNotHasKey('el-1', $analysis->resolutions);
    }

    #[TestDox('emits one unfilled_required_input when the stored-wired translatable integer input carries a string anchor entry its declaration rejects, though the string key would admit it')]
    public function testStoredRequiredReferenceWithDeclarationRejectedAnchorInputGates(): void
    {
        $element = $this->mediaLoaderWiredElement(['productId' => [Defaults::LANGUAGE_SYSTEM => 'a-product-id']]);

        $report = $this->analyzeMediaLoaderWiring($element, 'integer', true);

        // Pins the state this case turns on: the anchor entry is a string, which the string key admits, while
        // the integer declaration rejects it (an intrinsic error), so only the stored-value rule leaves it unfilled.
        static::assertSame(ViolationCode::MismatchedPropertyType, $this->onlyIntrinsicError($report->intrinsicErrors())->code);
        $error = $this->onlyBindingError($report->bindingErrors());
        static::assertSame(ViolationCode::UnfilledRequiredInput, $error->code);
        static::assertSame('productId', $error->key);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptsFilledInputValueProvider(): iterable
    {
        yield 'non-empty stored value' => ['a-product-id'];
        yield 'empty string counts as filled (null is the sole empty sentinel)' => [''];
    }

    #[DataProvider('requiredReferenceMappingSources')]
    public function testRequiredMappedReferenceReportsMappingIntentAndRetainsAdmissionErrors(MappingSourceReference $source, bool $offered): void
    {
        $element = StoredElementBuilder::create('Sw:MappedReference', 'el-1')
            ->withConsumer('product', ContextType::Single, scope: ConsumerScope::Root, source: $source)
            ->build();
        $specification = ContentSystemElementTypeSpecificationBuilder::create('Sw:MappedReference')
            ->reference('product', SalesChannelProductEntity::class, required: true, mappable: true)
            ->build();
        $candidate = new MappingCandidate($source->displayName(), 'Product', '', 'basic', SalesChannelProductEntity::class, source: $source);
        $analysis = $this->diagnostics(
            ['Sw:MappedReference' => $specification],
            candidates: $offered ? [$source->displayName() => $candidate] : [],
        )->analyze([$element], [], 'product');

        $resolved = $analysis->resolutions['el-1'][0]->resolved;
        static::assertNotNull($resolved);
        static::assertSame(CandidateOrigin::Root, $resolved->origin);
        static::assertSame($source->displayName(), $resolved->contextKey);
        static::assertSame($offered ? [] : [ViolationCode::InvalidMapping], array_column($analysis->report->bindingErrors(), 'code'));
    }

    /**
     * @return iterable<string, array{MappingSourceReference, bool}>
     */
    public static function requiredReferenceMappingSources(): iterable
    {
        $root = MappingSourceReference::root('product');
        $plugin = new MappingSourceReference('AcmePlugin', 'selection', path: 'item');
        yield 'admitted root mapping' => [$root, true];
        yield 'admitted plugin mapping' => [$plugin, true];
        yield 'unavailable root mapping remains invalid' => [$root, false];
        yield 'unavailable plugin mapping remains invalid' => [$plugin, false];
    }

    public function testRequiredMappedPrimitiveStillNeedsAuthoredValue(): void
    {
        $source = MappingSourceReference::root('product', 'name');
        $element = StoredElementBuilder::create('Sw:MappedPrimitive', 'el-1')
            ->withConsumer('text', ContextType::Single, scope: ConsumerScope::Root, source: $source)
            ->build();
        $specification = ContentSystemElementTypeSpecificationBuilder::create('Sw:MappedPrimitive')
            ->primitive('text', 'string', required: true, mappable: true)
            ->build();
        $candidate = new MappingCandidate($source->displayName(), 'Name', '', 'basic', 'string', source: $source);

        $analysis = $this->diagnostics(
            ['Sw:MappedPrimitive' => $specification],
            candidates: [$source->displayName() => $candidate],
        )->analyze([$element], [], 'product');

        $resolved = $analysis->resolutions['el-1'][0]->resolved;
        static::assertNotNull($resolved);
        static::assertSame(CandidateOrigin::Root, $resolved->origin);
        static::assertSame([ViolationCode::UnresolvedRequired], array_column($analysis->report->bindingErrors(), 'code'));
    }

    /**
     * Editor diagnostics reports an inadmissible mapping before an author attempts to save it.
     */
    #[TestDox('reports an inadmissible mapping as a binding error when handed a root source')]
    public function testMappingViolationIsReportedForABoundRootSource(): void
    {
        $report = $this->diagnoseMapping('category.name', rootSource: 'category')->report;

        static::assertCount(1, $report->bindingErrors());
        static::assertSame(ViolationCode::InvalidMapping, $report->bindingErrors()[0]->code);
        static::assertSame('el-1', $report->bindingErrors()[0]->elementId);
        // Keyed on the property rather than on the mapped path, so the entry names the control the author
        // acted on and the Administration can mark it.
        static::assertSame('text', $report->bindingErrors()[0]->key);
    }

    #[TestDox('reports an uncatalogued inline mapping token as a binding error')]
    public function testUncataloguedInlineMappingIsReported(): void
    {
        $element = StoredElementBuilder::create('Sw:Content:Text', 'el-1')
            ->withProperties(['text' => 'Buy {{map:product.secret}}'])
            ->build();

        $report = $this->diagnostics([
            'Sw:Content:Text' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Content:Text')
                ->primitive('text', 'string', inlineMappable: true)
                ->build(),
        ])->analyze([$element], [], 'product')->report;

        static::assertCount(1, $report->bindingErrors());
        static::assertSame(ViolationCode::InvalidMapping, $report->bindingErrors()[0]->code);
        static::assertSame('el-1', $report->bindingErrors()[0]->elementId);
        static::assertSame('text', $report->bindingErrors()[0]->key);
        // A bare string has no language, so its message names none.
        static::assertSame(
            ContentSystemException::unknownInlineMappingPath('product.secret', 'product')->getMessage(),
            $report->bindingErrors()[0]->message,
        );
    }

    #[TestDox('reports an uncatalogued inline mapping token in a non-system language entry once, on the property key')]
    public function testUncataloguedInlineMappingInALanguageEntryIsReported(): void
    {
        $element = StoredElementBuilder::create('Sw:Content:Text', 'el-1')
            ->withProperties(['text' => [
                Defaults::LANGUAGE_SYSTEM => 'Buy {{map:product.name}}',
                'language-german' => 'Kauf {{map:product.secret}}',
            ]])
            ->build();
        $candidate = new MappingCandidate('product.name', 'Name', '', 'basic', 'string');

        $report = $this->diagnostics(
            [
                'Sw:Content:Text' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Content:Text')
                    ->primitive('text', 'string', translatable: true, inlineMappable: true)
                    ->build(),
            ],
            candidates: [$candidate->path => $candidate],
        )->analyze([$element], [], 'product')->report;

        static::assertCount(1, $report->bindingErrors());
        static::assertSame(ViolationCode::InvalidMapping, $report->bindingErrors()[0]->code);
        static::assertSame('el-1', $report->bindingErrors()[0]->elementId);
        static::assertSame('text', $report->bindingErrors()[0]->key);
        static::assertSame(
            ContentSystemException::unknownInlineMappingPath('product.secret', 'product')->getMessage()
                . ' Found in the entry for language "language-german".',
            $report->bindingErrors()[0]->message,
        );
    }

    public function testAdmitsACataloguedStringifiableInlineMapping(): void
    {
        $element = StoredElementBuilder::create('Sw:Content:Text', 'el-1')
            ->withProperty('text', 'Buy {{map:product.name}}')
            ->build();
        $specification = ContentSystemElementTypeSpecificationBuilder::create('Sw:Content:Text')
            ->primitive('text', 'string', inlineMappable: true)
            ->build();
        $candidate = new MappingCandidate('product.name', 'Name', '', 'basic', 'string');

        $report = $this->diagnostics(
            ['Sw:Content:Text' => $specification],
            candidates: [$candidate->path => $candidate],
        )->analyze([$element], [], 'product')->report;

        static::assertSame([], $report->bindingErrors());
        static::assertTrue($report->isResolvable());
    }

    #[TestDox('admits a mapping the catalogue offers for the bound root source')]
    public function testCataloguedMappingIsAdmitted(): void
    {
        $catalogued = [
            'category.name' => new MappingCandidate(
                path: 'category.name',
                label: 'a label',
                description: 'a description',
                group: 'basic',
                valueType: 'string',
            ),
        ];

        $report = $this->diagnoseMapping('category.name', rootSource: 'category', candidates: $catalogued)->report;

        static::assertSame([], $report->bindingErrors());
    }

    /**
     * The one reason the source is a separate argument rather than something the analysis derives: a mapping
     * is admissible only against a particular catalogue, and a caller without a source id — the write gate's
     * well-formedness pass, `DraftLayoutChecker` — has nothing to judge it against and must not guess.
     */
    #[TestDox('leaves a whole-field mapping unjudged when no root source is given')]
    public function testWholeFieldMappingIsUnjudgedWithoutARootSource(): void
    {
        $report = $this->diagnoseMapping('category.name', rootSource: null)->report;

        static::assertSame([], $report->bindingErrors());
        static::assertTrue($report->isWellFormed());
    }

    #[TestDox('reports an inline mapping token when no root source is bound')]
    public function testInlineMappingRequiresRootSource(): void
    {
        $element = StoredElementBuilder::create('Sw:Content:Text', 'el-1')
            ->withProperties(['text' => 'Buy {{map:product.name}}'])
            ->build();

        $report = $this->diagnostics([
            'Sw:Content:Text' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Content:Text')
                ->primitive('text', 'string', inlineMappable: true)
                ->build(),
        ])->analyze([$element], null)->report;

        static::assertCount(1, $report->bindingErrors());
        static::assertSame(ViolationCode::InvalidMapping, $report->bindingErrors()[0]->code);
        static::assertSame('text', $report->bindingErrors()[0]->key);
        static::assertStringContainsString('requires a layout with a bound root source', $report->bindingErrors()[0]->message);
        static::assertTrue($report->isWellFormed());
    }

    #[TestDox('does not report a missing root source when a bound source provides no context values')]
    public function testInlineMappingDoesNotRequireRootSourceWhenBoundContextIsEmpty(): void
    {
        $element = StoredElementBuilder::create('Sw:Content:Text', 'el-1')
            ->withProperties(['text' => 'Buy {{map:product.name}}'])
            ->build();

        $report = $this->diagnostics([
            'Sw:Content:Text' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Content:Text')
                ->primitive('text', 'string', inlineMappable: true)
                ->build(),
        ])->analyze([$element], [])->report;

        static::assertSame([], $report->bindingErrors());
        static::assertTrue($report->isWellFormed());
    }

    /**
     * @return iterable<string, array{string, bool, array<string, int|bool>|int}>
     */
    public static function rejectsInputOutsideReferencedTypeProvider(): iterable
    {
        yield 'an untranslated integer' => ['integer', false, 42];
        yield 'a translatable integer anchor entry' => ['integer', true, [Defaults::LANGUAGE_SYSTEM => 42]];
        yield 'a translatable boolean anchor entry' => ['boolean', true, [Defaults::LANGUAGE_SYSTEM => true]];
    }

    /**
     * The satisfaction test is a type test, never truthiness: each empty-looking entry of its primitive satisfies.
     *
     * @return iterable<string, array{string, string|int|bool}>
     */
    public static function acceptsAnchorTranslationProvider(): iterable
    {
        yield 'a non-empty anchor translation' => ['string', 'Hallo'];
        yield 'an empty anchor translation (null is the sole empty sentinel)' => ['string', ''];
        yield 'a false anchor entry on a translatable boolean' => ['boolean', false];
        yield 'a zero anchor entry on a translatable integer' => ['integer', 0];
    }

    /**
     * @return iterable<string, array{string|list<string>}>
     */
    public static function nonReferenceDeclarationProvider(): iterable
    {
        yield 'a primitive' => ['string'];
        yield 'a bare object' => ['object'];
        yield 'an array' => ['array'];
        yield 'a union carrying object' => [['integer', 'object']];
    }

    /**
     * @return iterable<string, array{string, string|int|bool}>
     */
    public static function rejectsWrongPrimitiveAnchorProvider(): iterable
    {
        // A string anchor entry on a non-string declaration: a string-only satisfaction test credits it.
        yield 'a string on a translatable integer' => ['integer', '0'];
        yield 'an integer on a translatable string' => ['string', 0];
    }

    /**
     * @return iterable<string, array{array<string, mixed>|string|null, string}>
     */
    public static function rejectsTranslatableShapeProvider(): iterable
    {
        // The full reject-row set for the translatable shape is pinned at
        // {@see PropertyTypeTest}; this keeps the row a surviving private match table would judge with a different
        // message, to prove the call to PropertyType::admits() is wired, and the row a null short-circuit ahead of
        // that call would hide.
        yield 'a bare string' => ['Hallo', 'string'];
        yield 'a present null' => [null, 'null'];
    }

    /**
     * @param array<string, MappingCandidate> $candidates defaults to an empty catalogue, so the path below is uncatalogued
     */
    private function diagnoseMapping(string $path, ?string $rootSource, array $candidates = []): LayoutAnalysis
    {
        $element = StoredElementBuilder::create('Sw:Content:Text', 'el-1')
            ->withConsumer('text', ContextType::Single, scope: ConsumerScope::Root, source: MappingSourceReference::fromRootPath($path))
            ->build();

        return $this->diagnostics(
            ['Sw:Content:Text' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Content:Text')
                ->primitive('text', 'string', mappable: true)
                ->build()],
            candidates: $candidates,
        )->analyze([$element], [], $rootSource);
    }

    /**
     * The shape the root-source registry mints: marked root-ambient and carrying no provider element id.
     *
     * @return list<ProvidedContext>
     */
    private function rootAmbientProductContext(): array
    {
        return [new ProvidedContext(
            contextKey: 'product',
            fqcn: SalesChannelProductEntity::class,
            contextType: ContextType::Single,
            providerElementId: null,
            distribution: DistributionStrategy::Broadcast,
            root: true,
        )];
    }

    /**
     * An element whose required `product` reference is wired to the media loader, whose one required
     * propertyReference config key targets `productId`.
     *
     * @param array<string, mixed> $properties
     */
    private function mediaLoaderWiredElement(array $properties): StoredElement
    {
        return StoredElementBuilder::create('Sw:Block', 'el-1')
            ->withDataRequirement('product', 'media_loader', static::createStub(AbstractContentDataLoaderConfig::class))
            ->withProperties($properties)
            ->build();
    }

    /**
     * Analyzes an element from {@see mediaLoaderWiredElement()} against a type declaring `productId` as the given
     * primitive. The installation knows the anchor language, so a translatable input carries no dangling entry.
     */
    private function analyzeMediaLoaderWiring(StoredElement $element, string $inputType = 'string', bool $translatable = false): DiagnosticsReport
    {
        return $this->diagnostics(
            ['Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()
                ->reference('product', SalesChannelProductEntity::class, required: true)
                ->primitive('productId', $inputType, translatable: $translatable)
                ->build()],
            $this->loaderConfigMap('media_loader', new LoaderConfigSpecification([
                new ConfigKeySpecification('property', ConfigKeyKind::PropertyReference, 'string', required: true),
            ])),
            $this->encodingSerializers(['property' => 'productId']),
            $this->storedLoaderProvider(SalesChannelProductEntity::class),
            languageLoader: $this->languageLoader(Defaults::LANGUAGE_SYSTEM),
        )->analyze([$element], [])->report;
    }

    private function repeatingDiagnostics(): LayoutDiagnostics
    {
        return $this->diagnostics([
            'Sw:Block' => ContentSystemElementTypeSpecificationBuilder::create()->build(),
            'Sw:Loop' => new ContentSystemElementTypeSpecification(
                'Sw:Loop',
                'Loop',
                '',
                null,
                null,
                new CopilotSpecification('', []),
                [],
                [
                    new SlotSpecification('card', null, [], '', repeat: new SlotRepeatSpecification('items', 'item')),
                    new SlotSpecification('plain', null, [], ''),
                ],
            ),
        ]);
    }

    /**
     * @param array<string, ContentSystemElementTypeSpecification> $specs
     */
    private function registry(array $specs): AbstractContentSystemElementTypeRegistry
    {
        $registry = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $registry->method('has')->willReturnCallback(static fn (string $name): bool => isset($specs[$name]));
        $registry->method('get')->willReturnCallback(static fn (string $name): ContentSystemElementTypeSpecification => $specs[$name]);

        return $registry;
    }

    /**
     * @param array<string, ContentSystemElementTypeSpecification> $specs
     * @param array<string, MappingCandidate>|null $candidates the mapping catalogue, read only by an analyze() call that passes a root source
     */
    private function diagnostics(
        array $specs,
        ?ContentSystemDataLoaderMap $map = null,
        ?DataLoaderConfigSerializerProvider $serializers = null,
        ?DataLoaderProvider $loaderProvider = null,
        ?AbstractContentSystemStyleOptionRegistry $styleOptionRegistry = null,
        ?LanguageLoaderInterface $languageLoader = null,
        ?array $candidates = null,
    ): LayoutDiagnostics {
        $registry = $this->registry($specs);

        $typeResolver = static::createStub(AbstractContentSystemDataLoaderMapResolver::class);
        $typeResolver->method('resolve')->willReturn($map ?? new ContentSystemDataLoaderMap([], []));

        // Share one loader provider between the resolver (stored-candidate) and the RootContextMapper
        // (mismatch check) so both resolve a stored requirement's produced type consistently.
        $loaderProvider ??= static::createStub(DataLoaderProvider::class);
        $serializers ??= static::createStub(DataLoaderConfigSerializerProvider::class);

        $elementResolver = new ElementResolver(
            $registry,
            $typeResolver,
            $serializers,
            $loaderProvider,
            new MappingConsumers(),
        );

        $mappingInspector = $this->mappingInspector($registry, $candidates ?? []);

        return new LayoutDiagnostics(
            new AvailableContextResolver($registry, $elementResolver, new ProviderDeliveryKeyResolver(), new ContextPathResolver(), $mappingInspector),
            $elementResolver,
            $registry,
            new RootContextMapper($loaderProvider),
            $typeResolver,
            $serializers,
            $styleOptionRegistry ?? $this->styleOptionRegistry([]),
            new ContextPathResolver(),
            $languageLoader ?? $this->languageLoader(),
            new MappingConsumers(),
            $mappingInspector,
            new RepeatedSlotResolver($registry),
        );
    }

    /**
     * Reached only by an analyze() call that passes a root source; every other test here passes two
     * arguments and never touches it.
     *
     * @param array<string, MappingCandidate> $candidates
     */
    private function mappingInspector(AbstractContentSystemElementTypeRegistry $registry, array $candidates): StoredMappingInspector
    {
        $candidateRegistry = static::createStub(AbstractContentSystemMappingCandidateRegistry::class);
        $candidateRegistry->method('forRootSource')->willReturnCallback(static fn (string $rootSource): array => array_filter($candidates, static fn (MappingCandidate $candidate): bool => $candidate->source->type !== 'root' || $candidate->source->id === $rootSource));

        return new StoredMappingInspector(
            $registry,
            $candidateRegistry,
            new MappingTypeCompatibility(),
            new MappingConsumers(),
            new InlineMappingTokenParser(),
            new RepeatedSlotResolver($registry)
        );
    }

    /**
     * A language loader answering with exactly the ids given, each an empty entry. The default is an
     * installation with no languages at all, which no test asserting on errors depends on: a dangling entry is
     * a warning and reaches neither `intrinsicErrors()` nor `bindingErrors()`.
     */
    private function languageLoader(string ...$languageIds): LanguageLoaderInterface
    {
        return new StaticLanguageLoader($this->languageData(...$languageIds));
    }

    /**
     * @return array<string, array{id: string, code: string}>
     */
    private function languageData(string ...$languageIds): array
    {
        $data = [];
        foreach ($languageIds as $id) {
            $data[$id] = ['id' => $id, 'code' => $id];
        }

        return $data;
    }

    /**
     * @param list<string> $names
     */
    private function styleOptionRegistry(array $names): AbstractContentSystemStyleOptionRegistry
    {
        $options = [];
        foreach ($names as $name) {
            $options[$name] = new StyleOptionSpecification(
                $name,
                new StyleOptionValueType('string', null, null, null, null),
                true,
                null,
                'core',
            );
        }

        $registry = static::createStub(AbstractContentSystemStyleOptionRegistry::class);
        $registry->method('all')->willReturn($options);

        return $registry;
    }

    /**
     * @param AbstractContentDataLoader<Struct> $loader
     */
    private function loaderProvider(AbstractContentDataLoader $loader): DataLoaderProvider
    {
        $provider = static::createStub(DataLoaderProvider::class);
        $provider->method('get')->willReturn($loader);

        return $provider;
    }

    private function decodingSerializers(): DataLoaderConfigSerializerProvider
    {
        $serializers = static::createStub(DataLoaderConfigSerializerProvider::class);
        $serializers->method('decode')->willReturn(static::createStub(AbstractContentDataLoaderConfig::class));

        return $serializers;
    }

    /**
     * @param array<string, mixed> $encoded
     */
    private function encodingSerializers(array $encoded): DataLoaderConfigSerializerProvider
    {
        $serializers = static::createStub(DataLoaderConfigSerializerProvider::class);
        $serializers->method('encode')->willReturn($encoded);

        return $serializers;
    }

    private function loaderConfigMap(string $source, LoaderConfigSpecification $specification): ContentSystemDataLoaderMap
    {
        return new ContentSystemDataLoaderMap([], [$source => $specification]);
    }

    private function storedLoaderProvider(string $producedType): DataLoaderProvider
    {
        $loader = static::createStub(AbstractContentDataLoader::class);
        $loader->method('resolveProducedType')->willReturn($producedType);

        return $this->loaderProvider($loader);
    }

    /**
     * @param list<Violation> $errors
     */
    private function onlyIntrinsicError(array $errors): Violation
    {
        return $this->single($errors);
    }

    /**
     * @param list<Violation> $errors
     */
    private function onlyBindingError(array $errors): Violation
    {
        return $this->single($errors);
    }

    /**
     * @param array<Violation> $violations
     */
    private function single(array $violations): Violation
    {
        static::assertCount(1, $violations);

        return array_values($violations)[0];
    }
}
