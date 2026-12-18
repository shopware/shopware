<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Mutation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductMedia\ProductMediaDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Framework\ContentSystem\Adapter\NoneSpecificationSource;
use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Binding\Specification\BindingSpecification;
use Shopware\Core\Framework\ContentSystem\Binding\Specification\LoaderBinding;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Diagnostics\DiagnosticsReport;
use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutAnalysis;
use Shopware\Core\Framework\ContentSystem\Diagnostics\LayoutDiagnostics;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextType;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ContextConsumer;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ContextDefinitions;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationResolver;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\CopilotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertySpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertyType;
use Shopware\Core\Framework\ContentSystem\Mapping\DefaultMappingSeeder;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingAssociationResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingCandidate;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\AbstractContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\ContentSystem\Mapping\StoredMappingInspector;
use Shopware\Core\Framework\ContentSystem\Mutation\ContextConsumerMirror;
use Shopware\Core\Framework\ContentSystem\Mutation\LayoutMutation;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationPipeline;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\AttachElement;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\AttachElements;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\MapProperty;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\ReplaceElement;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\UnmapProperty;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\UpdateElementProperties;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\UpdateRootAssociations;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\ContentSystem\MappingTestFactory;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The layout's root associations as {@see MutationPipeline} derives them: the op's own removals and additions, and
 * the associations of every mapping the op or the default seeding introduced, judged against a product root source.
 *
 * @internal
 */
#[Package('framework')]
#[CoversClass(MutationPipeline::class)]
class MutationPipelineRootAssociationsTest extends TestCase
{
    private const MEDIA_TYPE = 'test:Media';
    private const PLAIN_TYPE = 'test:Plain';
    private const ENTITY_TYPE = 'test:Entity';
    private const TEXT_TYPE = 'test:Text';
    private const PLAIN_MEDIA_TYPE = 'test:PlainMedia';

    #[TestDox('update-root-associations removes first and appends the missing added paths second, leaving every element unchanged')]
    public function testUpdateRemovesFirstAndAppendsMissingPaths(): void
    {
        $element = new StoredElement('el', self::PLAIN_TYPE);
        $tree = new StoredTree([$element], 'product', ['manufacturer', 'stale', 'cover']);

        $result = $this->mutate(
            new UpdateRootAssociations(add: ['cover', 'cover.media', 'manufacturer'], remove: ['stale', 'absent', 'manufacturer']),
            $tree,
        );

        static::assertSame(['cover', 'cover.media', 'manufacturer'], $result->rootAssociations);
        static::assertSame([$element], $result->roots);
    }

    #[TestDox('keeps a listed path that no longer resolves while adding another')]
    public function testKeepsAListedPathThatNoLongerResolves(): void
    {
        $result = $this->mutate(new UpdateRootAssociations(add: ['manufacturer'], remove: []), new StoredTree([], 'product', ['vendor']));

        static::assertSame(['vendor', 'manufacturer'], $result->rootAssociations);
    }

    #[TestDox('refuses an added path that does not resolve against the root source')]
    public function testRefusesAnAddedPathThatDoesNotResolve(): void
    {
        $this->expectExceptionObject(ContentSystemException::rootAssociationUnresolvable('vendor', 'product'));

        $this->mutate(new UpdateRootAssociations(add: ['manufacturer', 'vendor'], remove: []), new StoredTree([], 'product', []));
    }

    /**
     * @param list<string> $input
     * @param list<string> $expected
     */
    #[DataProvider('mapPropertyProvider')]
    #[TestDox('map-property $_dataName')]
    public function testMapPropertyAddsTheCandidateAssociations(string $path, array $input, array $expected): void
    {
        $tree = new StoredTree([new StoredElement('el', self::MEDIA_TYPE)], 'product', $input);

        $result = $this->mutate(new MapProperty($this->types(), $this->inspector(), 'el', 'media', MappingSourceReference::fromRootPath($path)), $tree);

        static::assertSame($expected, $result->rootAssociations);
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function mapPropertyProvider(): iterable
    {
        yield 'appends the associations the mapped candidate declares' => ['product.cover', ['manufacturer'], ['manufacturer', 'cover.media']];
        yield 'does not repeat a listed path' => ['product.cover', ['cover.media'], ['cover.media']];
        yield 'adds nothing for a candidate without associations' => ['product.plainMedia', [], []];
    }

    #[TestDox('map-property refuses a candidate association that does not resolve')]
    public function testMapPropertyRefusesAnUnresolvableCandidateAssociation(): void
    {
        $this->expectExceptionObject(ContentSystemException::rootAssociationUnresolvable('vendor', 'product'));

        $this->mutate(
            new MapProperty($this->types(), $this->inspector(), 'el', 'media', MappingSourceReference::fromRootPath('product.brokenMedia')),
            new StoredTree([new StoredElement('el', self::MEDIA_TYPE)], 'product', []),
        );
    }

    #[TestDox('map-property of a whole-entity root mapping adds the associations of the type default specification')]
    public function testMapPropertyOfAWholeEntityAddsTheDefaultSpecificationAssociations(): void
    {
        $tree = new StoredTree([new StoredElement('el', self::ENTITY_TYPE)], 'product', ['cover.media']);

        $result = $this->mutate(new MapProperty($this->types(), $this->inspector(), 'el', 'product', MappingSourceReference::root('product')), $tree);

        static::assertSame(['cover.media', 'manufacturer'], $result->rootAssociations);
    }

    #[TestDox('an inline mapping token written into a text property adds nothing')]
    public function testInlineTokenAddsNothing(): void
    {
        $tree = new StoredTree([new StoredElement('el', self::TEXT_TYPE)], 'product', ['manufacturer']);

        $result = $this->mutate(new UpdateElementProperties($this->types(), 'el', ['body' => 'Cover {{map:product.cover}}'], []), $tree);

        static::assertSame('Cover {{map:product.cover}}', $result->roots[0]->properties()['body']->asString());
        static::assertSame(['manufacturer'], $result->rootAssociations);
    }

    #[TestDox('unmap-property keeps the list')]
    public function testUnmapPropertyKeepsTheList(): void
    {
        $tree = new StoredTree([$this->mappedElement('el', self::MEDIA_TYPE)], 'product', ['cover.media']);

        $result = $this->mutate(new UnmapProperty('el', 'media'), $tree);

        static::assertSame([], $result->roots[0]->contextDefinitions->getAllConsumers());
        static::assertSame(['cover.media'], $result->rootAssociations);
    }

    #[TestDox('preset insertion appends the preset list, then the associations of the default mappings it seeds')]
    public function testPresetInsertionAddsThePresetListAndTheSeededAssociations(): void
    {
        $attach = new AttachElements(
            $this->types(),
            [new StoredElement('preset-element', self::MEDIA_TYPE)],
            ['manufacturer'],
            $this->bindingRegistry(),
            $this->bindingApplicator(),
            isNewScaffold: true,
        );

        $result = $this->mutate($attach, new StoredTree([], 'product', []));

        static::assertSame(MappingSourceReference::root('product', 'cover')->jsonSerialize(), $result->roots[0]->contextDefinitions->getAllConsumers()['media']->source?->jsonSerialize());
        static::assertSame(['manufacturer', 'cover.media'], $result->rootAssociations);
    }

    #[TestDox('the default mapping seeded onto a fresh scaffold adds the associations it needs')]
    public function testSeededDefaultMappingAddsItsAssociations(): void
    {
        $attach = new AttachElements($this->types(), [new StoredElement('preset-element', self::MEDIA_TYPE)], [], $this->bindingRegistry(), $this->bindingApplicator(), isNewScaffold: true);

        $result = $this->mutate($attach, new StoredTree([], 'product', []));

        static::assertSame(['cover.media'], $result->rootAssociations);
    }

    #[TestDox('the default mapping seeded onto a fresh scaffold as a whole entity adds the associations of the type default specification')]
    public function testSeededWholeEntityMappingAddsTheDefaultSpecificationAssociations(): void
    {
        $attach = new AttachElements($this->types(), [new StoredElement('preset-element', self::ENTITY_TYPE)], [], $this->bindingRegistry(), $this->bindingApplicator(), isNewScaffold: true);

        $result = $this->mutate($attach, new StoredTree([], 'product', []));

        static::assertSame(MappingSourceReference::root('product')->jsonSerialize(), $result->roots[0]->contextDefinitions->getAllConsumers()['product']->source?->jsonSerialize());
        static::assertSame(['manufacturer'], $result->rootAssociations);
    }

    #[TestDox('the default mapping seeded onto a fresh scaffold adds nothing for a candidate without associations')]
    public function testSeededMappingWithoutAssociationsAddsNothing(): void
    {
        $attach = new AttachElements($this->types(), [new StoredElement('preset-element', self::PLAIN_MEDIA_TYPE)], [], $this->bindingRegistry(), $this->bindingApplicator(), isNewScaffold: true);

        $result = $this->mutate($attach, new StoredTree([], 'product', []));

        static::assertArrayHasKey('media', $result->roots[0]->contextDefinitions->getAllConsumers());
        static::assertSame([], $result->rootAssociations);
    }

    #[TestDox('preset insertion appends the preset paths the layout does not hold, then the whole-entity default specification associations of the elements it scaffolds')]
    public function testPresetInsertionAddsMissingPresetPathsAndTheWholeEntityAssociations(): void
    {
        $attach = new AttachElements(
            $this->types(),
            [new StoredElement('preset-element', self::ENTITY_TYPE)],
            ['cover', 'cover.media'],
            $this->bindingRegistry(),
            $this->bindingApplicator(),
            isNewScaffold: true,
        );

        $result = $this->mutate($attach, new StoredTree([], 'product', ['cover']));

        static::assertSame(['cover', 'cover.media', 'manufacturer'], $result->rootAssociations);
    }

    #[TestDox('replace-element adds the associations of the default mapping it seeds onto the replacement')]
    public function testReplaceAddsTheSeededAssociations(): void
    {
        $tree = new StoredTree([new StoredElement('el', self::PLAIN_TYPE)], 'product', []);

        $result = $this->mutate($this->replace('el', self::MEDIA_TYPE), $tree);

        static::assertArrayHasKey('media', $result->roots[0]->contextDefinitions->getAllConsumers());
        static::assertSame(['cover.media'], $result->rootAssociations);
    }

    #[TestDox('replace-element adds nothing for a mapping it carries unchanged')]
    public function testReplaceAddsNothingForACarriedMapping(): void
    {
        $tree = new StoredTree([$this->mappedElement('el', self::MEDIA_TYPE)], 'product', []);

        $result = $this->mutate($this->replace('el', self::MEDIA_TYPE), $tree);

        static::assertArrayHasKey('media', $result->roots[0]->contextDefinitions->getAllConsumers());
        static::assertSame([], $result->rootAssociations);
    }

    #[TestDox('attach-element adds nothing for a mapping the attached element carries')]
    public function testAttachAddsNothingForACarriedMapping(): void
    {
        $attach = new AttachElement($this->types(), $this->mappedElement('incoming', self::MEDIA_TYPE), $this->bindingRegistry(), $this->bindingApplicator());

        $result = $this->mutate($attach, new StoredTree([], 'product', []));

        static::assertArrayHasKey('media', $result->roots[0]->contextDefinitions->getAllConsumers());
        static::assertSame([], $result->rootAssociations);
    }

    #[TestDox('preset insertion adds nothing for a mapping a preset element carries')]
    public function testPresetInsertionAddsNothingForACarriedMapping(): void
    {
        $attach = new AttachElements($this->types(), [$this->mappedElement('preset-element', self::MEDIA_TYPE)], [], $this->bindingRegistry(), $this->bindingApplicator(), isNewScaffold: true);

        $result = $this->mutate($attach, new StoredTree([], 'product', []));

        static::assertArrayHasKey('media', $result->roots[0]->contextDefinitions->getAllConsumers());
        static::assertSame([], $result->rootAssociations);
    }

    private function mutate(LayoutMutation $mutation, StoredTree $tree): StoredTree
    {
        $diagnostics = static::createStub(LayoutDiagnostics::class);
        $diagnostics->method('analyze')->willReturn(new LayoutAnalysis(new DiagnosticsReport([]), []));

        $pipeline = new MutationPipeline(
            $diagnostics,
            new ContextConsumerMirror(),
            new DefaultMappingSeeder($this->types(), $this->inspector()),
            $this->rootAssociationResolver(),
            new MappingAssociationResolver($this->candidates(), $this->bindingRegistry(), new RootAssociationPathRule()),
        );

        return $pipeline->run($mutation, $tree, null)->layout;
    }

    private function replace(string $elementId, string $newType): ReplaceElement
    {
        return new ReplaceElement($this->types(), $elementId, $newType, $this->bindingRegistry(), $this->bindingApplicator(), $this->inspector());
    }

    private function mappedElement(string $id, string $type): StoredElement
    {
        return new StoredElement($id, $type, contextDefinitions: new ContextDefinitions([], [
            'media' => new ContextConsumer(ContextType::Single, false, scope: ConsumerScope::Root, source: MappingSourceReference::root('product', 'cover')),
        ]));
    }

    private function types(): AbstractContentSystemElementTypeRegistry
    {
        $media = new PropertySpecification('media', new PropertyType(MediaEntity::class, false, null, null), false, 'Media', 'Media', null, true, false, MappingSourceReference::root('product', 'cover'));
        $plainMedia = new PropertySpecification('media', new PropertyType(MediaEntity::class, false, null, null), false, 'Media', 'Media', null, true, false, MappingSourceReference::root('product', 'plainMedia'));
        $product = new PropertySpecification('product', new PropertyType(ProductEntity::class, false, null, null), false, 'Product', 'Product', null, true, false, MappingSourceReference::root('product'));
        $body = new PropertySpecification('body', new PropertyType('string', false, null, null), false, 'Body', 'Body', null, false, true);
        $specifications = [
            self::ENTITY_TYPE => new ContentSystemElementTypeSpecification(self::ENTITY_TYPE, 'Entity', 'Entity element', null, null, new CopilotSpecification('', []), ['product' => $product], []),
            self::TEXT_TYPE => new ContentSystemElementTypeSpecification(self::TEXT_TYPE, 'Text', 'Text element', null, null, new CopilotSpecification('', []), ['body' => $body], []),
            self::MEDIA_TYPE => new ContentSystemElementTypeSpecification(self::MEDIA_TYPE, 'Media', 'Media element', null, null, new CopilotSpecification('', []), ['media' => $media], []),
            self::PLAIN_TYPE => new ContentSystemElementTypeSpecification(self::PLAIN_TYPE, 'Plain', 'Plain element', null, null, new CopilotSpecification('', []), [], []),
            self::PLAIN_MEDIA_TYPE => new ContentSystemElementTypeSpecification(self::PLAIN_MEDIA_TYPE, 'Plain media', 'Plain media element', null, null, new CopilotSpecification('', []), ['media' => $plainMedia], []),
        ];

        $types = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $types->method('has')->willReturnCallback(static fn (string $type): bool => isset($specifications[$type]));
        $types->method('get')->willReturnCallback(static fn (string $type): ContentSystemElementTypeSpecification => $specifications[$type]);

        return $types;
    }

    private function inspector(): StoredMappingInspector
    {
        return MappingTestFactory::inspector($this->types(), $this->candidates());
    }

    private function candidates(): AbstractContentSystemMappingCandidateRegistry
    {
        $candidates = [];
        foreach (['product.cover' => ['cover.media'], 'product.plainMedia' => [], 'product.brokenMedia' => ['vendor']] as $path => $associations) {
            $candidates[$path] = new MappingCandidate($path, 'label', 'description', 'media', MediaEntity::class, associations: $associations);
        }

        $candidates['product'] = new MappingCandidate('product', 'label', 'description', 'product', ProductEntity::class, source: MappingSourceReference::root('product'));

        $registry = static::createStub(AbstractContentSystemMappingCandidateRegistry::class);
        $registry->method('forRootSource')->willReturnCallback(static fn (string $rootSource): array => $rootSource === 'product' ? $candidates : []);

        return $registry;
    }

    private function bindingRegistry(): AbstractContentSystemBindingSpecificationRegistry
    {
        $default = new BindingSpecification(
            self::ENTITY_TYPE,
            self::ENTITY_TYPE,
            'Default',
            ['product' => new LoaderBinding('entity', ['entity' => 'product', 'property' => 'productId', 'associations' => ['manufacturer']])],
            [],
            'core',
        );

        $registry = static::createStub(AbstractContentSystemBindingSpecificationRegistry::class);
        $registry->method('all')->willReturn([$default->qualifiedId() => $default]);

        return $registry;
    }

    private function bindingApplicator(): BindingApplicator
    {
        return new BindingApplicator(static::createStub(DataLoaderConfigSerializerProvider::class), $this->types());
    }

    private function rootAssociationResolver(): RootAssociationResolver
    {
        $salesChannelDefinitions = static::createStub(SalesChannelDefinitionInstanceRegistry::class);
        $salesChannelDefinitions->method('has')->willReturn(false);

        return new RootAssociationResolver(
            new RootSourceRegistry(
                entityTypes: ['product'],
                sectionSources: new ServiceLocator([]),
                noneSource: new NoneSpecificationSource(),
                entitySources: [],
            ),
            new StaticDefinitionInstanceRegistry(
                [ProductDefinition::class, ProductMediaDefinition::class, MediaDefinition::class, ProductManufacturerDefinition::class],
                static::createStub(ValidatorInterface::class),
                static::createStub(EntityWriteGatewayInterface::class),
            ),
            $salesChannelDefinitions,
        );
    }
}
