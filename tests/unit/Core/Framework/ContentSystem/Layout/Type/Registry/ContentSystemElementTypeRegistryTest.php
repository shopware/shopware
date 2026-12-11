<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Registry;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Loader\AbstractContentSystemElementTypeLoader;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\CopilotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\SlotDefaultContentReferenceValidator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Test\Stub\ContentSystem\ContentSystemElementTypeSpecificationBuilder;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentSystemElementTypeRegistry::class)]
class ContentSystemElementTypeRegistryTest extends TestCase
{
    #[TestDox('aggregates specifications from multiple loaders')]
    public function testAllAggregatesFromMultipleLoaders(): void
    {
        $specA = $this->createSpec('Sw:Content:Text', 'Text', 'core');
        $specB = $this->createSpec('App:Demo:Hero', 'Hero', 'plugin:Demo');

        $loaderA = static::createStub(AbstractContentSystemElementTypeLoader::class);
        $loaderA->method('load')->willReturn([$specA]);

        $loaderB = static::createStub(AbstractContentSystemElementTypeLoader::class);
        $loaderB->method('load')->willReturn([$specB]);

        $registry = new ContentSystemElementTypeRegistry([$loaderA, $loaderB], new SlotDefaultContentReferenceValidator(), new NullLogger());

        $all = $registry->all();
        static::assertCount(2, $all);
        static::assertArrayHasKey('Sw:Content:Text', $all);
        static::assertArrayHasKey('App:Demo:Hero', $all);
    }

    #[TestDox('returns empty array when no loaders are registered')]
    public function testAllReturnsEmptyArrayWithNoLoaders(): void
    {
        $registry = new ContentSystemElementTypeRegistry([], new SlotDefaultContentReferenceValidator(), new NullLogger());

        static::assertSame([], $registry->all());
    }

    #[TestDox('returns true for a registered type')]
    public function testHasReturnsTrueForRegisteredType(): void
    {
        $loader = static::createStub(AbstractContentSystemElementTypeLoader::class);
        $loader->method('load')->willReturn([$this->createSpec('Sw:Content:Text', 'Text')]);

        $registry = new ContentSystemElementTypeRegistry([$loader], new SlotDefaultContentReferenceValidator(), new NullLogger());

        static::assertTrue($registry->has('Sw:Content:Text'));
    }

    #[TestDox('returns false for an unknown type')]
    public function testHasReturnsFalseForUnknownType(): void
    {
        $registry = new ContentSystemElementTypeRegistry([], new SlotDefaultContentReferenceValidator(), new NullLogger());

        static::assertFalse($registry->has('Sw:Unknown:Type'));
    }

    #[TestDox('returns the specification for a registered type')]
    public function testGetReturnsSpecificationForRegisteredType(): void
    {
        $spec = $this->createSpec('Sw:Content:Text', 'Text');

        $loader = static::createStub(AbstractContentSystemElementTypeLoader::class);
        $loader->method('load')->willReturn([$spec]);

        $registry = new ContentSystemElementTypeRegistry([$loader], new SlotDefaultContentReferenceValidator(), new NullLogger());

        static::assertSame($spec, $registry->get('Sw:Content:Text'));
    }

    #[TestDox('throws DecorationPatternException when calling getDecorated')]
    public function testGetDecoratedThrowsDecorationPatternException(): void
    {
        $registry = new ContentSystemElementTypeRegistry([], new SlotDefaultContentReferenceValidator(), new NullLogger());

        $this->expectExceptionObject(new DecorationPatternException(ContentSystemElementTypeRegistry::class));
        $registry->getDecorated();
    }

    #[TestDox('throws for unknown type on get')]
    public function testGetThrowsForUnknownType(): void
    {
        $registry = new ContentSystemElementTypeRegistry([], new SlotDefaultContentReferenceValidator(), new NullLogger());

        $this->expectExceptionObject(ContentSystemException::elementTypeNotFound('Sw:Unknown:Type'));
        $registry->get('Sw:Unknown:Type');
    }

    #[TestDox('throws when two loaders register the same type name')]
    public function testCrossLoaderDuplicateThrowsWithSourceLabels(): void
    {
        $specA = $this->createSpec('Sw:Content:Text', 'Text', 'core');
        $specB = $this->createSpec('Sw:Content:Text', 'Text Dupe', 'plugin:MyPlugin');

        $loaderA = static::createStub(AbstractContentSystemElementTypeLoader::class);
        $loaderA->method('load')->willReturn([$specA]);

        $loaderB = static::createStub(AbstractContentSystemElementTypeLoader::class);
        $loaderB->method('load')->willReturn([$specB]);

        $registry = new ContentSystemElementTypeRegistry([$loaderA, $loaderB], new SlotDefaultContentReferenceValidator(), new NullLogger());

        $this->expectExceptionObject(
            ContentSystemException::elementTypeDuplicate('Sw:Content:Text', 'core', 'plugin:MyPlugin')
        );
        $registry->all();
    }

    #[TestDox('accepts default content whose components, properties and slots every loaded type declares')]
    public function testAcceptsResolvableDefaultContent(): void
    {
        $registry = $this->registryOf([$this->listing([['component' => 'Sw:Product:Card']]), $this->card()]);

        static::assertSame(['Sw:Product:Listing', 'Sw:Product:Card'], array_keys($registry->all()));
        static::assertSame([['component' => 'Sw:Product:Card']], $registry->get('Sw:Product:Listing')->slots()[0]->defaultContent());
    }

    #[TestDox('fails the load on unresolvable default content of a core or bundle type')]
    #[DataProvider('shippedSources')]
    public function testFailsTheLoadOnUnresolvableDefaultContentOfAShippedType(string $source): void
    {
        $this->expectExceptionObject(ContentSystemException::elementTypeLoadFailed(
            $source,
            'The default content of slot "product-card" of "Sw:Product:Listing" is invalid: component "Sw:Product:Box" is not registered',
        ));

        $this->registryOf([$this->listing([['component' => 'Sw:Product:Box']], $source), $this->card()])->all();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function shippedSources(): iterable
    {
        yield 'core' => ['core'];
        yield 'bundle' => ['bundle:Storefront'];
    }

    #[TestDox('drops and logs the unresolvable default content of an app or plugin type, which another extension\'s lifecycle can break, and keeps the type')]
    #[DataProvider('extensionSources')]
    public function testDropsAndLogsUnresolvableDefaultContentOfAnExtensionType(string $source): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            static::stringContains('dropped the default content'),
            [
                'slot' => 'product-card',
                'type' => 'Sw:Product:Listing',
                'source' => $source,
                'reason' => 'The default content of slot "product-card" of "Sw:Product:Listing" is invalid: component "Sw:Product:Box" is not registered',
            ],
        );

        $types = $this->registryOf([$this->listing([['component' => 'Sw:Product:Box']], $source), $this->card()], $logger)->all();

        static::assertSame([], $types['Sw:Product:Listing']->slots()[0]->defaultContent());
        static::assertSame($source, $types['Sw:Product:Listing']->source());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function extensionSources(): iterable
    {
        yield 'app' => ['app:Swag'];
        yield 'plugin' => ['plugin:Swag'];
    }

    #[TestDox('breaks a cycle through an app or plugin type by dropping that type\'s default content only')]
    #[DataProvider('extensionSources')]
    public function testBreaksACycleThroughAnExtensionTypeAtTheExtensionType(string $source): void
    {
        $container = ContentSystemElementTypeSpecificationBuilder::create('Swag:Container')
            ->source($source)
            ->slot(new SlotSpecification('content', null, [], '', null, [['component' => 'Sw:Product:Listing']]))
            ->build();

        $types = $this->registryOf([$this->listing([['component' => 'Swag:Container']]), $container])->all();

        static::assertSame([['component' => 'Swag:Container']], $types['Sw:Product:Listing']->slots()[0]->defaultContent());
        static::assertSame([], $types['Swag:Container']->slots()[0]->defaultContent());
    }

    #[TestDox('fails the load on a cycle through core and bundle types alone')]
    public function testFailsTheLoadOnACycleWithoutAnExtensionType(): void
    {
        $this->expectExceptionObject(ContentSystemException::elementTypeLoadFailed(
            '',
            'Default content scaffolds without end: Sw:Product:Listing -> Sw:Product:Listing',
        ));

        $this->registryOf([$this->listing([['component' => 'Sw:Product:Listing']])])->all();
    }

    /**
     * @param list<array<string, mixed>> $defaultContent
     */
    private function listing(array $defaultContent, string $source = ''): ContentSystemElementTypeSpecification
    {
        /** @var list<array{component: string}> $defaultContent */
        return ContentSystemElementTypeSpecificationBuilder::create('Sw:Product:Listing')
            ->source($source)
            ->slot(new SlotSpecification('product-card', null, [], '', null, $defaultContent))
            ->build();
    }

    private function card(): ContentSystemElementTypeSpecification
    {
        return ContentSystemElementTypeSpecificationBuilder::create('Sw:Product:Card')->build();
    }

    /**
     * @param list<ContentSystemElementTypeSpecification> $specifications
     */
    private function registryOf(array $specifications, LoggerInterface $logger = new NullLogger()): ContentSystemElementTypeRegistry
    {
        $loader = static::createStub(AbstractContentSystemElementTypeLoader::class);
        $loader->method('load')->willReturn($specifications);

        return new ContentSystemElementTypeRegistry([$loader], new SlotDefaultContentReferenceValidator(), $logger);
    }

    private function createSpec(string $name, string $label, string $source = 'test'): ContentSystemElementTypeSpecification
    {
        return new ContentSystemElementTypeSpecification(
            $name,
            $label,
            '',
            null,
            null,
            new CopilotSpecification('', []),
            [],
            [],
            $source,
        );
    }
}
