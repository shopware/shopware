<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Specification;

use PHPUnit\Framework\Attributes\CoversClass;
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
