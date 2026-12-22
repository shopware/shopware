<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Validation;

use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\ElementTypeSpecificationDto;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * `meta.previewProperty` must name a declared top-level property of the lone type `string`, because editor UIs
 * print its value as the name of an element instance. A union, `[string]` included, is rejected like in
 * {@see InlineMappableTypeValidator}; `translatable` is allowed.
 *
 * @internal only for use by the content-system element types
 */
#[Package('framework')]
final class PreviewPropertyValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof PreviewProperty) {
            throw new UnexpectedTypeException($constraint, PreviewProperty::class); // @phpstan-ignore shopware.domainException (Symfony ConstraintValidator convention)
        }

        if (!$value instanceof ElementTypeSpecificationDto) {
            throw new UnexpectedTypeException($value, ElementTypeSpecificationDto::class); // @phpstan-ignore shopware.domainException (Symfony ConstraintValidator convention)
        }

        // A blank name is reported by the NotBlank constraint on the field itself.
        if ($value->previewProperty === null || $value->previewProperty === '') {
            return;
        }

        $property = $value->properties[$value->previewProperty] ?? null;

        if ($property === null) {
            $this->context->buildViolation($constraint->unknownMessage)
                ->setParameter('{{ property }}', $value->previewProperty)
                ->atPath('previewProperty')
                ->addViolation();

            return;
        }

        if ($property->type !== 'string') {
            $this->context->buildViolation($constraint->typeMessage)
                ->setParameter('{{ property }}', $value->previewProperty)
                ->atPath('previewProperty')
                ->addViolation();
        }
    }
}
