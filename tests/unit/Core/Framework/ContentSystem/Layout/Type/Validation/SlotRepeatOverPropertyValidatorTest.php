<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\CopilotSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\ElementTypeSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\PropertySpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\SlotRepeatSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\SlotSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\SlotRepeatOverProperty;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\SlotRepeatOverPropertyValidator;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SlotRepeatOverPropertyValidator::class)]
class SlotRepeatOverPropertyValidatorTest extends TestCase
{
    /**
     * @return iterable<string, array{SlotSpecificationDto}>
     */
    public static function acceptedSlotProvider(): iterable
    {
        yield 'a slot rendered once' => [new SlotSpecificationDto('media', null, [], '')];
        yield 'a repeat over a declared top-level property' => [self::repeatedSlot('listing')];
    }

    #[DataProvider('acceptedSlotProvider')]
    public function testAcceptsASlotThatRepeatsNoUndeclaredProperty(SlotSpecificationDto $slot): void
    {
        static::assertSame([], $this->violations($slot));
    }

    public function testRejectsARepeatOverAnUndeclaredProperty(): void
    {
        static::assertSame(
            [['slots[1].repeat.over', 'repeat.over "products" must name a top-level property declared by this type']],
            $this->violations(new SlotSpecificationDto('media', null, [], ''), self::repeatedSlot('products')),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function fieldDefectProvider(): iterable
    {
        yield 'a blank collection property reports only its blank value' => ['', 'This value should not be blank.'];
        yield 'a dot path reports only its dot' => ['listing.entities', 'must name a top-level property, not a dot path'];
    }

    #[DataProvider('fieldDefectProvider')]
    public function testLeavesFieldDefectsToTheRepeatConstraints(string $over, string $expectedMessage): void
    {
        static::assertSame([['slots[0].repeat.over', $expectedMessage]], $this->violations(self::repeatedSlot($over)));
    }

    public function testThrowsOnWrongConstraintType(): void
    {
        $validator = new SlotRepeatOverPropertyValidator();
        $validator->initialize(static::createStub(ExecutionContextInterface::class));

        $this->expectExceptionObject(new UnexpectedTypeException(new NotBlank(), SlotRepeatOverProperty::class));
        $validator->validate(self::type([]), new NotBlank());
    }

    public function testThrowsOnWrongValueType(): void
    {
        $validator = new SlotRepeatOverPropertyValidator();
        $validator->initialize(static::createStub(ExecutionContextInterface::class));

        $this->expectExceptionObject(new UnexpectedTypeException('not-a-dto', ElementTypeSpecificationDto::class));
        $validator->validate('not-a-dto', new SlotRepeatOverProperty());
    }

    private static function repeatedSlot(string $over): SlotSpecificationDto
    {
        return new SlotSpecificationDto('entry', null, [], '', new SlotRepeatSpecificationDto(over: $over, as: 'item'));
    }

    /**
     * @param list<SlotSpecificationDto> $slots
     */
    private static function type(array $slots): ElementTypeSpecificationDto
    {
        return new ElementTypeSpecificationDto(
            'Listing',
            'A listing.',
            null,
            null,
            new CopilotSpecificationDto('Listing.', []),
            ['listing' => new PropertySpecificationDto('listing', 'array', false, false, 'Listing', 'Entries.', null, null, null, items: new PropertySpecificationDto('items', 'string', false, false, 'Entry', 'Entry.', null, null, null))],
            $slots,
        );
    }

    /**
     * @return list<array{string, string}>
     */
    private function violations(SlotSpecificationDto ...$slots): array
    {
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate(self::type(array_values($slots)));

        $actual = [];
        foreach ($violations as $violation) {
            $actual[] = [$violation->getPropertyPath(), (string) $violation->getMessage()];
        }

        return $actual;
    }
}
