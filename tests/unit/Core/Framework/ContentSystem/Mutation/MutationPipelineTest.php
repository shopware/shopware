<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Mutation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Diagnostics\DiagnosticsReport;
use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutAnalysis;
use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutDiagnostics;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextType;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\Distribution\DistributionStrategy;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotContentNode;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Mapping\DefaultMappingSeeder;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\AbstractContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\ContentSystem\Mutation\ContextConsumerMirror;
use Shopware\Core\Framework\ContentSystem\Mutation\LayoutMutation;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationPipeline;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\AttachElement;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\AttachElements;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\DuplicateElement;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\MoveElement;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\ReplaceElement;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\UnwrapElement;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\WrapElements;
use Shopware\Core\Framework\ContentSystem\Mutation\SlotDefaultContentSeeder;
use Shopware\Core\Framework\ContentSystem\Resolution\CandidateOrigin;
use Shopware\Core\Framework\ContentSystem\Resolution\PropertyKind;
use Shopware\Core\Framework\ContentSystem\Resolution\PropertyResolution;
use Shopware\Core\Framework\ContentSystem\Resolution\ProvidedContext;
use Shopware\Core\Framework\ContentSystem\Resolution\ResolutionCandidate;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\ContentSystem\ContentSystemElementTypeSpecificationBuilder;
use Shopware\Core\Test\Stub\ContentSystem\MappingTestFactory;
use Shopware\Core\Test\Stub\ContentSystem\StoredElementBuilder;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeRegistry;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MutationPipeline::class)]
class MutationPipelineTest extends TestCase
{
    #[TestDox('applies the mutation, returns the mutated layout, affected ids and report, and restricts resolutions to the affected elements')]
    public function testRunReturnsMutatedLayoutAndRestrictsResolutionsToAffected(): void
    {
        $tree = $this->inputTree();
        $mutated = new StoredTree([new StoredElement('new-1', 'Sw:Card')]);
        $report = new DiagnosticsReport([]);
        $resolutions = [
            'new-1' => [new PropertyResolution('headline', PropertyKind::Primitive, false, 'string', 'hi')],
            'other' => [new PropertyResolution('title', PropertyKind::Primitive, false, 'string', 'x')],
        ];

        $pipeline = $this->pipeline($this->diagnosticsReturning(new LayoutAnalysis($report, $resolutions)));

        $result = $pipeline->run($this->mutationExpecting($tree, $mutated, ['new-1']), $tree, null);

        static::assertSame($mutated, $result->layout);
        static::assertSame(['new-1'], $result->affectedElementIds);
        static::assertSame($report, $result->diagnostics);
        static::assertSame(['new-1'], array_keys($result->resolutions));
    }

    #[TestDox('passes orphaned subtrees, dropped wiring keys and dropped static property values from the op through to the result')]
    public function testRunCarriesOrphanedDroppedWiringAndDroppedProperties(): void
    {
        $orphan = new StoredElement('orphan', 'Sw:Block');
        $droppedHeadline = StoredValue::ofString('Old headline');

        $pipeline = $this->pipeline($this->diagnosticsReturning(new LayoutAnalysis(new DiagnosticsReport([]), [])));

        $result = $pipeline->run(
            $this->mutation(
                new StoredTree([new StoredElement('el-1', 'Sw:New')]),
                ['el-1'],
                [$orphan],
                ['legacy'],
                ['headline' => $droppedHeadline],
            ),
            $this->inputTree(),
            null,
        );

        static::assertSame([$orphan], $result->orphaned);
        static::assertSame(['legacy'], $result->droppedWiring);
        static::assertSame(['headline' => $droppedHeadline], $result->droppedProperties);
    }

    #[TestDox('forwards the mutated stored roots unconverted, with the root context, to the diagnostics pass')]
    public function testRunForwardsMutatedStoredRootsAndRootContextToDiagnostics(): void
    {
        $mutated = new StoredTree([new StoredElement('new-1', 'Sw:Card')]);
        $rootContext = [new ProvidedContext('product', 'Some\\Entity', ContextType::Single, null, DistributionStrategy::Broadcast)];
        $report = new DiagnosticsReport([]);

        $diagnostics = $this->createMock(LayoutDiagnostics::class);
        $diagnostics->expects($this->once())
            ->method('analyze')
            ->with(static::identicalTo($mutated->roots), static::identicalTo($rootContext))
            ->willReturn(new LayoutAnalysis($report, []));

        $result = $this->pipeline($diagnostics)->run($this->mutation($mutated, ['new-1']), $this->inputTree(), $rootContext);

        static::assertSame($report, $result->diagnostics);
    }

    #[TestDox('forwards the root context to the second diagnostics pass as well as the first')]
    public function testRunForwardsRootContextToBothAnalyzePasses(): void
    {
        $mutated = new StoredTree([StoredElementBuilder::create('Sw:Product:PriceDisplay', 'p1')->build()]);
        $rootContext = [new ProvidedContext('product', 'App\\Product', ContextType::Single, null, DistributionStrategy::Broadcast)];

        $diagnostics = $this->createMock(LayoutDiagnostics::class);
        $diagnostics->expects($this->exactly(2))
            ->method('analyze')
            ->with(static::anything(), static::identicalTo($rootContext))
            ->willReturnCallback(fn (array $roots): LayoutAnalysis => new LayoutAnalysis(new DiagnosticsReport([]), $this->productResolutions($roots)));

        $result = $this->pipeline($diagnostics)->run($this->mutation($mutated, ['p1'], created: ['p1']), $this->inputTree(), $rootContext);

        static::assertNotSame($mutated, $result->layout);
    }

    #[TestDox('mirrors the proven consumers of the created elements into the returned layout')]
    public function testRunMirrorsConsumersOfCreatedElements(): void
    {
        $mutated = new StoredTree([StoredElementBuilder::create('Sw:Product:PriceDisplay', 'p1')->build()]);

        $pipeline = $this->pipeline($this->diagnosticsResolvingProduct());

        $result = $pipeline->run($this->mutation($mutated, ['p1'], created: ['p1']), $this->inputTree(), null);

        $consumers = $result->layout->roots[0]->contextDefinitions->getAllConsumers();
        static::assertArrayHasKey('product', $consumers);
        static::assertSame(ConsumerScope::Parent, $consumers['product']->scope);
    }

    #[TestDox('seeds the declared default content of a fresh scaffold, mirrors its consumers and reports it as affected')]
    public function testRunSeedsDefaultSlotContentOfFreshScaffolds(): void
    {
        $mutated = new StoredTree([new StoredElement('box', 'Sw:Box')]);

        $result = $this->pipeline($this->diagnosticsResolvingProduct())->run($this->mutation($mutated, ['box'], created: ['box']), $this->inputTree(), null);

        $seeded = $result->layout->roots[0]->slots['content'][0] ?? null;
        static::assertNotNull($seeded);
        static::assertSame('Sw:Product:PriceDisplay', $seeded->component);
        static::assertArrayHasKey('product', $seeded->contextDefinitions->getAllConsumers());
        static::assertSame(['box', $seeded->id], $result->affectedElementIds);
        static::assertSame(['box', $seeded->id], array_keys($result->resolutions));
    }

    #[TestDox('re-analyzes the wired tree and assembles the result from that second analysis, not the first')]
    public function testRunReanalyzesTheWiredTree(): void
    {
        $mutated = new StoredTree([StoredElementBuilder::create('Sw:Product:PriceDisplay', 'p1')->build()]);
        $secondReport = new DiagnosticsReport([]);

        $analyzed = [];
        $secondPassResolutions = [];
        $diagnostics = $this->createMock(LayoutDiagnostics::class);
        $diagnostics->expects($this->exactly(2))
            ->method('analyze')
            ->willReturnCallback(function (array $roots) use (&$analyzed, &$secondPassResolutions, $secondReport): LayoutAnalysis {
                $analyzed[] = $roots;

                if (\count($analyzed) === 1) {
                    return new LayoutAnalysis(new DiagnosticsReport([]), $this->productResolutions($roots));
                }

                // A distinct marker key on the second pass's resolutions, so a result that paired the second
                // report with the first pass's resolutions (rather than this second payload) fails the assertion.
                $secondPassResolutions = $this->productResolutions($roots, marked: true);

                return new LayoutAnalysis($secondReport, $secondPassResolutions);
            });

        $result = $this->pipeline($diagnostics)->run($this->mutation($mutated, ['p1'], created: ['p1']), $this->inputTree(), null);

        static::assertSame($secondReport, $result->diagnostics);
        static::assertSame($mutated->roots, $analyzed[0]);
        static::assertSame($result->layout->roots, $analyzed[1]);
        static::assertNotSame($mutated->roots, $analyzed[1]);
        static::assertSame($secondPassResolutions, $result->resolutions);
    }

    #[TestDox('leaves an unwired but still provable element unwired through a non-creating move')]
    public function testUnwiredConsumerSurvivesANonCreatingMove(): void
    {
        $tree = $this->unwiredTree();

        $diagnostics = $this->createMock(LayoutDiagnostics::class);
        $diagnostics->expects($this->once())
            ->method('analyze')
            ->willReturnCallback(fn (array $roots): LayoutAnalysis => new LayoutAnalysis(new DiagnosticsReport([]), $this->productResolutions($roots)));

        $result = $this->pipeline($diagnostics)->run(new MoveElement('el-1'), $tree, null);

        $moved = $result->layout->roots[1];
        static::assertSame('el-1', $moved->id);
        static::assertSame([], $moved->contextDefinitions->getAllConsumers());
    }

    #[TestDox('restores the consumer of an unwired element when a replace re-scaffolds its node')]
    public function testReplaceRestoresTheUnwiredConsumer(): void
    {
        $registry = $this->typeRegistry();
        $candidates = static::createStub(AbstractContentSystemMappingCandidateRegistry::class);
        $candidates->method('forRootSource')->willReturn([]);
        $inspector = MappingTestFactory::inspector($registry, $candidates);
        $replace = new ReplaceElement(
            $registry,
            'el-1',
            'Sw:New',
            static::createStub(AbstractContentSystemBindingSpecificationRegistry::class),
            new BindingApplicator(static::createStub(DataLoaderConfigSerializerProvider::class), $registry),
            $inspector,
            new RepeatedSlotResolver($registry),
        );

        $result = $this->pipeline($this->diagnosticsResolvingProduct())->run($replace, $this->unwiredTree(), null);

        $replaced = $result->layout->roots[0]->slots['content'][0];
        static::assertSame('el-1', $replaced->id);
        static::assertArrayHasKey('product', $replaced->contextDefinitions->getAllConsumers());
    }

    #[TestDox('keeps deliberate unwiring on a duplicate')]
    public function testDuplicatePreservesTheUnwiredClone(): void
    {
        $result = $this->pipeline($this->diagnosticsResolvingProduct())->run(new DuplicateElement('el-1'), $this->unwiredTree(), null);

        $children = $result->layout->roots[0]->slots['content'];
        static::assertCount(2, $children);
        static::assertSame('el-1', $children[0]->id);
        static::assertSame([], $children[0]->contextDefinitions->getAllConsumers());
        static::assertNotSame('el-1', $children[1]->id);
        static::assertSame([], $children[1]->contextDefinitions->getAllConsumers());
    }

    #[TestDox('keeps deliberate unwiring when an authored element is attached again')]
    public function testAttachmentPreservesTheUnwiredClone(): void
    {
        $incoming = new StoredElement('copied-element', 'Sw:New');
        $attach = new AttachElement(
            $this->typeRegistry(),
            $incoming,
            static::createStub(AbstractContentSystemBindingSpecificationRegistry::class),
            new BindingApplicator(static::createStub(DataLoaderConfigSerializerProvider::class), $this->typeRegistry()),
        );

        $result = $this->pipeline($this->diagnosticsResolvingProduct())->run($attach, new StoredTree([]), null);

        static::assertCount(1, $result->layout->roots);
        static::assertNotSame($incoming->id, $result->layout->roots[0]->id);
        static::assertSame([], $result->layout->roots[0]->contextDefinitions->getAllConsumers());
    }

    #[TestDox('initializes proven context consumers when a preset creates fresh scaffolds')]
    public function testPresetAttachmentMirrorsProvenConsumers(): void
    {
        $attach = new AttachElements(
            $this->typeRegistry(),
            [new StoredElement('preset-element', 'Sw:New')],
            static::createStub(AbstractContentSystemBindingSpecificationRegistry::class),
            new BindingApplicator(static::createStub(DataLoaderConfigSerializerProvider::class), $this->typeRegistry()),
            isNewScaffold: true,
        );

        $result = $this->pipeline($this->diagnosticsResolvingProduct())->run($attach, new StoredTree([]), null);

        $consumers = $result->layout->roots[0]->contextDefinitions->getAllConsumers();
        static::assertArrayHasKey('product', $consumers);
        static::assertSame(ConsumerScope::Parent, $consumers['product']->scope);
    }

    #[TestDox('returns no resolutions when the mutation affects nothing')]
    public function testRunReturnsEmptyResolutionsWhenNothingAffected(): void
    {
        $resolutions = [
            'new-1' => [new PropertyResolution('headline', PropertyKind::Primitive, false, 'string', 'hi')],
        ];

        $pipeline = $this->pipeline($this->diagnosticsReturning(new LayoutAnalysis(new DiagnosticsReport([]), $resolutions)));

        $result = $pipeline->run($this->mutation(new StoredTree([new StoredElement('new-1', 'Sw:Card')]), []), $this->inputTree(), null);

        static::assertSame([], $result->resolutions);
    }

    #[TestDox('runs a single analysis pass when a created element proves no consumer to mirror')]
    public function testRunAnalyzesOnceWhenNothingIsWired(): void
    {
        $mutated = new StoredTree([StoredElementBuilder::create('Sw:Product:PriceDisplay', 'p1')->build()]);
        $resolutions = [
            'p1' => [new PropertyResolution('headline', PropertyKind::Primitive, false, 'string', 'hi')],
        ];

        $diagnostics = $this->createMock(LayoutDiagnostics::class);
        $diagnostics->expects($this->once())
            ->method('analyze')
            ->willReturn(new LayoutAnalysis(new DiagnosticsReport([]), $resolutions));

        $result = $this->pipeline($diagnostics)->run($this->mutation($mutated, ['p1'], created: ['p1']), $this->inputTree(), null);

        static::assertSame($mutated, $result->layout);
    }

    /**
     * The draft mutation routes are the Experience Studio's feedback channel, so the source has to reach
     * every analysis pass or a mapping problem stays invisible until save on exactly the path an author
     * edits through.
     */
    #[TestDox('threads the root source into the analysis of the re-wired tree, not only the first pass')]
    public function testRunThreadsRootSourceIntoEveryAnalysis(): void
    {
        $mutated = new StoredTree([StoredElementBuilder::create('Sw:Product:PriceDisplay', 'p1')->build()], 'category');

        $diagnostics = $this->createMock(LayoutDiagnostics::class);
        // Both passes, because the mirror wires the created element and the second pass is the one describing
        // the tree actually returned; a source reaching only the first would report against a stale tree.
        $diagnostics->expects($this->exactly(2))
            ->method('analyze')
            ->with(static::anything(), static::anything(), static::identicalTo('category'))
            ->willReturnCallback(fn (array $roots): LayoutAnalysis => new LayoutAnalysis(new DiagnosticsReport([]), $this->productResolutions($roots)));

        $result = $this->pipeline($diagnostics)->run($this->mutation($mutated, ['p1'], created: ['p1']), $mutated->withRoots($this->inputTree()->roots), null);

        static::assertNotSame($mutated, $result->layout);
        static::assertSame('category', $result->layout->rootSource);
    }

    #[DataProvider('itemBindingDetachingEditProvider')]
    #[TestDox('rejects $_dataName')]
    public function testRejectsAnEditTakingAnItemBindingOutOfItsItemSource(\Closure $edit, ContentSystemException $expected): void
    {
        $registry = $this->repeatingTypeRegistry();

        $this->expectExceptionObject($expected);

        $this->pipeline($this->diagnosticsReturning(new LayoutAnalysis(new DiagnosticsReport([]), [])), $registry)
            ->run($edit($registry), $this->repeatingTree(), null);
    }

    /**
     * @return iterable<string, array{\Closure(AbstractContentSystemElementTypeRegistry): LayoutMutation, ContentSystemException}>
     */
    public static function itemBindingDetachingEditProvider(): iterable
    {
        yield 'a move of an item-mapped element out of every repeated slot' => [
            static fn (): LayoutMutation => new MoveElement('mapped'),
            ContentSystemException::mutationItemBindingDetached('mapped', 'product', null),
        ];
        yield 'a move of an item-mapped element into a slot repeating other items' => [
            static fn (): LayoutMutation => new MoveElement('mapped', 'categories', 'card'),
            ContentSystemException::mutationItemBindingDetached('mapped', 'product', 'category'),
        ];
        yield 'a move of a container whose child holds an item token out of every repeated slot' => [
            static fn (): LayoutMutation => new MoveElement('box', 'products', 'header'),
            ContentSystemException::mutationItemBindingDetached('tokened', 'product', null),
        ];
        yield 'an unwrap hoisting item-bound content out of its repeated slot' => [
            static fn (): LayoutMutation => new UnwrapElement('products'),
            ContentSystemException::mutationItemBindingDetached('mapped', 'product', null),
        ];
        yield 'a wrap putting item-bound content into a slot repeating other items' => [
            static fn (AbstractContentSystemElementTypeRegistry $registry): LayoutMutation => new WrapElements($registry, ['mapped'], 'Sw:Category:List', 'card'),
            ContentSystemException::mutationItemBindingDetached('mapped', 'product', 'category'),
        ];
    }

    /**
     * @return iterable<string, array{StoredElement, string}>
     */
    public static function carriedItemBindingProvider(): iterable
    {
        yield 'an item-scoped mapping' => [self::itemMapped('mapped'), 'mapped'];
        yield 'an item token' => [
            new StoredElement('box', 'Sw:Grid:Container', slots: ['content' => [
                new StoredElement('tokened', 'Sw:Content:Text', properties: ['text' => StoredValue::ofString('Buy {{map:item@product.name}}')]),
            ]]),
            'tokened',
        ];
    }

    #[DataProvider('carriedItemBindingProvider')]
    #[TestDox('rejects a replace whose new type repeats other items over a carried descendant holding $_dataName')]
    public function testRejectsAReplaceTakingACarriedItemBindingOutOfItsItemSource(StoredElement $card, string $detachedId): void
    {
        $registry = $this->repeatingTypeRegistry();
        $candidates = static::createStub(AbstractContentSystemMappingCandidateRegistry::class);
        $candidates->method('forRootSource')->willReturn([]);
        $replace = new ReplaceElement(
            $registry,
            'products',
            'Sw:Category:List',
            static::createStub(AbstractContentSystemBindingSpecificationRegistry::class),
            new BindingApplicator(static::createStub(DataLoaderConfigSerializerProvider::class), $registry),
            MappingTestFactory::inspector($registry, $candidates),
            new RepeatedSlotResolver($registry),
        );

        $tree = new StoredTree([new StoredElement('products', 'Sw:Product:Listing', slots: ['card' => [$card]])]);

        $this->expectExceptionObject(ContentSystemException::mutationItemBindingDetached($detachedId, 'product', 'category'));

        $this->pipeline($this->diagnosticsReturning(new LayoutAnalysis(new DiagnosticsReport([]), [])), $registry)
            ->run($replace, $tree, null);
    }

    #[DataProvider('itemBindingKeepingEditProvider')]
    #[TestDox('allows $_dataName')]
    public function testAllowsAnEditKeepingEveryItemBindingInItsItemSource(\Closure $edit, string $movedId, ?string $expectedParentId): void
    {
        $registry = $this->repeatingTypeRegistry();

        $result = $this->pipeline($this->diagnosticsReturning(new LayoutAnalysis(new DiagnosticsReport([]), [])), $registry)
            ->run($edit($registry), $this->repeatingTree(), null);

        $location = $result->layout->locate($movedId);
        static::assertNotNull($location);
        static::assertSame($expectedParentId, $location['parentId']);
    }

    /**
     * @return iterable<string, array{\Closure(AbstractContentSystemElementTypeRegistry): LayoutMutation, string, string|null}>
     */
    public static function itemBindingKeepingEditProvider(): iterable
    {
        yield 'a move of an item-mapped element into another slot repeating the same items' => [
            static fn (): LayoutMutation => new MoveElement('mapped', 'more-products', 'card'),
            'mapped',
            'more-products',
        ];
        yield 'a move of a whole repeating element with its item-bound content' => [
            static fn (): LayoutMutation => new MoveElement('products', 'outer', 'content'),
            'mapped',
            'products',
        ];
        yield 'a move of content without item bindings out of a repeated slot' => [
            static fn (): LayoutMutation => new MoveElement('plain'),
            'plain',
            null,
        ];
        yield 'a move of an item-mapped element that already sat outside every repeated slot' => [
            static fn (): LayoutMutation => new MoveElement('stray', 'outer', 'content'),
            'stray',
            'outer',
        ];
    }

    #[DataProvider('attachmentTargetProvider')]
    #[TestDox('judges an attachment of item-bound content $_dataName')]
    public function testJudgesAnAttachmentOfItemBoundContentByItsTargetOnly(?string $parentId, ?string $slot, bool $rejected): void
    {
        $registry = $this->repeatingTypeRegistry();
        $attach = new AttachElement(
            $registry,
            new StoredElement('copied-box', 'Sw:Grid:Container', slots: ['content' => [self::itemMapped('copied')]]),
            static::createStub(AbstractContentSystemBindingSpecificationRegistry::class),
            new BindingApplicator(static::createStub(DataLoaderConfigSerializerProvider::class), $registry),
            $parentId,
            $slot,
        );
        $pipeline = $this->pipeline($this->diagnosticsReturning(new LayoutAnalysis(new DiagnosticsReport([]), [])), $registry);

        if ($rejected) {
            $this->expectException(ContentSystemException::class);
            $this->expectExceptionMessageMatches('/cannot be placed outside every repeated slot/');
        }

        $result = $pipeline->run($attach, $this->repeatingTree(), null);

        static::assertCount(1, $result->layout->find('categories')?->slots['card'] ?? []);
    }

    /**
     * @return iterable<string, array{string|null, string|null, bool}>
     */
    public static function attachmentTargetProvider(): iterable
    {
        yield 'outside every repeated slot as a rejection, since it has no earlier item source' => [null, null, true];
        yield 'in a repeated slot of any item source as admitted, leaving the catalogue to diagnostics' => ['categories', 'card', false];
    }

    private function pipeline(LayoutDiagnostics $diagnostics, ?AbstractContentSystemElementTypeRegistry $typeRegistry = null): MutationPipeline
    {
        $typeRegistry ??= $this->typeRegistry();
        $candidateRegistry = static::createStub(AbstractContentSystemMappingCandidateRegistry::class);
        $candidateRegistry->method('forRootSource')->willReturn([]);
        $inspector = MappingTestFactory::inspector($typeRegistry, $candidateRegistry);

        return new MutationPipeline(
            $diagnostics,
            new ContextConsumerMirror(),
            new DefaultMappingSeeder($typeRegistry, $inspector, new RepeatedSlotResolver($typeRegistry)),
            $this->slotDefaultContentSeeder($typeRegistry),
            $inspector,
            new RepeatedSlotResolver($typeRegistry),
        );
    }

    private function inputTree(): StoredTree
    {
        return new StoredTree([new StoredElement('el-1', 'Sw:Block')]);
    }

    /**
     * A container holding one element whose `product` reference stays provable while the element carries no
     * consumer for it, which is the state an explicit unwiring leaves behind.
     */
    private function unwiredTree(): StoredTree
    {
        $element = StoredElementBuilder::create('Sw:Old', 'el-1')->build();

        return new StoredTree([
            StoredElementBuilder::create('Sw:Grid:Container', 'parent')->withSlot('content', [$element])->build(),
        ]);
    }

    private function typeRegistry(): AbstractContentSystemElementTypeRegistry
    {
        $specs = [
            'Sw:New' => ContentSystemElementTypeSpecificationBuilder::create('Sw:New')->build(),
            'Sw:Box' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Box')
                ->slot(new SlotSpecification('content', null, [], '', defaultContent: [new SlotContentNode('Sw:Product:PriceDisplay')]))
                ->build(),
            'Sw:Product:PriceDisplay' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Product:PriceDisplay')->build(),
        ];

        $registry = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $registry->method('has')->willReturnCallback(static fn (string $name): bool => isset($specs[$name]));
        $registry->method('get')->willReturnCallback(static fn (string $name): ContentSystemElementTypeSpecification => $specs[$name]);

        return $registry;
    }

    /**
     * @param array<StoredElement> $roots
     *
     * @return array<string, list<PropertyResolution>>
     */
    private function productResolutions(array $roots, bool $marked = false): array
    {
        $resolutions = [];
        $key = $marked ? 'product-second-pass' : 'product';

        foreach ((new StoredTree(array_values($roots)))->ids() as $id) {
            $resolutions[$id] = [new PropertyResolution(
                $key,
                PropertyKind::Reference,
                true,
                null,
                null,
                'App\\Product',
                new ResolutionCandidate(CandidateOrigin::Parent, $key, null, null, DistributionStrategy::Broadcast, ContextType::Single),
            )];
        }

        return $resolutions;
    }

    private function diagnosticsResolvingProduct(): LayoutDiagnostics
    {
        $diagnostics = static::createStub(LayoutDiagnostics::class);
        $diagnostics->method('analyze')->willReturnCallback(
            fn (array $roots): LayoutAnalysis => new LayoutAnalysis(new DiagnosticsReport([]), $this->productResolutions($roots))
        );

        return $diagnostics;
    }

    /**
     * @param list<StoredElement> $orphaned
     * @param list<string> $affected
     * @param list<string> $droppedWiring
     * @param array<string, StoredValue> $droppedProperties
     * @param list<string> $created
     */
    private function mutation(
        StoredTree $appliedTree,
        array $affected,
        array $orphaned = [],
        array $droppedWiring = [],
        array $droppedProperties = [],
        array $created = [],
    ): LayoutMutation {
        $mutation = static::createStub(LayoutMutation::class);
        $mutation->method('apply')->willReturn($appliedTree);

        $this->stubReporters($mutation, $affected, $orphaned, $droppedWiring, $droppedProperties, $created);

        return $mutation;
    }

    /**
     * @param list<StoredElement> $orphaned
     * @param list<string> $affected
     * @param list<string> $droppedWiring
     * @param array<string, StoredValue> $droppedProperties
     * @param list<string> $created
     */
    private function mutationExpecting(
        StoredTree $expectedInputTree,
        StoredTree $appliedTree,
        array $affected,
        array $orphaned = [],
        array $droppedWiring = [],
        array $droppedProperties = [],
        array $created = [],
    ): LayoutMutation {
        $mutation = $this->createMock(LayoutMutation::class);
        $mutation->expects($this->once())
            ->method('apply')
            ->with(static::identicalTo($expectedInputTree))
            ->willReturn($appliedTree);

        $this->stubReporters($mutation, $affected, $orphaned, $droppedWiring, $droppedProperties, $created);

        return $mutation;
    }

    /**
     * @param Stub&LayoutMutation $mutation
     * @param list<string> $affected
     * @param list<StoredElement> $orphaned
     * @param list<string> $droppedWiring
     * @param array<string, StoredValue> $droppedProperties
     * @param list<string> $created
     */
    private function stubReporters(
        Stub $mutation,
        array $affected,
        array $orphaned,
        array $droppedWiring,
        array $droppedProperties,
        array $created,
    ): void {
        $mutation->method('affected')->willReturn($affected);
        $mutation->method('created')->willReturn($created);
        $mutation->method('freshlyScaffolded')->willReturn($created);
        $mutation->method('orphaned')->willReturn($orphaned);
        $mutation->method('droppedWiring')->willReturn($droppedWiring);
        $mutation->method('droppedProperties')->willReturn($droppedProperties);
    }

    private function diagnosticsReturning(LayoutAnalysis $analysis): LayoutDiagnostics
    {
        $diagnostics = static::createStub(LayoutDiagnostics::class);
        $diagnostics->method('analyze')->willReturn($analysis);

        return $diagnostics;
    }

    private function slotDefaultContentSeeder(AbstractContentSystemElementTypeRegistry $types): SlotDefaultContentSeeder
    {
        return new SlotDefaultContentSeeder(
            $types,
            static::createStub(AbstractContentSystemBindingSpecificationRegistry::class),
            new BindingApplicator(static::createStub(DataLoaderConfigSerializerProvider::class), $types),
            new RepeatedSlotResolver($types),
        );
    }

    private function repeatingTypeRegistry(): AbstractContentSystemElementTypeRegistry
    {
        $repeating = static fn (string $name, string $itemSource): ContentSystemElementTypeSpecification => ContentSystemElementTypeSpecificationBuilder::create($name)
            ->slot(new SlotSpecification('header', null, [], ''))
            ->slot(new SlotSpecification('card', null, [], '', repeat: new SlotRepeatSpecification('items', $itemSource)))
            ->build();

        return TestElementTypeRegistry::of([
            'Sw:Product:Listing' => $repeating('Sw:Product:Listing', 'product'),
            'Sw:Category:List' => $repeating('Sw:Category:List', 'category'),
            'Sw:Grid:Container' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Grid:Container')
                ->slot(new SlotSpecification('content', null, [], ''))
                ->build(),
            'Sw:Content:Text' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Content:Text')
                ->primitive('text', 'string', mappable: true, inlineMappable: true)
                ->build(),
        ]);
    }

    /**
     * A product listing whose card slot holds an item-mapped text, a box with an item token and a plain text, a second
     * product listing, a category list, and an item-mapped text that already sits outside every repeated slot.
     */
    private function repeatingTree(): StoredTree
    {
        $tokened = new StoredElement('tokened', 'Sw:Content:Text', properties: ['text' => StoredValue::ofString('Buy {{map:item@product.name}}')]);

        return new StoredTree([
            new StoredElement('products', 'Sw:Product:Listing', slots: ['card' => [
                self::itemMapped('mapped'),
                new StoredElement('box', 'Sw:Grid:Container', slots: ['content' => [$tokened]]),
                new StoredElement('plain', 'Sw:Content:Text', properties: ['text' => StoredValue::ofString('Buy now')]),
            ]]),
            new StoredElement('more-products', 'Sw:Product:Listing'),
            new StoredElement('categories', 'Sw:Category:List'),
            new StoredElement('outer', 'Sw:Grid:Container', slots: ['content' => [self::itemMapped('stray')]]),
        ]);
    }

    private static function itemMapped(string $id): StoredElement
    {
        return StoredElementBuilder::create('Sw:Content:Text', $id)
            ->withConsumer('text', ContextType::Single, scope: ConsumerScope::Item, source: MappingSourceReference::fromRootPath('product.name'))
            ->build();
    }
}
