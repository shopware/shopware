<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Validation;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraint;

/**
 * @internal only for use by the content-system element types
 */
#[Package('framework')]
#[\Attribute(\Attribute::TARGET_CLASS)]
final class PreviewProperty extends Constraint
{
    public string $unknownMessage = 'previewProperty "{{ property }}" names no declared property';

    public string $typeMessage = 'previewProperty "{{ property }}" must name a property of the lone type "string"';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
