<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\CopilotSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\ElementTypeSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\PropertySpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\PreviewProperty;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\PreviewPropertyValidator;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(PreviewPropertyValidator::class)]
class PreviewPropertyValidatorTest extends TestCase
{
    #[DataProvider('acceptsValidDeclarationProvider')]
    public function testAcceptsValidDeclaration(ElementTypeSpecificationDto $dto): void
    {
        static::assertCount(0, $this->validateElementTypeSpecification($dto));
    }

    /**
     * @return iterable<string, array{ElementTypeSpecificationDto}>
     */
    public static function acceptsValidDeclarationProvider(): iterable
    {
        yield 'no preview property declared' => [
            self::createElementTypeSpecification(null, ['count' => self::createPropertySpecification('count', 'integer')]),
        ];

        yield 'names a plain string property' => [
            self::createElementTypeSpecification('title', ['title' => self::createPropertySpecification('title', 'string')]),
        ];

        yield 'names a translatable string property' => [
            self::createElementTypeSpecification('title', ['title' => self::createPropertySpecification('title', 'string', translatable: true)]),
        ];
    }

    public function testRejectsANameThatMatchesNoDeclaredProperty(): void
    {
        $violations = $this->validateElementTypeSpecification(self::createElementTypeSpecification('headline', ['title' => self::createPropertySpecification('title', 'string')]));

        static::assertCount(1, $violations);
        static::assertSame('previewProperty', $violations->get(0)->getPropertyPath());
        static::assertSame('previewProperty "headline" names no declared property', $violations->get(0)->getMessage());
    }

    public function testDoesNotResolveANameThroughNestedMembers(): void
    {
        $link = new PropertySpecificationDto('link', 'object', false, false, 'Link', 'Link.', null, null, null, [
            'label' => self::createPropertySpecification('label', 'string'),
        ]);
        $violations = $this->validateElementTypeSpecification(self::createElementTypeSpecification('label', ['link' => $link]));

        static::assertCount(1, $violations);
        static::assertSame('previewProperty "label" names no declared property', $violations->get(0)->getMessage());
    }

    /**
     * @param string|list<string> $type
     */
    #[DataProvider('rejectsNonStringPropertyProvider')]
    #[TestDox('rejects a preview property that is not a lone string: $_dataName')]
    public function testRejectsAPropertyThatIsNotALoneString(string|array $type): void
    {
        $violations = $this->validateElementTypeSpecification(self::createElementTypeSpecification('value', ['value' => self::createPropertySpecification('value', $type)]));

        static::assertCount(1, $violations);
        static::assertSame('previewProperty', $violations->get(0)->getPropertyPath());
        static::assertSame(
            'previewProperty "value" must name a property of the lone type "string"',
            $violations->get(0)->getMessage()
        );
    }

    /**
     * @return iterable<string, array{string|list<string>}>
     */
    public static function rejectsNonStringPropertyProvider(): iterable
    {
        yield 'another primitive' => ['integer'];
        yield 'a hydrated class' => ['Shopware\Core\Content\Media\MediaEntity'];
        yield 'a union that includes string' => [['string', 'integer']];
        // A one-member list still declares a union, so only the bare `string` declaration is accepted.
        yield 'a single-member list of string' => [['string']];
    }

    public function testLeavesABlankNameToTheNotBlankConstraint(): void
    {
        $violations = $this->validateElementTypeSpecification(self::createElementTypeSpecification('', ['title' => self::createPropertySpecification('title', 'string')]));

        static::assertCount(1, $violations);
        static::assertSame('previewProperty', $violations->get(0)->getPropertyPath());
        static::assertSame(NotBlank::IS_BLANK_ERROR, $violations->get(0)->getCode());
    }

    public function testThrowsOnWrongConstraintType(): void
    {
        $validator = new PreviewPropertyValidator();
        $validator->initialize(static::createStub(ExecutionContextInterface::class));

        $this->expectExceptionObject(new UnexpectedTypeException(new NotBlank(), PreviewProperty::class));
        $validator->validate(self::createElementTypeSpecification(null, []), new NotBlank());
    }

    public function testThrowsOnWrongValueType(): void
    {
        $validator = new PreviewPropertyValidator();
        $validator->initialize(static::createStub(ExecutionContextInterface::class));

        $this->expectExceptionObject(new UnexpectedTypeException('not-a-dto', ElementTypeSpecificationDto::class));
        $validator->validate('not-a-dto', new PreviewProperty());
    }

    /**
     * @param array<string, PropertySpecificationDto> $properties
     */
    private static function createElementTypeSpecification(?string $previewProperty, array $properties): ElementTypeSpecificationDto
    {
        return new ElementTypeSpecificationDto(
            'Tab',
            'A tab.',
            null,
            null,
            new CopilotSpecificationDto('Tab.', []),
            $properties,
            [],
            previewProperty: $previewProperty,
        );
    }

    /**
     * @param string|list<string> $type
     */
    private static function createPropertySpecification(string $name, string|array $type, bool $translatable = false): PropertySpecificationDto
    {
        return new PropertySpecificationDto($name, $type, false, $translatable, 'A title', 'A description.', null, null, null);
    }

    private function validateElementTypeSpecification(ElementTypeSpecificationDto $dto): ConstraintViolationListInterface
    {
        return Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator()
            ->validate($dto);
    }
}
