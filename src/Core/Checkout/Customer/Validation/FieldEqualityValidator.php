<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Customer\Validation;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataValidationDefinition;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Symfony\Component\Validator\Constraints\EqualTo;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * @internal
 */
#[Package('checkout')]
final class FieldEqualityValidator
{
    /**
     * @param array<array-key, mixed> $data
     *
     * @throws ConstraintViolationException
     */
    public static function validate(array $data, string $field, DataValidationDefinition $definition): void
    {
        foreach ($definition->getProperty($field) as $constraint) {
            if (!$constraint instanceof EqualTo) {
                continue;
            }

            $value = $data[$field];
            $comparedValue = $data[$constraint->propertyPath ?? ''] ?? null;

            if ($value === $comparedValue) {
                return;
            }

            $message = str_replace('{{ compared_value }}', $comparedValue ?? '', $constraint->message);

            throw new ConstraintViolationException(
                new ConstraintViolationList([
                    new ConstraintViolation($message, $constraint->message, [], '', $field, $value),
                ]),
                $data,
            );
        }
    }
}
