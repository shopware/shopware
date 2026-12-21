<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Content\Cms\Migration\CmsElementConverter;
use Shopware\Core\Content\Cms\Migration\CmsMigrationNode;
use Shopware\Core\Content\Cms\Migration\CmsSlotSource;
use Shopware\Core\Content\Cms\Migration\Mapping\AbstractCmsMigrationMappingLoader;
use Shopware\Core\Content\Cms\Migration\Mapping\AbstractCmsMigrationMappingNode;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingRegistry;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingSerializer;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\AbstractContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Specification\ContentSystemLayoutPresetSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\CopilotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertySpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertyType;
use Shopware\Core\Framework\ContentSystem\Layout\Type\StoredSchemaResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingTokenParser;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingCandidate;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingConsumers;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingTypeCompatibility;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\AbstractContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\ContentSystem\Mapping\StoredMappingInspector;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\ContentSystem\ContentSystemElementTypeSpecificationBuilder;
use Symfony\Component\Yaml\Yaml;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsElementConverter::class)]
class CmsElementConverterTest extends TestCase
{
    private const GERMAN = '0191c9a1c6a2727e8d6a4b0c4e1d5c01';
    private const FRENCH = '0191c9a1c6a2727e8d6a4b0c4e1d5c02';

    public function testFailsForAnElementWithoutMapping(): void
    {
        $this->expectExceptionObject(CmsException::migrationElementNotMapped('acme-unknown'));

        $this->converter([])->convertSlot($this->source('acme-unknown', []), 'category');
    }

    public function testFailsForAMappingNamingAnElementTypeOrPresetThatIsNotRegistered(): void
    {
        $converter = $this->converter([
            'acme-widget' => [['component' => 'Acme:Widget']],
            'acme-bundle' => [['preset' => 'Acme:Bundle']],
        ]);

        foreach (['acme-widget', 'acme-bundle'] as $type) {
            try {
                $converter->convertSlot($this->source($type, []), 'category');
                static::fail('A mapping naming something unregistered must fail the migration.');
            } catch (CmsException $exception) {
                static::assertEquals(CmsException::migrationElementNotMapped($type), $exception);
            }
        }
    }

    public function testInsertsTheElementsOfAPresetUnderNewIds(): void
    {
        $converter = $this->converter(['acme-buy-box' => [['preset' => 'Sw:BuyBox']]]);

        $nodes = $converter->convertSlot($this->source('acme-buy-box', []), 'product');

        static::assertCount(1, $nodes);
        static::assertSame('Sw:Grid:Container', $nodes[0]->component);
        static::assertNotSame('preset-container', $nodes[0]->id);
        static::assertSame(['Sw:Content:Text'], array_map(static fn (CmsMigrationNode $node): string => $node->component, $nodes[0]->slots['content']));
    }

    public function testConvertsStaticValues(): void
    {
        $converter = $this->converter(['acme-text' => [[
            'component' => 'Sw:Content:Text',
            'properties' => [
                'text' => ['config' => 'content'],
                'tag' => ['config' => 'tag', 'map' => ['h2' => 'heading']],
                'size' => ['config' => 'size', 'default' => 'md'],
                'items' => ['config' => 'sliderItems.*.mediaId'],
                'align' => 'center',
                'placement' => ['block' => 'sectionPosition', 'map' => ['sidebar' => 'narrow']],
            ],
            'style' => ['display' => ['xs' => false]],
            'acceptsContext' => ['product' => ['type' => 'single', 'required' => false, 'scope' => 'root']],
        ]]]);
        $source = new CmsSlotSource('acme-text', [
            Defaults::LANGUAGE_SYSTEM => [
                'content' => ['source' => 'static', 'value' => 'Hello'],
                'tag' => ['source' => 'static', 'value' => 'h2'],
                'sliderItems' => ['source' => 'static', 'value' => [['mediaId' => 'a'], ['mediaId' => ''], ['mediaId' => 'b']]],
            ],
            self::GERMAN => ['content' => ['source' => 'static', 'value' => '']],
            self::FRENCH => [],
        ], 'sidebar');

        $node = $converter->convertSlot($source, 'category')[0];

        static::assertSame([
            'text' => [Defaults::LANGUAGE_SYSTEM => 'Hello', self::GERMAN => ''],
            'tag' => 'heading',
            'size' => 'md',
            'items' => ['a', 'b'],
            'align' => 'center',
            'placement' => 'narrow',
        ], $node->properties);
        static::assertSame(['display' => ['xs' => false]], $node->style);
        static::assertSame(['product' => ['type' => 'single', 'required' => false, 'scope' => 'root']], $node->acceptsContext);
    }

    public function testConvertsMappedValuesIntoInlineTokens(): void
    {
        $converter = $this->converter(['acme-text' => [[
            'component' => 'Sw:Content:Text',
            'properties' => ['text' => ['config' => 'content', 'mappedFormat' => '<h1>%s</h1>']],
        ]]]);
        $source = new CmsSlotSource('acme-text', [
            Defaults::LANGUAGE_SYSTEM => ['content' => ['source' => 'mapped', 'value' => 'landingPage.name']],
            self::GERMAN => ['content' => ['source' => 'mapped', 'value' => 'landingPage.secret']],
            self::FRENCH => ['content' => ['source' => 'mapped', 'value' => '']],
        ]);

        $node = $converter->convertSlot($source, 'landing_page')[0];

        static::assertSame(['text' => [Defaults::LANGUAGE_SYSTEM => '<h1>{{map:landing_page.name}}</h1>']], $node->properties);
    }

    public function testConvertsAMappedValueIntoAMappingConsumer(): void
    {
        $converter = $this->converter(['acme-image' => [[
            'component' => 'Sw:Media:Image',
            'properties' => ['media' => ['config' => 'media']],
        ]]]);

        $mapped = $converter->convertSlot($this->source('acme-image', ['media' => ['source' => 'mapped', 'value' => 'category.media']]), 'category')[0];
        $unknown = $converter->convertSlot($this->source('acme-image', ['media' => ['source' => 'mapped', 'value' => 'category.unknown']]), 'category')[0];

        static::assertSame([], $mapped->properties);
        static::assertSame('root', $mapped->acceptsContext['media']['scope']);
        static::assertFalse($mapped->acceptsContext['media']['required']);
        static::assertSame(MappingSourceReference::root('category', 'media')->jsonSerialize(), $mapped->acceptsContext['media']['source']);
        static::assertSame([], $unknown->acceptsContext);
    }

    public function testRejectsAMapToNamingNoMappablePropertyWithItsPosition(): void
    {
        $converter = $this->converter(['acme-image' => [[
            'component' => 'Sw:Media:Image',
            'properties' => ['media' => ['config' => 'media', 'mapTo' => 'medias']],
        ]]]);

        $this->expectExceptionObject(CmsException::migrationInvalidMapping(
            'mapping of the CMS element "acme-image"',
            'layout.0.properties.media.mapTo',
            '"Sw:Media:Image" has no mappable property "medias", mappable are: media',
        ));

        $converter->convertSlot($this->source('acme-image', []), 'category');
    }

    public function testMapsABooleanByTheTrueOrFalseKeyOfItsMap(): void
    {
        $converter = $this->converter(['acme-text' => [[
            'component' => 'Sw:Content:Text',
            'properties' => ['tag' => ['config' => 'bold', 'map' => Yaml::parse('{ \'true\': strong, \'false\': span }')]],
        ]]]);

        $bold = $converter->convertSlot($this->source('acme-text', ['bold' => ['source' => 'static', 'value' => true]]), 'category')[0];
        $plain = $converter->convertSlot($this->source('acme-text', ['bold' => ['source' => 'static', 'value' => false]]), 'category')[0];

        static::assertSame('strong', $bold->properties['tag']);
        static::assertSame('span', $plain->properties['tag']);
    }

    public function testMapsATranslatablePropertyAsAWholeFieldByTheSystemLanguage(): void
    {
        $converter = $this->converter(['acme-banner' => [[
            'component' => 'Sw:Media:Banner',
            'properties' => ['media' => ['config' => 'media']],
        ]]]);
        $source = new CmsSlotSource('acme-banner', [
            self::GERMAN => ['media' => ['source' => 'mapped', 'value' => 'category.banner']],
            Defaults::LANGUAGE_SYSTEM => ['media' => ['source' => 'mapped', 'value' => 'category.media']],
            self::FRENCH => ['media' => ['source' => 'mapped', 'value' => 'category.banner']],
        ]);

        $node = $converter->convertSlot($source, 'category')[0];

        static::assertSame(MappingSourceReference::root('category', 'media')->jsonSerialize(), $node->acceptsContext['media']['source']);
    }

    public function testConvertsTheChildrenOfANode(): void
    {
        $converter = $this->converter(['acme-box' => [[
            'component' => 'Sw:Grid:Container',
            'slots' => ['content' => [['component' => 'Sw:Content:Text', 'properties' => ['text' => ['config' => 'content']]]]],
        ]]]);

        $node = $converter->convertSlot($this->source('acme-box', ['content' => ['source' => 'static', 'value' => 'Hello']]), 'category')[0];

        static::assertSame([Defaults::LANGUAGE_SYSTEM => 'Hello'], $node->slots['content'][0]->properties['text']);
    }

    public function testRejectsAPropertyTheElementTypeDoesNotHaveWithItsPosition(): void
    {
        $converter = $this->converter(['acme-box' => [[
            'component' => 'Sw:Grid:Container',
            'slots' => ['content' => [['component' => 'Sw:Content:Text', 'properties' => ['txt' => ['config' => 'content']]]]],
        ]]]);

        $this->expectExceptionObject(CmsException::migrationInvalidMapping(
            'mapping of the CMS element "acme-box"',
            'layout.0.slots.content.0.properties.txt',
            '"Sw:Content:Text" has no property "txt", allowed are: text, tag, size, items, align, placement',
        ));

        $converter->convertSlot($this->source('acme-box', []), 'category');
    }

    /**
     * @param array<string, list<array<string, mixed>>> $layouts the mapped nodes, keyed by the old element type
     */
    private function converter(array $layouts): CmsElementConverter
    {
        $serializer = new CmsMigrationMappingSerializer();
        $mappings = array_map(static fn (array $layout): array => $serializer->denormalize(['layout' => $layout]), $layouts);
        $loader = new class($mappings) extends AbstractCmsMigrationMappingLoader {
            /**
             * @param array<array-key, list<AbstractCmsMigrationMappingNode>> $mappings
             */
            public function __construct(private readonly array $mappings)
            {
            }

            public function load(): array
            {
                return $this->mappings;
            }
        };

        $presets = static::createStub(AbstractContentSystemLayoutPresetRegistry::class);
        $presets->method('has')->willReturnCallback(static fn (string $id): bool => $id === 'Sw:BuyBox');
        $presets->method('get')->willReturn(new ContentSystemLayoutPresetSpecification('Sw:BuyBox', 'Buy box', null, null, [[
            'id' => 'preset-container',
            'component' => 'Sw:Grid:Container',
            'slots' => ['content' => [['id' => 'preset-text', 'component' => 'Sw:Content:Text']]],
        ]]));

        $specs = [
            'Sw:Content:Text' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Content:Text')
                ->primitive('text', 'string', translatable: true, inlineMappable: true)
                ->primitive('tag', 'string')
                ->primitive('size', 'string')
                ->declared('items', 'array')
                ->primitive('align', 'string')
                ->primitive('placement', 'string')
                ->build(),
            'Sw:Media:Image' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Media:Image')
                ->reference('media', MediaEntity::class, mappable: true)
                ->build(),
            'Sw:Grid:Container' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Grid:Container')->build(),
            'Sw:Media:Banner' => new ContentSystemElementTypeSpecification('Sw:Media:Banner', 'Banner', '', null, null, new CopilotSpecification('', []), [
                'media' => new PropertySpecification('media', new PropertyType(MediaEntity::class, true, null, null), false, '', '', null, true),
            ], []),
        ];
        $types = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $types->method('has')->willReturnCallback(static fn (string $name): bool => isset($specs[$name]));
        $types->method('get')->willReturnCallback(static fn (string $name): ContentSystemElementTypeSpecification => $specs[$name]);

        $candidates = static::createStub(AbstractContentSystemMappingCandidateRegistry::class);
        $candidates->method('forRootSource')->willReturnCallback(static fn (string $rootSource): array => [
            'landing_page.name' => new MappingCandidate('landing_page.name', 'Name', '', 'basic', 'string'),
            'category.media' => new MappingCandidate('category.media', 'Media', '', 'media', MediaEntity::class),
            'category.banner' => new MappingCandidate('category.banner', 'Banner', '', 'media', MediaEntity::class),
        ]);

        return new CmsElementConverter(
            new CmsMigrationMappingRegistry([$loader]),
            $presets,
            $types,
            new StoredMappingInspector($types, $candidates, new MappingTypeCompatibility(), new MappingConsumers(), new InlineMappingTokenParser()),
            new StoredSchemaResolver(static::createStub(AbstractContentSystemBindingSpecificationRegistry::class), static::createStub(DataLoaderProvider::class)),
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private function source(string $type, array $config): CmsSlotSource
    {
        return new CmsSlotSource($type, [Defaults::LANGUAGE_SYSTEM => $config]);
    }
}
