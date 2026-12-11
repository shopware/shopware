<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Validation;

use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\ElementTypeSpecificationDto;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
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
            if ($over === null || $over === '' || str_contains($over, '.')) {
                continue;
            }

            $property = $value->properties[$over] ?? null;

            if ($property === null) {
                $this->context->buildViolation($constraint->undeclaredMessage)
                    ->setParameter('{{ over }}', $over)
                    ->atPath(\sprintf('slots[%d].repeat.over', $index))
                    ->addViolation();

                continue;
            }

            if ($this->canHoldCollection($property->type)) {
                continue;
            }

            $this->context->buildViolation($constraint->notCollectionMessage)
                ->setParameter('{{ over }}', $over)
                ->setParameter('{{ type }}', \is_array($property->type) ? implode('|', $property->type) : $property->type)
                ->atPath(\sprintf('slots[%d].repeat.over', $index))
                ->addViolation();
        }
    }

    /**
     * Mirrors what the item loop of `ContextDeliveryResolver` iterates: an array, an `EntitySearchResult` through its
     * entities, which stays a collection even once it is no longer `Traversable` itself, or any other `Traversable`.
     * A structured `object` declares named members, not items, and an unknown class cannot be checked, so neither
     * counts.
     *
     * @param string|list<string> $type
     */
    private function canHoldCollection(string|array $type): bool
    {
        foreach ((array) $type as $member) {
            if ($member === 'array') {
                return true;
            }

            if (!class_exists($member) && !interface_exists($member)) {
                continue;
            }

            if (is_a($member, EntitySearchResult::class, true) || is_a($member, \Traversable::class, true)) {
                return true;
            }
        }

        return false;
    }
}
