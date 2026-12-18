<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Serialization;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Serialization\ElementTypeSpecificationSerializer;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\CopilotSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\ElementTypeSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\PropertySpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\SlotRepeatSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\SlotSpecificationDto;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Yaml\Yaml;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ElementTypeSpecificationSerializer::class)]
class ElementTypeSpecificationSerializerTest extends TestCase
{
    private ElementTypeSpecificationSerializer $serializer;

    protected function setUp(): void
    {
        $this->serializer = new ElementTypeSpecificationSerializer();
    }

    public function testArrayItemsSurviveSerializationAndIntrospection(): void
    {
        $raw = [
            'meta' => ['label' => 'Grid', 'description' => 'Grid.'],
            'properties' => [
                'areas' => [
                    'type' => 'array', 'title' => 'Areas', 'description' => 'Area rows.',
                    'items' => [
                        'type' => 'array', 'title' => 'Row', 'description' => 'Area row.',
                        'items' => ['type' => 'string', 'title' => 'Area', 'description' => 'Area ID.'],
                    ],
                ],
            ],
        ];

        $dto = $this->serializer->denormalize($raw);
        static::assertSame($raw['properties']['areas'], $this->serializer->normalize($dto)['properties']['areas']);
        $schema = $dto->properties['areas']->toPropertySpecification()->type()->toSchema();
        static::assertArrayHasKey('items', $schema);
        static::assertSame('array', $schema['items']['type']);
        static::assertSame('string', $schema['items']['items']['type']);
    }

    public function testObjectItemsSurviveJsonRoundTripAndIntrospection(): void
    {
        $raw = [
            'properties' => [
                'columns' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object', 'title' => 'Column', 'description' => 'A column.',
                        'properties' => [
                            'width' => ['type' => 'integer', 'title' => 'Width', 'description' => 'Column width.', 'default' => 1],
                        ],
                    ],
                ],
            ],
        ];
        $dto = $this->serializer->denormalize($raw);
        $json = json_encode($this->serializer->normalize($dto), \JSON_THROW_ON_ERROR);
        $restored = $this->serializer->denormalize(json_decode($json, true, 512, \JSON_THROW_ON_ERROR));
        $column = $restored->toContentSystemElementTypeSpecification('App:Grid', 'app:Demo')->toSchema()['properties']['columns'];
        static::assertArrayHasKey('items', $column);
        $items = $column['items'];

        static::assertSame('object', $items['type']);
        static::assertSame('Column', $items['title']);
        static::assertSame('A column.', $items['description']);
        static::assertSame('integer', $items['properties']['width']['type']);
        static::assertSame('Width', $items['properties']['width']['title']);
        static::assertSame(1, $items['properties']['width']['default']);
    }

    public function testSnippetReferencesSurviveAppPersistenceAndIntrospection(): void
    {
        $raw = [
            'meta' => ['label' => 'Image', 'description' => 'An image.', 'labelSnippet' => 'plugin.image.label'],
            'properties' => [
                'size' => [
                    'type' => 'object', 'title' => 'Size', 'description' => 'Image size.', 'titleSnippet' => 'plugin.image.size',
                    'properties' => [
                        'width' => ['type' => 'string', 'title' => 'Width', 'description' => 'Width.', 'titleSnippet' => 'plugin.image.width'],
                    ],
                    'adminUI' => ['helpText' => 'Help.', 'helpTextSnippet' => 'plugin.image.help'],
                ],
            ],
        ];
        $dto = $this->serializer->denormalize($raw);
        $persisted = json_encode($this->serializer->normalize($dto), \JSON_THROW_ON_ERROR);
        $restored = $this->serializer->denormalize(json_decode($persisted, true, 512, \JSON_THROW_ON_ERROR));
        $schema = $restored->toContentSystemElementTypeSpecification('Plugin:Image', 'plugin:Plugin')->toSchema();

        static::assertSame('Image', $schema['label']);
        static::assertArrayHasKey('labelSnippet', $schema);
        static::assertSame('plugin.image.label', $schema['labelSnippet']);
        $size = $schema['properties']['size'];
        static::assertSame('Size', $size['title']);
        static::assertArrayHasKey('titleSnippet', $size);
        static::assertSame('plugin.image.size', $size['titleSnippet']);
        static::assertIsArray($size['properties']);
        static::assertArrayHasKey('width', $size['properties']);
        static::assertSame('plugin.image.width', $size['properties']['width']['titleSnippet']);
        static::assertIsArray($size['adminUI']);
        static::assertArrayHasKey('helpTextSnippet', $size['adminUI']);
        static::assertSame('plugin.image.help', $size['adminUI']['helpTextSnippet']);
    }

    public function testSlotTitleAndSnippetsSurviveAppPersistenceAndIntrospection(): void
    {
        $raw = [
            'meta' => $this->buildMinimalMeta(),
            'slots' => [
                [
                    'name' => 'media',
                    'title' => 'Media',
                    'titleSnippet' => 'plugin.card.slots.media.title',
                    'descriptionSnippet' => 'plugin.card.slots.media.description',
                ],
                ['name' => 'footer'],
            ],
        ];
        $dto = $this->serializer->denormalize($raw);
        $persisted = json_encode($this->serializer->normalize($dto), \JSON_THROW_ON_ERROR);
        $restored = $this->serializer->denormalize(json_decode($persisted, true, 512, \JSON_THROW_ON_ERROR));
        [$media, $footer] = $restored->toContentSystemElementTypeSpecification('Plugin:Card', 'plugin:Plugin')->toSchema()['slots'];

        static::assertArrayHasKey('title', $media);
        static::assertArrayHasKey('titleSnippet', $media);
        static::assertArrayHasKey('descriptionSnippet', $media);
        static::assertSame('Media', $media['title']);
        static::assertSame('plugin.card.slots.media.title', $media['titleSnippet']);
        static::assertSame('plugin.card.slots.media.description', $media['descriptionSnippet']);
        static::assertArrayNotHasKey('title', $footer);
        static::assertArrayNotHasKey('titleSnippet', $footer);
        static::assertArrayNotHasKey('descriptionSnippet', $footer);
    }

    public function testPreviewPropertySurvivesAppPersistenceAndIntrospection(): void
    {
        $raw = [
            'meta' => [...$this->buildMinimalMeta(), 'previewProperty' => 'title'],
            'properties' => [
                'title' => ['type' => 'string', 'translatable' => true, 'title' => 'Title', 'description' => 'Title.'],
            ],
        ];
        $dto = $this->serializer->denormalize($raw);
        $normalized = $this->serializer->normalize($dto);
        $persisted = json_encode($normalized, \JSON_THROW_ON_ERROR);
        $restored = $this->serializer->denormalize(json_decode($persisted, true, 512, \JSON_THROW_ON_ERROR));
        $schema = $restored->toContentSystemElementTypeSpecification('Plugin:Tab', 'plugin:Plugin')->toSchema();

        static::assertSame('title', $normalized['meta']['previewProperty']);
        static::assertSame('title', $restored->previewProperty);
        static::assertArrayHasKey('previewProperty', $schema);
        static::assertSame('title', $schema['previewProperty']);
    }

    public function testLeavesAbsentPreviewPropertyUnset(): void
    {
        $dto = $this->serializer->denormalize(['meta' => $this->buildMinimalMeta()]);

        static::assertNull($dto->previewProperty);
        static::assertArrayNotHasKey('previewProperty', $this->serializer->normalize($dto)['meta']);
        static::assertArrayNotHasKey('previewProperty', $dto->toContentSystemElementTypeSpecification('App:Text', 'app:Demo')->toSchema());
    }

    #[DataProvider('illustrationProvider')]
    public function testRoundTripsTheIndependentIllustrationThroughAppJson(?string $illustration): void
    {
        $serializer = $this->serializer;
        $dto = $serializer->denormalize(['meta' => ['label' => 'Text', 'description' => 'Text element.', 'icon' => 'regular-star', 'illustration' => $illustration]]);
        $persisted = json_encode($serializer->normalize($dto), \JSON_THROW_ON_ERROR);
        $restored = $serializer->denormalize(json_decode($persisted, true, 512, \JSON_THROW_ON_ERROR));

        static::assertSame('regular-star', $restored->icon);
        static::assertSame($illustration, $restored->illustration);
        static::assertSame($illustration, $restored->toContentSystemElementTypeSpecification('Sw:Content:Text', 'core')->toSchema()['illustration']);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function illustrationProvider(): iterable
    {
        yield 'separate SVG key' => ['media-image'];
        yield 'new illustration without an Administration registration' => ['custom-illustration'];
        yield 'Meteor icon only' => [null];
    }

    public function testRejectsBlankIllustration(): void
    {
        $illustration = '';
        $dto = $this->serializer->denormalize(['meta' => ['label' => 'Text', 'description' => 'Text element.', 'icon' => 'regular-star', 'illustration' => $illustration]]);
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($dto);

        static::assertCount(1, $violations);
        static::assertSame('illustration', $violations->get(0)->getPropertyPath());
    }

    public function testDefaultsOmittedPriorityToZero(): void
    {
        $dto = $this->serializer->denormalize(['meta' => $this->buildMinimalMeta()]);

        static::assertSame(0, $dto->priority);
        static::assertNull($dto->illustration);
        static::assertSame(0, $dto->toContentSystemElementTypeSpecification('App:Text', 'app:Demo')->toSchema()['priority']);
        static::assertArrayNotHasKey('priority', $this->serializer->normalize($dto)['meta']);
        static::assertArrayNotHasKey('illustration', $this->serializer->normalize($dto)['meta']);
    }

    #[DataProvider('priorityProvider')]
    public function testRoundTripsPriorityThroughAppJson(int $priority): void
    {
        $dto = $this->serializer->denormalize(['meta' => [...$this->buildMinimalMeta(), 'priority' => $priority]]);
        $persisted = json_encode($this->serializer->normalize($dto), \JSON_THROW_ON_ERROR);
        $restored = $this->serializer->denormalize(json_decode($persisted, true, 512, \JSON_THROW_ON_ERROR));

        static::assertSame($priority, $restored->priority);
        static::assertSame($priority, $restored->toContentSystemElementTypeSpecification('App:Text', 'app:Demo')->toSchema()['priority']);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function priorityProvider(): iterable
    {
        yield 'prominent element' => [200];
        yield 'explicit default' => [0];
        yield 'less prominent element' => [-100];
    }

    #[DataProvider('invalidPriorityProvider')]
    public function testRejectsNonIntegerPriority(mixed $priority): void
    {
        $this->expectException(\TypeError::class);

        $this->serializer->denormalize(['meta' => [...$this->buildMinimalMeta(), 'priority' => $priority]]);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidPriorityProvider(): iterable
    {
        yield 'numeric string' => ['100'];
        yield 'whole number float' => [100.0];
        yield 'fractional number' => [1.5];
        yield 'boolean' => [true];
        yield 'explicit null' => [null];
        yield 'array' => [[]];
    }

    #[DataProvider('invalidIllustrationProvider')]
    public function testRejectsNonStringIllustration(mixed $illustration): void
    {
        $this->expectException(\TypeError::class);

        $dto = $this->serializer->denormalize(['meta' => ['illustration' => $illustration]]);

        static::fail('Unexpectedly accepted invalid illustration in ' . $dto->label . '.');
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidIllustrationProvider(): iterable
    {
        yield 'numeric key' => [100];
        yield 'boolean key' => [true];
        yield 'array key' => [[]];
    }

    #[TestDox('populates optional meta fields icon and category from input')]
    public function testPopulatesOptionalMetaScalarFieldsFromInput(): void
    {
        $data = [
            'meta' => [
                'label' => 'Product Card',
                'description' => 'A product card.',
                'icon' => 'card',
                'category' => 'commerce',
            ],
        ];

        $dto = $this->serializer->denormalize($data);

        static::assertSame('card', $dto->icon);
        static::assertSame('commerce', $dto->category);
    }

    #[TestDox('populates property fields from input')]
    public function testPopulatesPropertyFieldsFromInput(): void
    {
        $data = [
            'meta' => $this->buildMinimalMeta(),
            'properties' => [
                'product' => [
                    'type' => 'Shopware\Core\Content\Product\ProductEntity',
                    'required' => true,
                    'title' => 'Product',
                    'description' => 'The product.',
                ],
                'layout' => [
                    'type' => 'string',
                    'enum' => ['box', 'list'],
                    'default' => 'box',
                    'title' => 'Layout',
                    'description' => 'Layout variant.',
                ],
            ],
        ];

        $dto = $this->serializer->denormalize($data);

        static::assertCount(2, $dto->properties);
        static::assertSame('Shopware\Core\Content\Product\ProductEntity', $dto->properties['product']->type);
        static::assertTrue($dto->properties['product']->required);
        static::assertSame(['box', 'list'], $dto->properties['layout']->enum);
        static::assertSame('box', $dto->properties['layout']->default);
        static::assertNull($dto->properties['layout']->properties);
    }

    #[TestDox('populates slot fields from input')]
    public function testPopulatesSlotFieldsFromInput(): void
    {
        $data = [
            'meta' => $this->buildMinimalMeta(),
            'slots' => [
                [
                    'name' => 'media',
                    'maxElements' => 1,
                    'allowList' => ['Sw:Media:Image'],
                    'description' => 'Media slot.',
                    'title' => 'Media',
                    'titleSnippet' => 'plugin.card.slots.media.title',
                    'descriptionSnippet' => 'plugin.card.slots.media.description',
                ],
            ],
        ];

        $dto = $this->serializer->denormalize($data);

        static::assertCount(1, $dto->slots);
        static::assertSame('media', $dto->slots[0]->name);
        static::assertSame(1, $dto->slots[0]->maxElements);
        static::assertSame(['Sw:Media:Image'], $dto->slots[0]->allowList);
        static::assertSame('Media', $dto->slots[0]->title);
        static::assertSame('plugin.card.slots.media.title', $dto->slots[0]->titleSnippet);
        static::assertSame('plugin.card.slots.media.description', $dto->slots[0]->descriptionSnippet);
        static::assertNull($dto->slots[0]->repeat);
    }

    #[TestDox('leaves absent slot title and snippets unset')]
    public function testLeavesAbsentSlotTitleAndSnippetsUnset(): void
    {
        $dto = $this->serializer->denormalize(['meta' => $this->buildMinimalMeta(), 'slots' => [['name' => 'media']]]);

        static::assertNull($dto->slots[0]->title);
        static::assertNull($dto->slots[0]->titleSnippet);
        static::assertNull($dto->slots[0]->descriptionSnippet);
    }

    public function testPopulatesSlotRepeatFromInput(): void
    {
        $dto = $this->serializer->denormalize([
            'meta' => $this->buildMinimalMeta(),
            'slots' => [
                ['name' => 'product-card', 'repeat' => ['over' => 'listing', 'as' => 'product']],
            ],
        ]);

        static::assertEquals(new SlotRepeatSpecificationDto(over: 'listing', as: 'product'), $dto->slots[0]->repeat);
    }

    /**
     * @return iterable<string, array{mixed, list<string>}>
     */
    public static function malformedSlotRepeatProvider(): iterable
    {
        yield 'a bare string reports both missing keys' => ['listing', ['slots[0].repeat.over', 'slots[0].repeat.as']];
        yield 'a map without the item name reports the missing key' => [['over' => 'listing'], ['slots[0].repeat.as']];
    }

    /**
     * @param list<string> $expectedPaths
     */
    #[DataProvider('malformedSlotRepeatProvider')]
    public function testLeavesAMalformedSlotRepeatToValidation(mixed $repeat, array $expectedPaths): void
    {
        $dto = $this->serializer->denormalize([
            'meta' => $this->buildMinimalMeta(),
            'properties' => ['listing' => ['type' => ProductListingResult::class, 'title' => 'Listing', 'description' => 'Entries.']],
            'slots' => [['name' => 'entry', 'repeat' => $repeat]],
        ]);
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($dto);

        $paths = [];
        foreach ($violations as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        static::assertSame($expectedPaths, $paths);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, list<string>}>
     */
    public static function denormalizesCopilotBlockProvider(): iterable
    {
        $baseMeta = ['label' => 'Text', 'description' => 'A text element.'];

        yield 'explicit copilot block with summary and hints' => [
            array_merge($baseMeta, ['copilot' => ['summary' => 'Product card element.', 'hints' => ['Use for products.']]]),
            'Product card element.',
            ['Use for products.'],
        ];
        yield 'copilot block absent falls back to description' => [
            $baseMeta,
            'A text element.',
            [],
        ];
        yield 'copilot block with summary only defaults hints to empty' => [
            array_merge($baseMeta, ['copilot' => ['summary' => 'Custom summary.']]),
            'Custom summary.',
            [],
        ];
        yield 'copilot block with hints only falls back to description for summary' => [
            array_merge($baseMeta, ['copilot' => ['hints' => ['Hint one.']]]),
            'A text element.',
            ['Hint one.'],
        ];
    }

    /**
     * @param array<string, mixed> $meta
     * @param list<string> $expectedHints
     */
    #[DataProvider('denormalizesCopilotBlockProvider')]
    #[TestDox('denormalizes copilot from meta block')]
    public function testDenormalizesCopilotBlock(array $meta, string $expectedSummary, array $expectedHints): void
    {
        $dto = $this->serializer->denormalize(['meta' => $meta]);

        static::assertSame($expectedSummary, $dto->copilot->summary);
        static::assertSame($expectedHints, $dto->copilot->hints);
    }

    #[TestDox('applies default values for absent optional property fields')]
    public function testAppliesPropertyDefaultsForAbsentFields(): void
    {
        $data = [
            'meta' => $this->buildMinimalMeta(),
            'properties' => [
                'text' => ['type' => 'string'],
            ],
        ];

        $dto = $this->serializer->denormalize($data);
        $prop = $dto->properties['text'];

        static::assertFalse($prop->required);
        static::assertFalse($prop->translatable);
        static::assertFalse($prop->mappable);
        static::assertSame('', $prop->title);
        static::assertSame('', $prop->description);
        static::assertNull($prop->enum);
        static::assertNull($prop->default);
        static::assertNull($prop->adminUI);
        static::assertNull($prop->properties);
    }

    /**
     * @param 'mappable'|'inlineMappable' $flag
     */
    #[DataProvider('mappingFlagProvider')]
    public function testRoundTripsTheMappingOptIn(string $flag): void
    {
        $dto = $this->serializer->denormalize([
            'meta' => $this->buildMinimalMeta(),
            'properties' => ['text' => ['type' => 'string', $flag => true], 'height' => ['type' => 'string']],
        ]);
        static::assertTrue($dto->properties['text']->{$flag});
        static::assertFalse($dto->properties['height']->{$flag});
        $normalized = $this->serializer->normalize($dto);
        static::assertTrue($normalized['properties']['text'][$flag]);
        static::assertArrayNotHasKey($flag, $normalized['properties']['height']);
    }

    /**
     * @return iterable<string, array{'mappable'|'inlineMappable'}>
     */
    public static function mappingFlagProvider(): iterable
    {
        yield 'whole-field mapping' => ['mappable'];
        yield 'inline mapping' => ['inlineMappable'];
    }

    #[TestDox('round-trips a typed default mapping declaration')]
    public function testRoundTripsDefaultMapping(): void
    {
        $source = ['type' => 'root', 'id' => 'product'];
        $dto = $this->serializer->denormalize([
            'meta' => $this->buildMinimalMeta(),
            'properties' => [
                'product' => [
                    'type' => 'Shopware\\Core\\Content\\Product\\SalesChannel\\SalesChannelProductEntity',
                    'mappable' => true,
                    'defaultMapping' => $source,
                ],
            ],
        ]);

        static::assertSame($source, $dto->properties['product']->defaultMapping);
        static::assertSame($source, $this->serializer->normalize($dto)['properties']['product']['defaultMapping']);
    }

    #[TestDox('denormalizes and normalizes nested object property schemas')]
    public function testRoundTripsNestedObjectPropertySchema(): void
    {
        $data = [
            'meta' => $this->buildMinimalMeta(),
            'properties' => [
                'columns' => [
                    'type' => ['integer', 'object'],
                    'title' => 'Columns',
                    'description' => 'Columns configuration.',
                    'properties' => [
                        'xs' => [
                            'type' => 'integer',
                            'title' => 'XS',
                            'description' => 'Columns on extra small screens.',
                            'default' => 1,
                        ],
                    ],
                ],
            ],
        ];

        $dto = $this->serializer->denormalize($data);

        static::assertSame(['integer', 'object'], $dto->properties['columns']->type);
        static::assertArrayHasKey('xs', $dto->properties['columns']->properties ?? []);
        static::assertSame(1, $dto->properties['columns']->properties['xs']->default);

        $normalized = $this->serializer->normalize($dto);

        static::assertSame(['integer', 'object'], $normalized['properties']['columns']['type']);
        static::assertSame('integer', $normalized['properties']['columns']['properties']['xs']['type']);
        static::assertSame(1, $normalized['properties']['columns']['properties']['xs']['default']);
    }

    #[TestDox('sets optional meta fields to null when absent')]
    public function testSetsOptionalMetaFieldsToNullWhenAbsent(): void
    {
        $data = [
            'meta' => $this->buildMinimalMeta(),
        ];

        $dto = $this->serializer->denormalize($data);

        static::assertNull($dto->icon);
        static::assertNull($dto->category);
        static::assertSame([], $dto->properties);
        static::assertSame([], $dto->slots);
    }

    #[TestDox('normalizes meta fields when populated')]
    public function testNormalizesMetaFieldsWhenPopulated(): void
    {
        $dto = new ElementTypeSpecificationDto(
            'Product Card',
            'A product card.',
            'card',
            'commerce',
            new CopilotSpecificationDto('', []),
            [],
            [],
        );

        $normalized = $this->serializer->normalize($dto);

        static::assertSame('card', $normalized['meta']['icon']);
        static::assertSame('commerce', $normalized['meta']['category']);
    }

    #[TestDox('normalizes property fields when populated')]
    public function testNormalizesPropertyFieldsWhenPopulated(): void
    {
        $dto = $this->buildMinimalDto([
            'product' => new PropertySpecificationDto(
                'product',
                'Shopware\Core\Content\Product\ProductEntity',
                true,
                false,
                'Product',
                'The product.',
                null,
                null,
                null,
            ),
        ]);

        $normalized = $this->serializer->normalize($dto);

        static::assertSame('Shopware\Core\Content\Product\ProductEntity', $normalized['properties']['product']['type']);
        static::assertTrue($normalized['properties']['product']['required']);
    }

    #[TestDox('normalizes slot fields when populated')]
    public function testNormalizesSlotFieldsWhenPopulated(): void
    {
        $dto = $this->buildMinimalDto(slots: [new SlotSpecificationDto(
            'media',
            1,
            [],
            'Media slot.',
            title: 'Media',
            titleSnippet: 'plugin.card.slots.media.title',
            descriptionSnippet: 'plugin.card.slots.media.description',
        )]);

        $normalized = $this->serializer->normalize($dto);

        static::assertSame('media', $normalized['slots'][0]['name']);
        static::assertSame(1, $normalized['slots'][0]['maxElements']);
        static::assertSame('Media slot.', $normalized['slots'][0]['description']);
        static::assertSame('Media', $normalized['slots'][0]['title']);
        static::assertSame('plugin.card.slots.media.title', $normalized['slots'][0]['titleSnippet']);
        static::assertSame('plugin.card.slots.media.description', $normalized['slots'][0]['descriptionSnippet']);
        static::assertArrayNotHasKey('repeat', $normalized['slots'][0]);
    }

    /**
     * @return iterable<string, array{CopilotSpecificationDto, array<string, mixed>}>
     */
    public static function normalizesCopilotBlockProvider(): iterable
    {
        yield 'both summary and hints' => [
            new CopilotSpecificationDto('Product card.', ['Use for products.']),
            ['summary' => 'Product card.', 'hints' => ['Use for products.']],
        ];
        yield 'summary only omits hints' => [
            new CopilotSpecificationDto('Summary only.', []),
            ['summary' => 'Summary only.'],
        ];
        yield 'hints only omits summary' => [
            new CopilotSpecificationDto('', ['Hint one.']),
            ['hints' => ['Hint one.']],
        ];
    }

    /**
     * @param array<string, mixed> $expectedCopilot
     */
    #[DataProvider('normalizesCopilotBlockProvider')]
    #[TestDox('normalizes copilot block')]
    public function testNormalizesCopilotBlock(CopilotSpecificationDto $copilot, array $expectedCopilot): void
    {
        $dto = new ElementTypeSpecificationDto('Text', 'Text.', null, null, $copilot, [], []);

        $normalized = $this->serializer->normalize($dto);

        static::assertSame($expectedCopilot, $normalized['meta']['copilot']);
    }

    #[TestDox('includes translatable flag in normalized property output')]
    public function testIncludesTranslatableFlagInNormalizedOutput(): void
    {
        $dto = $this->buildMinimalDto([
            'text' => new PropertySpecificationDto('text', 'string', false, true, 'Text', 'Content.', null, null, null),
        ]);

        $normalized = $this->serializer->normalize($dto);

        static::assertTrue($normalized['properties']['text']['translatable']);
    }

    #[TestDox('includes enum, default, and adminUI in normalized property output')]
    public function testNormalizesOptionalPropertyFields(): void
    {
        $dto = $this->buildMinimalDto([
            'layout' => new PropertySpecificationDto('layout', 'string', false, false, 'Layout', 'Variant.', ['box', 'list'], 'box', ['component' => 'select']),
        ]);

        $normalized = $this->serializer->normalize($dto);

        static::assertSame(['box', 'list'], $normalized['properties']['layout']['enum']);
        static::assertSame('box', $normalized['properties']['layout']['default']);
        static::assertSame(['component' => 'select'], $normalized['properties']['layout']['adminUI']);
    }

    #[TestDox('includes allowList in normalized slot output')]
    public function testNormalizesOptionalSlotFields(): void
    {
        $dto = $this->buildMinimalDto(slots: [new SlotSpecificationDto('media', null, ['Sw:Media:Image'], '')]);

        $normalized = $this->serializer->normalize($dto);

        static::assertSame(['Sw:Media:Image'], $normalized['slots'][0]['allowList']);
    }

    #[TestDox('omits optional fields from normalized output when values are defaults')]
    public function testOmitsDefaultValuesFromNormalizedOutput(): void
    {
        $dto = $this->buildMinimalDto();

        $normalized = $this->serializer->normalize($dto);

        static::assertArrayNotHasKey('icon', $normalized['meta']);
        static::assertArrayNotHasKey('category', $normalized['meta']);
        static::assertArrayNotHasKey('copilot', $normalized['meta']);
        static::assertArrayNotHasKey('properties', $normalized);
        static::assertArrayNotHasKey('slots', $normalized);
    }

    #[TestDox('omits empty title and description from normalized property output')]
    public function testOmitsEmptyTitleAndDescriptionFromNormalizedProperty(): void
    {
        $dto = $this->buildMinimalDto([
            'text' => new PropertySpecificationDto('text', 'string', false, false, '', '', null, null, null),
        ]);

        $normalized = $this->serializer->normalize($dto);

        static::assertArrayNotHasKey('title', $normalized['properties']['text']);
        static::assertArrayNotHasKey('description', $normalized['properties']['text']);
    }

    public function testNormalizesSlotRepeat(): void
    {
        $dto = $this->buildMinimalDto(slots: [
            new SlotSpecificationDto('product-card', null, [], '', new SlotRepeatSpecificationDto(over: 'listing', as: 'product')),
        ]);

        $normalized = $this->serializer->normalize($dto);

        static::assertSame(['over' => 'listing', 'as' => 'product'], $normalized['slots'][0]['repeat']);
    }

    public function testPopulatesSlotDefaultContentFromInput(): void
    {
        $defaultContent = [['component' => 'Sw:Product:Card', 'properties' => ['layout' => 'listing']]];

        $dto = $this->serializer->denormalize([
            'meta' => $this->buildMinimalMeta(),
            'slots' => [['name' => 'product-card', 'defaultContent' => $defaultContent]],
        ]);

        static::assertSame($defaultContent, $dto->slots[0]->defaultContent);
    }

    public function testNormalizesSlotDefaultContentOnlyWhenDeclared(): void
    {
        $defaultContent = [['component' => 'Sw:Product:Card']];
        $dto = $this->buildMinimalDto(slots: [
            new SlotSpecificationDto('product-card', null, [], '', defaultContent: $defaultContent),
            new SlotSpecificationDto('pagination', null, [], ''),
        ]);

        $normalized = $this->serializer->normalize($dto);

        static::assertSame($defaultContent, $normalized['slots'][0]['defaultContent']);
        static::assertArrayNotHasKey('defaultContent', $normalized['slots'][1]);
        static::assertSame($defaultContent, $this->serializer->denormalize($normalized)->slots[0]->defaultContent);
    }

    #[TestDox('omits empty description and undeclared title and snippets from normalized slot output')]
    public function testOmitsEmptyDescriptionAndUndeclaredTitleAndSnippetsFromNormalizedSlot(): void
    {
        $dto = $this->buildMinimalDto(slots: [new SlotSpecificationDto('media', 1, [], '')]);

        $normalized = $this->serializer->normalize($dto);

        static::assertArrayNotHasKey('description', $normalized['slots'][0]);
        static::assertArrayNotHasKey('title', $normalized['slots'][0]);
        static::assertArrayNotHasKey('titleSnippet', $normalized['slots'][0]);
        static::assertArrayNotHasKey('descriptionSnippet', $normalized['slots'][0]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function producesIdenticalSchemaAfterJsonRoundTripProvider(): iterable
    {
        yield 'minimal type with label and description only' => ['minimal.yaml'];
        yield 'full type with all property variations and slots' => ['full.yaml'];
        yield 'type with false and zero defaults' => ['falsy-defaults.yaml'];
        yield 'type with copilot summary only and no hints' => ['copilot-summary-only.yaml'];
    }

    /**
     * Simulates the production round-trip for app element types:
     * YAML file -> Yaml::parse -> denormalize -> DTO -> normalize -> json_encode (DB write)
     * -> json_decode (DB read) -> denormalize -> DTO -> Specification.
     *
     * The resulting specification schema must match the direct path.
     */
    #[DataProvider('producesIdenticalSchemaAfterJsonRoundTripProvider')]
    #[TestDox('produces identical specification schema after JSON round-trip')]
    public function testJsonRoundTripProducesIdenticalSchema(string $fixtureFile): void
    {
        $name = 'Sw:Test:Element';
        $source = 'core';

        $yamlInput = Yaml::parseFile(__DIR__ . '/fixtures/' . $fixtureFile);

        // Direct path: YAML parse -> DTO -> Specification
        $directDto = $this->serializer->denormalize($yamlInput);
        $directSchema = $directDto->toContentSystemElementTypeSpecification($name, $source)->toSchema();

        // Database round-trip: DTO -> normalize -> JSON encode -> JSON decode -> DTO -> Specification
        $normalized = $this->serializer->normalize($directDto);
        $json = json_encode($normalized, \JSON_THROW_ON_ERROR);
        $decoded = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        $roundTrippedDto = $this->serializer->denormalize($decoded);
        $roundTrippedSchema = $roundTrippedDto->toContentSystemElementTypeSpecification($name, $source)->toSchema();

        static::assertSame($directSchema, $roundTrippedSchema);
    }

    /**
     * @return array{label: string, description: string}
     */
    private function buildMinimalMeta(): array
    {
        return [
            'label' => 'Text',
            'description' => 'A text element.',
        ];
    }

    /**
     * @param array<string, PropertySpecificationDto> $properties
     * @param list<SlotSpecificationDto> $slots
     */
    private function buildMinimalDto(array $properties = [], array $slots = []): ElementTypeSpecificationDto
    {
        return new ElementTypeSpecificationDto(
            'Text',
            'Text.',
            null,
            null,
            new CopilotSpecificationDto('', []),
            $properties,
            $slots,
        );
    }
}
