<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\SlotSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\SlotDefaultContent;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\SlotDefaultContentValidator;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SlotDefaultContentValidator::class)]
class SlotDefaultContentValidatorTest extends TestCase
{
    /**
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function wellFormedContentProvider(): iterable
    {
        yield 'no default content' => [[]];
        yield 'a component alone' => [[['component' => 'Sw:Product:Card']]];
        yield 'a component with properties and filled slots' => [[[
            'component' => 'Sw:Product:Card',
            'properties' => ['layout' => 'listing'],
            'slots' => ['footer-bottom' => [['component' => 'Sw:Content:Text', 'properties' => []]], 'body-top' => []],
        ]]];
    }

    /**
     * @param array<array-key, mixed> $defaultContent
     */
    #[DataProvider('wellFormedContentProvider')]
    public function testAcceptsWellFormedDefaultContent(array $defaultContent): void
    {
        static::assertSame([], $this->violations(self::slot($defaultContent)));
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, list<array{string, string}>}>
     */
    public static function malformedContentProvider(): iterable
    {
        yield 'a map instead of a list of elements' => [
            ['card' => ['component' => 'Sw:Product:Card']],
            [['defaultContent', 'defaultContent must be a list of elements']],
        ];
        yield 'an element that is no mapping' => [
            ['Sw:Product:Card'],
            [['defaultContent[0]', 'A default content element must be a mapping']],
        ];
        yield 'an element given as a list' => [
            [['Sw:Product:Card']],
            [['defaultContent[0]', 'A default content element must be a mapping']],
        ];
        yield 'an element without a component' => [
            [['properties' => []]],
            [['defaultContent[0].component', 'A default content element must name its component as a non-blank string']],
        ];
        yield 'an element with a blank component' => [
            [['component' => ' ']],
            [['defaultContent[0].component', 'A default content element must name its component as a non-blank string']],
        ];
        yield 'an element carrying an id and wiring, which belong to the stored element' => [
            [['component' => 'Sw:Product:Card', 'id' => 'card', 'acceptsContext' => []]],
            [['defaultContent[0]', 'A default content element takes only component, properties and slots, got: id, acceptsContext']],
        ];
        yield 'properties given as a list' => [
            [['component' => 'Sw:Product:Card', 'properties' => ['listing']]],
            [['defaultContent[0].properties', 'The properties of a default content element must be a map keyed by property name']],
        ];
        yield 'properties given as a scalar' => [
            [['component' => 'Sw:Product:Card', 'properties' => 'listing']],
            [['defaultContent[0].properties', 'The properties of a default content element must be a map keyed by property name']],
        ];
        yield 'slots given as a scalar' => [
            [['component' => 'Sw:Product:Card', 'slots' => 'footer-bottom']],
            [['defaultContent[0].slots', 'The slots of a default content element must map slot names to lists of elements']],
        ];
        yield 'slots keyed by a name PHP casts to an integer' => [
            [['component' => 'Sw:Product:Card', 'slots' => [[['component' => 'Sw:Content:Text']]]]],
            [['defaultContent[0].slots', 'The slots of a default content element must map slot names to lists of elements']],
        ];
        yield 'a slot holding a single element instead of a list' => [
            [['component' => 'Sw:Product:Card', 'slots' => ['footer-bottom' => ['component' => 'Sw:Content:Text']]]],
            [['defaultContent[0].slots[footer-bottom]', 'The slots of a default content element must map slot names to lists of elements']],
        ];
        yield 'a malformed nested element' => [
            [['component' => 'Sw:Product:Card', 'slots' => ['footer-bottom' => [['component' => '']]]]],
            [['defaultContent[0].slots[footer-bottom][0].component', 'A default content element must name its component as a non-blank string']],
        ];
    }

    /**
     * @param array<array-key, mixed> $defaultContent
     * @param list<array{string, string}> $expected
     */
    #[DataProvider('malformedContentProvider')]
    public function testRejectsMalformedDefaultContent(array $defaultContent, array $expected): void
    {
        static::assertSame($expected, $this->violations(self::slot($defaultContent)));
    }

    public function testRejectsMoreElementsThanTheSlotHolds(): void
    {
        $slot = new SlotSpecificationDto('media', 1, [], '', defaultContent: [['component' => 'Sw:Media:Image'], ['component' => 'Sw:Media:Image']]);

        static::assertSame(
            [['defaultContent', 'defaultContent holds 2 elements, more than the slot\'s maxElements of 1']],
            $this->violations($slot),
        );
    }

    public function testRejectsAComponentOutsideTheSlotsAllowList(): void
    {
        $slot = new SlotSpecificationDto('media', null, ['Sw:Media:Image'], '', defaultContent: [['component' => 'Sw:Media:Image'], ['component' => 'Sw:Content:Text']]);

        static::assertSame(
            [['defaultContent[1].component', 'Component "Sw:Content:Text" is not in the slot\'s allowList']],
            $this->violations($slot),
        );
    }

    public function testThrowsOnWrongConstraintType(): void
    {
        $validator = new SlotDefaultContentValidator();
        $validator->initialize(static::createStub(ExecutionContextInterface::class));

        $this->expectExceptionObject(new UnexpectedTypeException(new NotBlank(), SlotDefaultContent::class));
        $validator->validate(self::slot([]), new NotBlank());
    }

    public function testThrowsOnWrongValueType(): void
    {
        $validator = new SlotDefaultContentValidator();
        $validator->initialize(static::createStub(ExecutionContextInterface::class));

        $this->expectExceptionObject(new UnexpectedTypeException('not-a-dto', SlotSpecificationDto::class));
        $validator->validate('not-a-dto', new SlotDefaultContent());
    }

    /**
     * @param array<array-key, mixed> $defaultContent
     */
    private static function slot(array $defaultContent): SlotSpecificationDto
    {
        return new SlotSpecificationDto('product-card', null, [], '', defaultContent: $defaultContent);
    }

    /**
     * @return list<array{string, string}>
     */
    private function violations(SlotSpecificationDto $slot): array
    {
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($slot);

        $actual = [];
        foreach ($violations as $violation) {
            $actual[] = [$violation->getPropertyPath(), (string) $violation->getMessage()];
        }

        return $actual;
    }
}
