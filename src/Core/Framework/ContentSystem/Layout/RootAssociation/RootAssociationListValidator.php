<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\RootAssociation;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * A value that is not a list is one violation on the value; in a list, every entry that is not a string of path
 * shape is a violation on that entry.
 *
 * @internal
 */
#[Package('framework')]
final class RootAssociationListValidator extends ConstraintValidator
{
    public function __construct(
        private readonly RootAssociationPathRule $rule,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof RootAssociationList) {
            throw new UnexpectedTypeException($constraint, RootAssociationList::class); // @phpstan-ignore shopware.domainException (Symfony ConstraintValidator convention)
        }

        if ($value === null) {
            return;
        }

        if (!\is_array($value) || !array_is_list($value)) {
            $this->context->buildViolation($constraint->listMessage)
                ->setCode(RootAssociationList::INVALID_ERROR)
                ->addViolation();

            return;
        }

        foreach ($value as $index => $path) {
            if (\is_string($path) && $this->rule->isValidPath($path)) {
                continue;
            }

            $this->context->buildViolation($constraint->pathMessage)
                ->atPath('[' . $index . ']')
                ->setParameter('{{ path }}', $this->formatValue($path))
                ->setInvalidValue($path)
                ->setCode(RootAssociationList::INVALID_ERROR)
                ->addViolation();
        }
    }
}
