<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Specification;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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
        ], $slot->toSchema());
    }
}
