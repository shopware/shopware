<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\PreviewProperty;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraint;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(PreviewProperty::class)]
class PreviewPropertyTest extends TestCase
{
    public function testDeclaresItsClassTargetAndBothValidationMessages(): void
    {
        $constraint = new PreviewProperty();

        static::assertSame(Constraint::CLASS_CONSTRAINT, $constraint->getTargets());
        static::assertSame('previewProperty "{{ property }}" names no declared property', $constraint->unknownMessage);
        static::assertSame('previewProperty "{{ property }}" must name a property of the lone type "string"', $constraint->typeMessage);
    }
}
