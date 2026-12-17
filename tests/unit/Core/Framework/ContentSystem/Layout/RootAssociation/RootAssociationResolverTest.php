<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\RootAssociation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductProperty\ProductPropertyDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductDefinition;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionDefinition;
use Shopware\Core\Content\Property\PropertyGroupDefinition;
use Shopware\Core\Framework\ContentSystem\Adapter\NoneSpecificationSource;
use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationResolver;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(RootAssociationResolver::class)]
class RootAssociationResolverTest extends TestCase
{
    #[DataProvider('resolvingPathProvider')]
    #[TestDox('resolves $_dataName against the product definition')]
    public function testResolvesAnAssociationPath(string $path): void
    {
        static::assertSame([], $this->resolver(salesChannel: false)->unresolvable('product', [$path]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function resolvingPathProvider(): iterable
    {
        yield 'a one-segment association' => ['manufacturer'];
        yield 'a nested association' => ['manufacturer.media'];
        yield 'a many-to-many association continuing at its target' => ['properties.group'];
    }

    #[DataProvider('unresolvablePathProvider')]
    #[TestDox('reports $_dataName as unresolvable')]
    public function testReportsAPathThatDoesNotNameAnAssociation(string $path): void
    {
        static::assertSame([$path], $this->resolver(salesChannel: false)->unresolvable('product', [$path]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unresolvablePathProvider(): iterable
    {
        yield 'an unknown segment' => ['vendor'];
        yield 'a scalar field' => ['name'];
        yield 'a scalar field behind an association' => ['manufacturer.name'];
        yield 'a many-to-many association continuing at its mapping definition' => ['properties.product'];
    }

    #[TestDox('keeps the given order of the unresolvable paths and drops the resolving ones')]
    public function testReturnsOnlyTheUnresolvablePathsInOrder(): void
    {
        static::assertSame(
            ['vendor', 'name'],
            $this->resolver(salesChannel: false)->unresolvable('product', ['vendor', 'manufacturer', 'name']),
        );
    }

    #[TestDox('walks the sales-channel definition when one is registered for the root source')]
    public function testWalksTheSalesChannelDefinitionWhenRegistered(): void
    {
        static::assertSame([], $this->resolver(salesChannel: true)->unresolvable('product', ['seoCategory']));
        static::assertSame(['seoCategory'], $this->resolver(salesChannel: false)->unresolvable('product', ['seoCategory']));
    }

    #[DataProvider('nonEntityRootSourceProvider')]
    #[TestDox('reports every path as unresolvable for $_dataName')]
    public function testReportsEveryPathForARootSourceWithoutAnEntity(?string $rootSource): void
    {
        static::assertSame(
            ['manufacturer', 'manufacturer.media'],
            $this->resolver(salesChannel: false)->unresolvable($rootSource, ['manufacturer', 'manufacturer.media']),
        );
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function nonEntityRootSourceProvider(): iterable
    {
        yield 'the none root source' => ['none'];
        yield 'a section root source' => ['header'];
        yield 'a root source no registry knows' => ['blog_post'];
        yield 'a missing root source' => [null];
    }

    private function resolver(bool $salesChannel): RootAssociationResolver
    {
        $rootSources = new RootSourceRegistry(
            entityTypes: ['product'],
            sectionSources: new ServiceLocator(['header' => static fn (): NoneSpecificationSource => new NoneSpecificationSource()]),
            noneSource: new NoneSpecificationSource(),
            entitySources: [],
        );

        $salesChannelDefinitions = static::createStub(SalesChannelDefinitionInstanceRegistry::class);
        $salesChannelDefinitions->method('has')->willReturnCallback(static fn (string $entity): bool => $salesChannel && $entity === 'product');
        $salesChannelDefinitions->method('getByEntityName')->willReturn(
            $this->definitions([SalesChannelProductDefinition::class, CategoryDefinition::class])->getByEntityName('product')
        );

        return new RootAssociationResolver(
            $rootSources,
            $this->definitions([
                ProductDefinition::class,
                ProductManufacturerDefinition::class,
                MediaDefinition::class,
                PropertyGroupOptionDefinition::class,
                PropertyGroupDefinition::class,
                ProductPropertyDefinition::class,
            ]),
            $salesChannelDefinitions,
        );
    }

    /**
     * @param list<class-string<EntityDefinition>> $definitions
     */
    private function definitions(array $definitions): StaticDefinitionInstanceRegistry
    {
        return new StaticDefinitionInstanceRegistry(
            $definitions,
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );
    }
}
