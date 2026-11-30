<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Validation;

use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\ElementTypeSpecificationDto;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * @internal only for use by the content-system element types
 */
#[Package('framework')]
final class SlotRepeatOverPropertyValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof SlotRepeatOverProperty) {
            // SAFETY: Symfony expects UnexpectedTypeException from a validator handed a foreign constraint, so no domain exception applies.
            throw new UnexpectedTypeException($constraint, SlotRepeatOverProperty::class); // @phpstan-ignore shopware.domainException (Symfony ConstraintValidator convention)
        }

        if (!$value instanceof ElementTypeSpecificationDto) {
            // SAFETY: Symfony expects UnexpectedTypeException from a validator handed a foreign value, so no domain exception applies.
            throw new UnexpectedTypeException($value, ElementTypeSpecificationDto::class); // @phpstan-ignore shopware.domainException (Symfony ConstraintValidator convention)
        }

        foreach ($value->slots as $index => $slot) {
            $over = $slot->repeat?->over;

            // WHY: SlotRepeatSpecificationDto already reports a blank or dotted `over`, so each defect reports once.
            if ($over === null || $over === '' || str_contains($over, '.') || \array_key_exists($over, $value->properties)) {
                continue;
            }

            $this->context->buildViolation($constraint->undeclaredMessage)
                ->setParameter('{{ over }}', $over)
                ->atPath(\sprintf('slots[%d].repeat.over', $index))
                ->addViolation();
        }
    }
}
