<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Validation;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraint;

/**
 * @internal only for use by the content-system element types
 */
#[Package('framework')]
#[\Attribute(\Attribute::TARGET_CLASS)]
final class SlotRepeatOverProperty extends Constraint
{
    public string $undeclaredMessage = 'repeat.over "{{ over }}" must name a top-level property declared by this type';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
