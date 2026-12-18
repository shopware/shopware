<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeConstraints;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Validation\LayoutGate;
use Shopware\Core\Framework\ContentSystem\Validation\ViolationConstraintMapper;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The well-formedness admission of a layout tree, one rule shared by both write paths. A layout write runs its steps
 * in separate DAL phases: {@see normalize()} in the field serializer, {@see constraints()} in field validation and
 * {@see wellFormednessViolations()} in the gate. {@see admit()} runs the same steps in that order for a draft
 * revision and rejects a tree with the error a layout write gives it: one {@see WriteConstraintViolationException}
 * whose violations carry the same codes and pointers.
 *
 * @internal
 */
#[Package('framework')]
final readonly class LayoutAdmission
{
    /**
     * The write path of the one row a layout update writes, so a draft rejection points where a live one does.
     */
    private const WRITE_PATH = '/0';

    public function __construct(
        private StoredTreeCodec $treeCodec,
        private LayoutWriteBoundary $writeBoundary,
        private StoredTreeConstraints $treeConstraints,
        private ValidatorInterface $validator,
        private LayoutGate $gate,
        private ViolationConstraintMapper $violationMapper,
    ) {
    }

    /**
     * The write boundary. A client defect, a repeated element id included, is the rejection of the field `$fieldKey`;
     * an internal fault, such as a registry that cannot load, propagates unchanged.
     */
    public function normalize(StoredTree $tree, string $fieldKey, mixed $value, string $writePath): StoredTree
    {
        try {
            return $this->writeBoundary->apply($tree);
        } catch (ContentSystemException $exception) {
            if (!ContentSystemException::isClientDefect($exception) && $exception->getErrorCode() !== ContentSystemException::INVALID_LAYOUT_STRUCTURE) {
                throw $exception;
            }

            throw ContentSystemException::layoutWriteRejection($exception, $fieldKey, $value, $writePath);
        }
    }

    /**
     * The constraint descriptor of the encoded tree, and the `NotBlank` a `Required` layout field adds.
     *
     * @return list<Constraint>
     */
    public function constraints(bool $required): array
    {
        $constraints = $this->treeConstraints->build();

        if ($required) {
            $constraints[] = new NotBlank();
        }

        return $constraints;
    }

    /**
     * @param list<StoredElement> $roots
     */
    public function wellFormednessViolations(array $roots): ConstraintViolationList
    {
        return $this->violationMapper->toConstraintViolationList($this->gate->wellFormedness($roots)->intrinsicErrors());
    }

    /**
     * Admits `$tree` as a layout write admits the field `$fieldKey`, without the resolvability step only publishing
     * enforces. As in a layout write, the gate never runs past a constraint violation.
     *
     * @return list<StoredElement>
     */
    public function admit(StoredTree $tree, string $fieldKey, bool $required): array
    {
        $tree = $this->normalize($tree, $fieldKey, $this->treeCodec->encode($tree->roots), self::WRITE_PATH);

        $violations = $this->constraintViolations($this->treeCodec->encode($tree->roots), $fieldKey, $required);

        if ($violations->count() === 0) {
            $violations = $this->wellFormednessViolations($tree->roots);
        }

        if ($violations->count() > 0) {
            throw ContentSystemException::layoutAdmissionRejection($violations, self::WRITE_PATH);
        }

        return $tree->roots;
    }

    /**
     * Points each violation into the field as the DAL's field validation does, see
     * {@see \Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\AbstractFieldSerializer::validate()}.
     *
     * @param list<array<string, mixed>> $encoded
     */
    private function constraintViolations(array $encoded, string $fieldKey, bool $required): ConstraintViolationList
    {
        $pointed = new ConstraintViolationList();

        foreach ($this->constraints($required) as $constraint) {
            foreach ($this->validator->validate($encoded, $constraint) as $violation) {
                $property = trim(str_replace('][', '/', $violation->getPropertyPath()), '][');

                $pointed->add(new ConstraintViolation(
                    $violation->getMessage(),
                    $violation->getMessageTemplate(),
                    $violation->getParameters(),
                    $violation->getRoot(),
                    '/' . $fieldKey . ($property !== '' ? '/' . $property : ''),
                    $violation->getInvalidValue(),
                    $violation->getPlural(),
                    $violation->getCode(),
                    $violation->getConstraint(),
                    $violation->getCause(),
                ));
            }
        }

        return $pointed;
    }
}
