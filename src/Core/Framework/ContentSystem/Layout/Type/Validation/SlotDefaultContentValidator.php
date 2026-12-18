<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Validation;

use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\SlotSpecificationDto;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * @internal only for use by the content-system element types
 */
#[Package('framework')]
final class SlotDefaultContentValidator extends ConstraintValidator
{
    private const NODE_KEYS = ['component', 'properties', 'slots'];

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof SlotDefaultContent) {
            // SAFETY: Symfony expects UnexpectedTypeException from a validator handed a foreign constraint, so no domain exception applies.
            throw new UnexpectedTypeException($constraint, SlotDefaultContent::class); // @phpstan-ignore shopware.domainException (Symfony ConstraintValidator convention)
        }

        if (!$value instanceof SlotSpecificationDto) {
            // SAFETY: Symfony expects UnexpectedTypeException from a validator handed a foreign value, so no domain exception applies.
            throw new UnexpectedTypeException($value, SlotSpecificationDto::class); // @phpstan-ignore shopware.domainException (Symfony ConstraintValidator convention)
        }

        $nodes = $value->defaultContent;

        if (!array_is_list($nodes)) {
            $this->context->buildViolation($constraint->listMessage)->atPath('defaultContent')->addViolation();

            return;
        }

        if ($value->maxElements !== null && \count($nodes) > $value->maxElements) {
            $this->context->buildViolation($constraint->maxElementsMessage)
                ->setParameter('{{ count }}', (string) \count($nodes))
                ->setParameter('{{ limit }}', (string) $value->maxElements)
                ->atPath('defaultContent')
                ->addViolation();
        }

        foreach ($nodes as $index => $node) {
            $path = \sprintf('defaultContent[%d]', $index);
            $this->validateNode($node, $path, $constraint);

            $component = \is_array($node) ? ($node['component'] ?? null) : null;

            if (\is_string($component) && $value->allowList !== [] && !\in_array($component, $value->allowList, true)) {
                $this->context->buildViolation($constraint->allowListMessage)
                    ->setParameter('{{ component }}', $component)
                    ->atPath($path . '.component')
                    ->addViolation();
            }
        }
    }

    private function validateNode(mixed $node, string $path, SlotDefaultContent $constraint): void
    {
        if (!\is_array($node) || ($node !== [] && array_is_list($node))) {
            $this->context->buildViolation($constraint->nodeMessage)->atPath($path)->addViolation();

            return;
        }

        $unknownKeys = array_diff(array_map(strval(...), array_keys($node)), self::NODE_KEYS);

        if ($unknownKeys !== []) {
            $this->context->buildViolation($constraint->keysMessage)
                ->setParameter('{{ keys }}', implode(', ', $unknownKeys))
                ->atPath($path)
                ->addViolation();
        }

        $component = $node['component'] ?? null;

        if (!\is_string($component) || trim($component) === '') {
            $this->context->buildViolation($constraint->componentMessage)->atPath($path . '.component')->addViolation();
        }

        $properties = $node['properties'] ?? [];

        if (!\is_array($properties) || !$this->isStringKeyed($properties)) {
            $this->context->buildViolation($constraint->propertiesMessage)->atPath($path . '.properties')->addViolation();
        }

        $slots = $node['slots'] ?? [];

        if (!\is_array($slots) || !$this->isStringKeyed($slots)) {
            $this->context->buildViolation($constraint->slotsMessage)->atPath($path . '.slots')->addViolation();

            return;
        }

        foreach ($slots as $slot => $children) {
            if (!\is_array($children) || !array_is_list($children)) {
                $this->context->buildViolation($constraint->slotsMessage)->atPath(\sprintf('%s.slots[%s]', $path, $slot))->addViolation();

                continue;
            }

            foreach ($children as $index => $child) {
                $this->validateNode($child, \sprintf('%s.slots[%s][%d]', $path, $slot, $index), $constraint);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $map
     */
    private function isStringKeyed(array $map): bool
    {
        foreach (array_keys($map) as $key) {
            if (!\is_string($key)) {
                return false;
            }
        }

        return true;
    }
}
