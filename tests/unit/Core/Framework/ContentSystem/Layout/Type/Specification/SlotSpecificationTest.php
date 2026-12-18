<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Specification;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotContentNode;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SlotSpecification::class)]
class SlotSpecificationTest extends TestCase
{
    public function testNameReturnsTheDeclaredSlotName(): void
    {
        $slot = new SlotSpecification('footer', null, [], 'Footer area.');

        static::assertSame('footer', $slot->name());
    }

    public function testSchemaCarriesTheDeclaredTitleAndSnippets(): void
    {
        $slot = new SlotSpecification(
            'media',
            1,
            ['Sw:Media:Image'],
            'Product media.',
            title: 'Media',
            titleSnippet: 'plugin.card.slots.media.title',
            descriptionSnippet: 'plugin.card.slots.media.description',
        );

        static::assertSame([
            'name' => 'media',
            'maxElements' => 1,
            'allowList' => ['Sw:Media:Image'],
            'title' => 'Media',
            'titleSnippet' => 'plugin.card.slots.media.title',
            'descriptionSnippet' => 'plugin.card.slots.media.description',
            'description' => 'Product media.',
            'repeat' => null,
        ], $slot->toSchema());
    }

    /**
     * @param array<string, string> $declaredOptionalKey
     * @param array<string, mixed> $expectedSchema
     */
    #[DataProvider('provideSingleDeclaredOptionalKey')]
    public function testSchemaCarriesOnlyTheDeclaredOptionalKey(array $declaredOptionalKey, array $expectedSchema): void
    {
        $slot = new SlotSpecification('media', 1, ['Sw:Media:Image'], 'Product media.', ...$declaredOptionalKey);

        static::assertSame($expectedSchema, $slot->toSchema());
    }

    public static function provideSingleDeclaredOptionalKey(): \Generator
    {
        yield 'a declared title appears without the snippet keys' => [
            ['title' => 'Media'],
            [
                'name' => 'media',
                'maxElements' => 1,
                'allowList' => ['Sw:Media:Image'],
                'title' => 'Media',
                'description' => 'Product media.',
                'repeat' => null,
            ],
        ];

        yield 'a declared title snippet appears without the title and description snippet' => [
            ['titleSnippet' => 'plugin.card.slots.media.title'],
            [
                'name' => 'media',
                'maxElements' => 1,
                'allowList' => ['Sw:Media:Image'],
                'titleSnippet' => 'plugin.card.slots.media.title',
                'description' => 'Product media.',
                'repeat' => null,
            ],
        ];

        yield 'a declared description snippet appears without the title and title snippet' => [
            ['descriptionSnippet' => 'plugin.card.slots.media.description'],
            [
                'name' => 'media',
                'maxElements' => 1,
                'allowList' => ['Sw:Media:Image'],
                'descriptionSnippet' => 'plugin.card.slots.media.description',
                'description' => 'Product media.',
                'repeat' => null,
            ],
        ];
    }

    public function testSchemaOmitsAnUndeclaredTitleAndSnippets(): void
    {
        $slot = new SlotSpecification('footer', null, [], 'Footer area.');

        static::assertSame([
            'name' => 'footer',
            'maxElements' => null,
            'allowList' => [],
            'description' => 'Footer area.',
            'repeat' => null,
        ], $slot->toSchema());
    }

    public function testPublishesANullRepeatForASlotRenderedOnce(): void
    {
        static::assertNull((new SlotSpecification('media', 1, ['Sw:Media:Image'], 'Media slot.'))->repeat());
    }

    public function testPublishesTheRepeatOfARepeatedSlot(): void
    {
        $repeat = new SlotRepeatSpecification('listing', 'product');
        $slot = new SlotSpecification('product-card', null, [], 'Per product.', repeat: $repeat);

        static::assertSame($repeat, $slot->repeat());
        static::assertSame(['over' => 'listing', 'as' => 'product'], $slot->toSchema()['repeat']);
    }

    public function testKeepsItsDefaultContentOutOfTheSchema(): void
    {
        $defaultContent = [new SlotContentNode('Sw:Product:Card', properties: ['layout' => 'listing'])];
        $slot = new SlotSpecification('product-card', null, [], 'Per product.', defaultContent: $defaultContent);

        static::assertSame($defaultContent, $slot->defaultContent());
        static::assertArrayNotHasKey('defaultContent', $slot->toSchema());
    }

    public function testDeclaresNoDefaultContentByDefault(): void
    {
        static::assertSame([], (new SlotSpecification('media', 1, [], 'Media slot.'))->defaultContent());
    }

    public function testExposesItsChildLimits(): void
    {
        $slot = new SlotSpecification('media', 1, ['Sw:Media:Image'], 'Media slot.');

        static::assertSame(1, $slot->maxElements());
        static::assertSame(['Sw:Media:Image'], $slot->allowList());
    }

    public function testDropsOnlyItsDefaultContent(): void
    {
        $repeat = new SlotRepeatSpecification('listing', 'product');
        $slot = new SlotSpecification(
            'product-card',
            2,
            ['Sw:Product:Card'],
            'Per product.',
            'Product card',
            'listing.slots.product-card.title',
            'listing.slots.product-card.description',
            $repeat,
            [new SlotContentNode('Sw:Product:Card')],
        );

        $withoutDefaultContent = $slot->withoutDefaultContent();

        static::assertSame([], $withoutDefaultContent->defaultContent());
        static::assertSame($slot->toSchema(), $withoutDefaultContent->toSchema());
    }

    /**
     * @param array<array-key, mixed> $defaultContent
     */
    #[DataProvider('malformedDefaultContentProvider')]
    public function testRejectsMalformedDefaultContent(array $defaultContent, ContentSystemException $expected): void
    {
        $this->expectExceptionObject($expected);

        // @phpstan-ignore argument.type (the guard serves callers without static analysis)
        new SlotSpecification('cards', null, [], 'Cards', defaultContent: $defaultContent);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, ContentSystemException}>
     */
    public static function malformedDefaultContentProvider(): iterable
    {
        yield 'nodes keyed by name instead of position' => [
            ['card' => new SlotContentNode('Sw:Product:Card')],
            ContentSystemException::invalidMapValue('Slot default content', 'cards', 'list', 'array'),
        ];

        yield 'a node in its declared array shape' => [
            [['type' => 'Sw:Product:Card']],
            ContentSystemException::invalidMapValue('Slot default content', 'cards', SlotContentNode::class, 'array'),
        ];
    }
}
