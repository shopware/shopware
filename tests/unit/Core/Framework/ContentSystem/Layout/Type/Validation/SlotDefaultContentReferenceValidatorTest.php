<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotContentNode;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\SlotDefaultContentReferenceValidator;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\SlotDefaultContentViolation;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\ContentSystem\ContentSystemElementTypeSpecificationBuilder;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SlotDefaultContentReferenceValidator::class)]
class SlotDefaultContentReferenceValidatorTest extends TestCase
{
    #[TestDox('accepts default content whose components, properties, options and slots the types declare')]
    public function testAcceptsResolvableDefaultContent(): void
    {
        $types = $this->types([new SlotContentNode(
            'Sw:Product:Card',
            properties: ['layout' => 'listing', 'border' => true],
            slots: ['footer-bottom' => [new SlotContentNode('Sw:Content:Text', properties: ['text' => 'Plain text the stored shape keys by language'])]],
        )]);

        static::assertSame([], (new SlotDefaultContentReferenceValidator())->validate($types));
    }

    /**
     * @return iterable<string, array{list<SlotContentNode>, string}>
     */
    public static function unresolvableDefaultContentProvider(): iterable
    {
        yield 'an unregistered component' => [
            [new SlotContentNode('Sw:Product:Box')],
            'component "Sw:Product:Box" is not registered',
        ];
        yield 'a property the component does not declare' => [
            [new SlotContentNode('Sw:Product:Card', properties: ['size' => 'large'])],
            '"Sw:Product:Card" declares no property "size"',
        ];
        yield 'a value the property type does not admit' => [
            [new SlotContentNode('Sw:Product:Card', properties: ['border' => 'yes'])],
            'property "border" of "Sw:Product:Card" does not admit the given value',
        ];
        yield 'a value outside the property\'s enum' => [
            [new SlotContentNode('Sw:Product:Card', properties: ['layout' => 'bogus'])],
            'property "layout" of "Sw:Product:Card" offers no option "bogus"',
        ];
        yield 'a slot the component does not declare' => [
            [new SlotContentNode('Sw:Product:Card', slots: ['aside' => []])],
            '"Sw:Product:Card" declares no slot "aside"',
        ];
        yield 'an unregistered component in a nested slot' => [
            [new SlotContentNode('Sw:Product:Card', slots: ['footer-bottom' => [new SlotContentNode('Sw:Product:Box')]])],
            'component "Sw:Product:Box" is not registered',
        ];
        yield 'more elements than a nested slot takes' => [
            [new SlotContentNode('Sw:Product:Card', slots: ['badge' => [new SlotContentNode('Sw:Content:Text'), new SlotContentNode('Sw:Content:Text')]])],
            'slot "badge" of "Sw:Product:Card" takes at most 1 elements',
        ];
        yield 'a component a nested slot does not allow' => [
            [new SlotContentNode('Sw:Product:Card', slots: ['badge' => [new SlotContentNode('Sw:Product:Card')]])],
            'slot "badge" of "Sw:Product:Card" does not allow "Sw:Product:Card"',
        ];
        yield 'a repeated slot filled inside the repeated slot' => [
            [new SlotContentNode('Sw:Product:Slider', slots: ['product-card' => [new SlotContentNode('Sw:Product:Card')]])],
            'it fills the repeated slot "product-card" of "Sw:Product:Slider" inside a repeated slot',
        ];
    }

    /**
     * @param list<SlotContentNode> $defaultContent
     */
    #[DataProvider('unresolvableDefaultContentProvider')]
    public function testReportsUnresolvableDefaultContent(array $defaultContent, string $reason): void
    {
        $violations = (new SlotDefaultContentReferenceValidator())->validate($this->types($defaultContent));

        static::assertEquals([new SlotDefaultContentViolation(
            'Sw:Product:Listing',
            'core',
            'product-card',
            'The default content of slot "product-card" of "Sw:Product:Listing" is invalid: ' . $reason,
        )], $violations);
    }

    #[TestDox('reports a repeated slot filled inside a repeated slot deeper in the content of a slot rendered once')]
    public function testReportsANestedRepeatedSlotBelowASlotRenderedOnce(): void
    {
        $types = $this->types([]);
        $types['Sw:Grid:Container'] = ContentSystemElementTypeSpecificationBuilder::create('Sw:Grid:Container')
            ->slot(new SlotSpecification('content', null, [], '', defaultContent: [new SlotContentNode(
                'Sw:Product:Slider',
                slots: ['product-card' => [new SlotContentNode('Sw:Product:Slider', slots: ['product-card' => [new SlotContentNode('Sw:Product:Card')]])]],
            )]))
            ->build();

        $violations = (new SlotDefaultContentReferenceValidator())->validate($types, ['Sw:Grid:Container']);

        static::assertCount(1, $violations);
        static::assertStringEndsWith('it fills the repeated slot "product-card" of "Sw:Product:Slider" inside a repeated slot', $violations[0]->message);
    }

    #[TestDox('reports each slot through which a type reaches itself, with the chain of types')]
    public function testReportsDefaultContentThatScaffoldsWithoutEnd(): void
    {
        $types = $this->types([new SlotContentNode('Sw:Grid:Container')]);
        $types['Sw:Grid:Container'] = ContentSystemElementTypeSpecificationBuilder::create('Sw:Grid:Container')
            ->slot(new SlotSpecification('content', null, [], '', defaultContent: [new SlotContentNode(
                'Sw:Product:Card',
                slots: ['footer-bottom' => [new SlotContentNode('Sw:Product:Listing')]],
            )]))
            ->build();

        $messages = array_map(
            static fn (SlotDefaultContentViolation $violation): string => $violation->message,
            (new SlotDefaultContentReferenceValidator())->validate($types),
        );

        static::assertSame([
            'Default content scaffolds without end: Sw:Product:Listing -> Sw:Grid:Container -> Sw:Product:Listing',
            'Default content scaffolds without end: Sw:Grid:Container -> Sw:Product:Listing -> Sw:Grid:Container',
        ], $messages);
    }

    #[TestDox('reports a type whose default content names the type itself')]
    public function testReportsDefaultContentNamingItsOwnType(): void
    {
        $violations = (new SlotDefaultContentReferenceValidator())->validate($this->types([new SlotContentNode('Sw:Product:Listing')]));

        static::assertCount(1, $violations);
        static::assertSame('Default content scaffolds without end: Sw:Product:Listing -> Sw:Product:Listing', $violations[0]->message);
    }

    #[TestDox('checks only the named declaring types, and walks past a component another type names but nobody registers')]
    public function testChecksOnlyTheNamedDeclaringTypes(): void
    {
        $types = $this->types([new SlotContentNode('Sw:Grid:Container')]);
        $types['Sw:Grid:Container'] = ContentSystemElementTypeSpecificationBuilder::create('Sw:Grid:Container')
            ->slot(new SlotSpecification('content', null, [], '', defaultContent: [new SlotContentNode('Sw:Product:Box')]))
            ->build();

        $validator = new SlotDefaultContentReferenceValidator();

        static::assertSame([], $validator->validate($types, ['Sw:Product:Listing']));
        static::assertCount(1, $validator->validate($types));
    }

    /**
     * A listing declaring the given content in its repeated `product-card` slot, and the types that content may name.
     *
     * @param list<SlotContentNode> $defaultContent
     *
     * @return array<string, ContentSystemElementTypeSpecification>
     */
    private function types(array $defaultContent): array
    {
        return [
            'Sw:Product:Listing' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Product:Listing')
                ->source('core')
                ->declared('listing', 'array')
                ->slot(new SlotSpecification('product-card', null, [], '', repeat: new SlotRepeatSpecification('listing', 'product'), defaultContent: $defaultContent))
                ->build(),
            'Sw:Product:Slider' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Product:Slider')
                ->declared('products', 'array')
                ->slot(new SlotSpecification('product-card', null, [], '', repeat: new SlotRepeatSpecification('products', 'product')))
                ->build(),
            'Sw:Product:Card' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Product:Card')
                ->primitive('layout', 'string', default: 'listing', enum: ['listing', 'default', 'horizontal'])
                ->primitive('border', 'boolean', default: false)
                ->slot(new SlotSpecification('footer-bottom', null, [], ''))
                ->slot(new SlotSpecification('badge', 1, ['Sw:Content:Text'], ''))
                ->build(),
            'Sw:Content:Text' => ContentSystemElementTypeSpecificationBuilder::create('Sw:Content:Text')
                ->primitive('text', 'string', translatable: true)
                ->build(),
        ];
    }
}
