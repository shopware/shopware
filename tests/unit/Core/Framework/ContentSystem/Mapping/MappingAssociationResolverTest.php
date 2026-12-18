<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Mapping;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Binding\RootSourceConfigMap;
use Shopware\Core\Framework\ContentSystem\Binding\Specification\BindingSpecification;
use Shopware\Core\Framework\ContentSystem\Binding\Specification\LoaderBinding;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingAssociationResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingCandidate;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\AbstractContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(MappingAssociationResolver::class)]
class MappingAssociationResolverTest extends TestCase
{
    private const COMPONENT = 'Sw:Product:Teaser';

    #[TestDox('answers the associations the mapped candidate declares')]
    public function testAnswersTheCandidateAssociations(): void
    {
        $resolver = $this->resolver([$this->candidate('product.manufacturer', ['manufacturer', 'manufacturer.media'])], []);

        static::assertSame(
            ['manufacturer', 'manufacturer.media'],
            $resolver->forWholeFieldMapping(self::COMPONENT, 'title', MappingSourceReference::fromRootPath('product.manufacturer'), 'product'),
        );
    }

    #[TestDox('adds the default specification associations for a whole-entity root mapping of the entity the default is wired to')]
    public function testAddsTheDefaultSpecificationAssociationsForAWholeEntityMapping(): void
    {
        $resolver = $this->resolver(
            [$this->candidate('product', ['cover'], MappingSourceReference::root('product'))],
            [$this->default(['product' => new LoaderBinding('entity', ['entity' => 'product', 'property' => 'productId', 'associations' => ['manufacturer']])])],
        );

        static::assertSame(['cover', 'manufacturer'], $resolver->forWholeFieldMapping(self::COMPONENT, 'product', MappingSourceReference::root('product'), 'product'));
    }

    #[TestDox('adds nothing from the default specification when the mapped entity is not the one its entry is wired to')]
    public function testAddsNothingForAnotherEntity(): void
    {
        $resolver = $this->resolver(
            [$this->candidate('category', [], MappingSourceReference::root('category'))],
            [$this->default(['product' => new LoaderBinding('entity', ['entity' => 'product', 'property' => 'productId', 'associations' => ['manufacturer']])])],
        );

        static::assertSame([], $resolver->forWholeFieldMapping(self::COMPONENT, 'product', MappingSourceReference::root('category'), 'category'));
    }

    #[TestDox('adds nothing from the default specification for a root mapping with a path')]
    public function testAddsNothingForAMemberPath(): void
    {
        $resolver = $this->resolver(
            [$this->candidate('product.manufacturer', [])],
            [$this->default(['product' => new LoaderBinding('entity', ['entity' => 'product', 'property' => 'productId', 'associations' => ['manufacturer']])])],
        );

        static::assertSame([], $resolver->forWholeFieldMapping(self::COMPONENT, 'product', MappingSourceReference::fromRootPath('product.manufacturer'), 'product'));
    }

    #[TestDox('keeps the first occurrence of each path, candidate associations first')]
    public function testDeduplicatesKeepingTheFirstOccurrence(): void
    {
        $resolver = $this->resolver(
            [$this->candidate('product', ['manufacturer', 'cover'], MappingSourceReference::root('product'))],
            [$this->default(['product' => new LoaderBinding('entity', ['entity' => 'product', 'property' => 'productId', 'associations' => ['media', 'manufacturer']])])],
        );

        static::assertSame(['manufacturer', 'cover', 'media'], $resolver->forWholeFieldMapping(self::COMPONENT, 'product', MappingSourceReference::root('product'), 'product'));
    }

    #[TestDox('adds nothing for a property the default specification does not resolve, or a type without a default')]
    public function testAddsNothingWithoutADefaultEntry(): void
    {
        $candidates = [$this->candidate('product', ['cover'], MappingSourceReference::root('product'))];
        $withOtherProperty = $this->resolver($candidates, [$this->default(['media' => new LoaderBinding('entity', ['entity' => 'product', 'property' => 'productId', 'associations' => ['manufacturer']])])]);
        $withoutDefault = $this->resolver($candidates, []);

        static::assertSame(['cover'], $withOtherProperty->forWholeFieldMapping(self::COMPONENT, 'product', MappingSourceReference::root('product'), 'product'));
        static::assertSame(['cover'], $withoutDefault->forWholeFieldMapping(self::COMPONENT, 'product', MappingSourceReference::root('product'), 'product'));
    }

    #[TestDox('adds nothing for a default entry that declares no associations')]
    public function testAddsNothingForAnEntryWithoutAssociations(): void
    {
        $resolver = $this->resolver(
            [$this->candidate('product', [], MappingSourceReference::root('product'))],
            [$this->default(['product' => new LoaderBinding('entity', ['entity' => 'product', 'property' => 'productId'])])],
        );

        static::assertSame([], $resolver->forWholeFieldMapping(self::COMPONENT, 'product', MappingSourceReference::root('product'), 'product'));
    }

    #[TestDox('reads a root-source-scoped entry for the mapping root source')]
    public function testReadsAScopedEntryForTheRootSource(): void
    {
        $resolver = $this->resolver(
            [$this->candidate('product', [], MappingSourceReference::root('product'))],
            [$this->default(['product' => new LoaderBinding('entity', [
                'entity' => 'product',
                'property' => 'productId',
                'associations' => [RootSourceConfigMap::MARKER => ['product' => ['manufacturer'], 'category' => ['media']]],
            ])])],
        );

        static::assertSame(['manufacturer'], $resolver->forWholeFieldMapping(self::COMPONENT, 'product', MappingSourceReference::root('product'), 'product'));
    }

    #[TestDox('refuses a source the root source catalogue does not offer')]
    public function testRefusesAnUncataloguedSource(): void
    {
        $resolver = $this->resolver([], []);

        $this->expectExceptionObject(ContentSystemException::unknownMappingPath('product.manufacturer', 'product'));

        $resolver->forWholeFieldMapping(self::COMPONENT, 'title', MappingSourceReference::fromRootPath('product.manufacturer'), 'product');
    }

    #[TestDox('refuses a type with more than one default specification')]
    public function testRefusesAnAmbiguousDefault(): void
    {
        $binding = ['product' => new LoaderBinding('entity', ['entity' => 'product', 'property' => 'productId'])];
        $resolver = $this->resolver(
            [$this->candidate('product', [], MappingSourceReference::root('product'))],
            [$this->default($binding, 'core'), $this->default($binding, 'app')],
        );

        $this->expectExceptionObject(ContentSystemException::bindingSpecificationDefaultAmbiguous(self::COMPONENT, ['core:' . self::COMPONENT, 'app:' . self::COMPONENT]));

        $resolver->forWholeFieldMapping(self::COMPONENT, 'product', MappingSourceReference::root('product'), 'product');
    }

    #[DataProvider('malformedDefaultAssociationsProvider')]
    #[TestDox('refuses a default entry whose associations are not a list of association paths: $_dataName')]
    public function testRefusesMalformedDefaultAssociations(mixed $associations, string $actualType): void
    {
        $resolver = $this->resolver(
            [$this->candidate('product', [], MappingSourceReference::root('product'))],
            [$this->default(['product' => new LoaderBinding('entity', ['entity' => 'product', 'property' => 'productId', 'associations' => $associations])])],
        );

        $this->expectExceptionObject(ContentSystemException::invalidFieldValueType('associations', 'list of association paths', $actualType));

        $resolver->forWholeFieldMapping(self::COMPONENT, 'product', MappingSourceReference::root('product'), 'product');
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function malformedDefaultAssociationsProvider(): iterable
    {
        yield 'a string instead of a list' => ['manufacturer', 'string'];
        yield 'a non-string entry' => [['manufacturer', 3], 'array'];
        yield 'an empty path' => [[''], 'array'];
        yield 'an empty segment' => [['manufacturer..media'], 'array'];
        yield 'a leading dot' => [['.manufacturer'], 'array'];
    }

    /**
     * @param list<string> $associations
     */
    private function candidate(string $path, array $associations, ?MappingSourceReference $source = null): MappingCandidate
    {
        return new MappingCandidate($path, 'label', 'description', 'basic', 'string', source: $source, associations: $associations);
    }

    /**
     * @param array<string, LoaderBinding> $resolves
     */
    private function default(array $resolves, string $source = 'core'): BindingSpecification
    {
        return new BindingSpecification(self::COMPONENT, self::COMPONENT, 'Default', $resolves, [], $source);
    }

    /**
     * @param list<MappingCandidate> $candidates
     * @param list<BindingSpecification> $specifications
     */
    private function resolver(array $candidates, array $specifications): MappingAssociationResolver
    {
        $candidateRegistry = static::createStub(AbstractContentSystemMappingCandidateRegistry::class);
        $candidateRegistry->method('forRootSource')->willReturn(array_combine(
            array_map(static fn (MappingCandidate $candidate): string => $candidate->source->displayName(), $candidates),
            $candidates,
        ));

        $keyed = [];
        foreach ($specifications as $specification) {
            $keyed[$specification->qualifiedId()] = $specification;
        }
        $bindingRegistry = static::createStub(AbstractContentSystemBindingSpecificationRegistry::class);
        $bindingRegistry->method('all')->willReturn($keyed);

        return new MappingAssociationResolver($candidateRegistry, $bindingRegistry, new RootAssociationPathRule());
    }
}
