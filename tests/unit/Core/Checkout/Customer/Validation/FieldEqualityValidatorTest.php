<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\Validation\FieldEqualityValidator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataValidationDefinition;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Symfony\Component\Validator\Constraints\EqualTo;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(FieldEqualityValidator::class)]
class FieldEqualityValidatorTest extends TestCase
{
    #[DoesNotPerformAssertions]
    public function testAcceptsMatchingValueUsingTheFirstEqualityConstraint(): void
    {
        $definition = (new DataValidationDefinition())->add(
            'email',
            new NotBlank(),
            new EqualTo(propertyPath: 'confirmation'),
            new EqualTo(propertyPath: 'unrelated'),
        );

        FieldEqualityValidator::validate([
            'email' => 'new@example.com',
            'confirmation' => 'new@example.com',
        ], 'email', $definition);
    }

    #[DoesNotPerformAssertions]
    public function testSkipsFieldWithoutAnEqualityConstraint(): void
    {
        $definition = (new DataValidationDefinition())->add('email', new NotBlank());

        FieldEqualityValidator::validate([], 'email', $definition);
        FieldEqualityValidator::validate([], 'otherField', $definition);
    }

    /**
     * @param array<string, string|null> $input
     */
    #[DataProvider('provideRejectedConfirmations')]
    public function testReportsConfirmationViolation(array $input, EqualTo $constraint, string $expectedMessage): void
    {
        $definition = (new DataValidationDefinition())->add('email', $constraint);
        $data = ['email' => 'new@example.com', ...$input];

        try {
            FieldEqualityValidator::validate($data, 'email', $definition);
            static::fail('Expected an equality constraint violation.');
        } catch (ConstraintViolationException $exception) {
            $violations = $exception->getViolations();
            static::assertCount(1, $violations);
            $violation = $violations->get(0);
            static::assertSame($expectedMessage, $violation->getMessage());
            static::assertSame($constraint->message, $violation->getMessageTemplate());
            static::assertSame('email', $violation->getPropertyPath());
            static::assertSame('new@example.com', $violation->getInvalidValue());
            static::assertSame($data, $exception->getInputData());
        }
    }

    /**
     * @return iterable<string, array{array<string, string|null>, EqualTo, string}>
     */
    public static function provideRejectedConfirmations(): iterable
    {
        yield 'different confirmation' => [
            ['confirmation' => 'other@example.com'],
            new EqualTo(propertyPath: 'confirmation', message: 'Expected {{ compared_value }}.'),
            'Expected other@example.com.',
        ];

        yield 'missing confirmation' => [
            [],
            new EqualTo(propertyPath: 'confirmation'),
            'This value should be equal to .',
        ];

        yield 'null confirmation' => [
            ['confirmation' => null],
            new EqualTo(propertyPath: 'confirmation'),
            'This value should be equal to .',
        ];

        yield 'constraint without a property path' => [
            [],
            new EqualTo(value: 'new@example.com'),
            'This value should be equal to .',
        ];
    }
}
