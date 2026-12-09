<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\SalesChannel\Listing\ProductListingResult;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\CopilotSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\ElementTypeSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\PropertySpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\SlotRepeatSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\SlotSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\SlotRepeatOverProperty;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\SlotRepeatOverPropertyValidator;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;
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
     * @return iterable<string, array{string|list<string>}>
     */
    public static function collectionTypeProvider(): iterable
    {
        yield 'an array' => ['array'];
        yield 'an entity search result, iterated through its entities' => [ProductListingResult::class];
        yield 'an entity collection' => [SalesChannelProductCollection::class];
        yield 'an entity search result, accepted by its class and not by its iterator, which 6.8 removes' => [EntitySearchResult::class];
        yield 'a Traversable interface' => [\IteratorAggregate::class];
        yield 'a union with one collection member' => [['string', 'array']];
    }

    /**
     * @param string|list<string> $type
     */
    #[DataProvider('collectionTypeProvider')]
    #[TestDox('accepts a repeat over $_dataName')]
    public function testAcceptsARepeatOverAPropertyThatCanHoldACollection(string|array $type): void
    {
        static::assertSame([], $this->violations(self::repeatedSlot('collection'), collectionType: $type));
    }

    /**
     * @return iterable<string, array{string|list<string>, string}>
     */
    public static function nonCollectionTypeProvider(): iterable
    {
        yield 'a primitive' => ['string', 'string'];
        yield 'a structured object, whose declared members are no items' => ['object', 'object'];
        yield 'a union of primitives' => [['string', 'integer'], 'string|integer'];
        yield 'a class that is not Traversable' => [Struct::class, Struct::class];
        yield 'a class that does not exist' => ['Shopware\\Missing\\Collection', 'Shopware\\Missing\\Collection'];
    }

    /**
     * @param string|list<string> $type
     */
    #[DataProvider('nonCollectionTypeProvider')]
    #[TestDox('rejects a repeat over $_dataName at type load')]
    public function testRejectsARepeatOverAPropertyThatCannotHoldACollection(string|array $type, string $renderedType): void
    {
        static::assertSame(
            [['slots[0].repeat.over', \sprintf('repeat.over "collection" must name a property that can hold a collection (an array, an EntitySearchResult or a Traversable class), not "%s"', $renderedType)]],
            $this->violations(self::repeatedSlot('collection'), collectionType: $type),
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
     * @param string|list<string> $collectionType
     */
    private static function type(array $slots, string|array $collectionType = 'array'): ElementTypeSpecificationDto
    {
        $entry = new PropertySpecificationDto('items', 'string', false, false, 'Entry', 'Entry.', null, null, null);

        return new ElementTypeSpecificationDto(
            'Listing',
            'A listing.',
            null,
            null,
            new CopilotSpecificationDto('Listing.', []),
            [
                'listing' => new PropertySpecificationDto('listing', 'array', false, false, 'Listing', 'Entries.', null, null, null, items: $entry),
                'collection' => new PropertySpecificationDto(
                    'collection',
                    $collectionType,
                    false,
                    false,
                    'Collection',
                    'Entries.',
                    null,
                    null,
                    null,
                    properties: \in_array('object', (array) $collectionType, true) ? ['entry' => $entry] : null,
                    items: \in_array('array', (array) $collectionType, true) ? $entry : null,
                ),
            ],
            $slots,
        );
    }

    /**
     * @param string|list<string> $collectionType
     *
     * @return list<array{string, string}>
     */
    private function violations(SlotSpecificationDto $slot, ?SlotSpecificationDto $secondSlot = null, string|array $collectionType = 'array'): array
    {
        $slots = $secondSlot === null ? [$slot] : [$slot, $secondSlot];
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate(self::type($slots, $collectionType));

        $actual = [];
        foreach ($violations as $violation) {
            $actual[] = [$violation->getPropertyPath(), (string) $violation->getMessage()];
        }

        return $actual;
    }
}
