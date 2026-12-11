<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Specification\Dto;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\SlotRepeatSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SlotRepeatSpecificationDto::class)]
class SlotRepeatSpecificationDtoTest extends TestCase
{
    public function testBuildsTheRepeatSpecification(): void
    {
        $dto = new SlotRepeatSpecificationDto(over: 'listing', as: 'product');

        static::assertEquals(new SlotRepeatSpecification('listing', 'product'), $dto->toSlotRepeatSpecification());
        static::assertCount(0, $this->validate($dto));
    }

    /**
     * @return iterable<string, array{SlotRepeatSpecificationDto, list<array{string, string}>}>
     */
    public static function rejectedRepeatProvider(): iterable
    {
        yield 'blank names are rejected' => [
            new SlotRepeatSpecificationDto(over: '', as: ''),
            [['over', 'This value should not be blank.'], ['as', 'This value should not be blank.']],
        ];

        yield 'a dot path is no top-level property' => [
            new SlotRepeatSpecificationDto(over: 'listing.entities', as: 'product'),
            [['over', 'must name a top-level property, not a dot path']],
        ];

        yield 'the item name carries no dot' => [
            new SlotRepeatSpecificationDto(over: 'listing', as: 'product.cover'),
            [['as', 'must be a name without dots']],
        ];
    }

    /**
     * @param list<array{string, string}> $expected
     */
    #[DataProvider('rejectedRepeatProvider')]
    public function testRejectsBlankAndDottedNames(SlotRepeatSpecificationDto $dto, array $expected): void
    {
        $actual = [];
        foreach ($this->validate($dto) as $violation) {
            $actual[] = [$violation->getPropertyPath(), (string) $violation->getMessage()];
        }

        static::assertSame($expected, $actual);
    }

    private function validate(SlotRepeatSpecificationDto $dto): ConstraintViolationListInterface
    {
        return Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($dto);
    }
}
