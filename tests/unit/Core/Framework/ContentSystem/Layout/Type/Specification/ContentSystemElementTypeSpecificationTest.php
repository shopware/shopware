<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Specification;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\CopilotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertySpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertyType;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotContentNode;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentSystemElementTypeSpecification::class)]
class ContentSystemElementTypeSpecificationTest extends TestCase
{
    #[TestDox('includes all top-level scalar fields in schema')]
    public function testToSchemaIncludesTopLevelScalarFields(): void
    {
        $spec = $this->createSpecification('card', 'commerce');
        $schema = $spec->toSchema();

        static::assertSame('Sw:Product:Card', $schema['name']);
        static::assertSame('Product Card', $schema['label']);
        static::assertSame('A product card.', $schema['description']);
        static::assertSame('test', $schema['source']);
        static::assertSame('card', $schema['icon']);
        static::assertSame('commerce', $schema['category']);
    }

    #[TestDox('includes property keys and slots in schema')]
    public function testToSchemaIncludesPropertyKeysAndSlots(): void
    {
        $spec = $this->createFullSpecification();
        $schema = $spec->toSchema();

        static::assertCount(2, $schema['properties']);
        static::assertArrayHasKey('product', $schema['properties']);
        static::assertArrayHasKey('layout', $schema['properties']);
        static::assertCount(1, $schema['slots']);
        static::assertIsArray($schema['slots'][0]);
    }

    #[TestDox('includes null for absent optional fields and empty collections')]
    public function testToSchemaHandlesAbsentOptionalFields(): void
    {
        $spec = $this->createSpecification(null, null);
        $schema = $spec->toSchema();

        static::assertNull($schema['icon']);
        static::assertNull($schema['category']);
        static::assertNull($schema['illustration']);
        static::assertSame(0, $schema['priority']);
        static::assertIsArray($schema['copilot']);
        static::assertSame([], $schema['properties']);
        static::assertSame([], $schema['slots']);
    }

    #[TestDox('includes source field in schema output')]
    public function testToSchemaIncludesSource(): void
    {
        $specification = new ContentSystemElementTypeSpecification(
            'Sw:Content:Text',
            'Text',
            '',
            null,
            null,
            new CopilotSpecification('', []),
            [],
            [],
            'core'
        );

        static::assertSame('core', $specification->toSchema()['source']);
    }

    public function testToSchemaIncludesPriority(): void
    {
        $specification = new ContentSystemElementTypeSpecification(
            name: 'Sw:Content:Text',
            label: 'Text',
            description: 'Text element.',
            icon: null,
            category: 'content',
            copilot: new CopilotSpecification('Text.', []),
            properties: [],
            slots: [],
            priority: 100,
            illustration: 'content-text',
        );

        static::assertSame(100, $specification->toSchema()['priority']);
        static::assertSame('content-text', $specification->toSchema()['illustration']);
    }

    public function testToSchemaIncludesPreviewPropertyWhenDeclared(): void
    {
        $specification = new ContentSystemElementTypeSpecification(
            name: 'Sw:Tabs:Tab',
            label: 'Tab',
            description: 'A tab.',
            icon: null,
            category: null,
            copilot: new CopilotSpecification('Tab.', []),
            properties: [],
            slots: [],
            previewProperty: 'title',
        );

        $schema = $specification->toSchema();

        static::assertArrayHasKey('previewProperty', $schema);
        static::assertSame('title', $schema['previewProperty']);
    }

    public function testToSchemaOmitsPreviewPropertyWhenNotDeclared(): void
    {
        static::assertArrayNotHasKey('previewProperty', $this->createSpecification(null, null)->toSchema());
    }

    #[TestDox('drops the default content of the named slot only and keeps every other field')]
    public function testDropsTheDefaultContentOfOneSlot(): void
    {
        $spec = new ContentSystemElementTypeSpecification(
            'Sw:Product:Listing',
            'Listing',
            'A listing',
            'regular-products',
            'commerce',
            new CopilotSpecification('Listing', ['hint']),
            ['limit' => new PropertySpecification('limit', new PropertyType('integer', false, null, 24), false, 'Limit', '', null)],
            [
                new SlotSpecification(
                    'product-card',
                    null,
                    [],
                    '',
                    'Product card',
                    'listing.slots.product-card.title',
                    'listing.slots.product-card.description',
                    defaultContent: [new SlotContentNode('Sw:Product:Card')],
                ),
                new SlotSpecification('pagination', null, [], '', defaultContent: [new SlotContentNode('Sw:Content:Pagination')]),
            ],
            'core',
            100,
            'product-listing',
            'listing.label',
            'listing.description',
            'limit',
        );

        $dropped = $spec->withoutSlotDefaultContent('product-card');

        static::assertSame($spec->toSchema(), $dropped->toSchema());
        static::assertSame([], $dropped->slots()[0]->defaultContent());
        static::assertEquals([new SlotContentNode('Sw:Content:Pagination')], $dropped->slots()[1]->defaultContent());
    }

    private function createSpecification(?string $icon, ?string $category): ContentSystemElementTypeSpecification
    {
        return new ContentSystemElementTypeSpecification(
            'Sw:Product:Card',
            'Product Card',
            'A product card.',
            $icon,
            $category,
            new CopilotSpecification('Product card', ['Use for single products']),
            [],
            [],
            'test',
        );
    }

    private function createFullSpecification(): ContentSystemElementTypeSpecification
    {
        return new ContentSystemElementTypeSpecification(
            'Sw:Product:Card',
            'Product Card',
            'A product card.',
            'card',
            'commerce',
            new CopilotSpecification('Product card', ['Use for single products']),
            [
                'product' => new PropertySpecification(
                    'product',
                    new PropertyType('Shopware\Core\Content\Product\ProductEntity', false, null, null, null),
                    true,
                    'Product',
                    'The product.',
                    null,
                ),
                'layout' => new PropertySpecification(
                    'layout',
                    new PropertyType('string', false, ['box', 'list'], 'box', null),
                    false,
                    'Layout',
                    'Layout variant.',
                    null,
                ),
            ],
            [
                new SlotSpecification('media', 1, ['Sw:Media:Image'], 'Media slot.'),
            ],
            'test',
        );
    }
}
