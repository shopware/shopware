<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\SlotRepeatOverProperty;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraint;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SlotRepeatOverProperty::class)]
class SlotRepeatOverPropertyTest extends TestCase
{
    public function testDeclaresItsClassTargetAndMessage(): void
    {
        $constraint = new SlotRepeatOverProperty();

        static::assertSame(Constraint::CLASS_CONSTRAINT, $constraint->getTargets());
        static::assertSame('repeat.over "{{ over }}" must name a top-level property declared by this type', $constraint->undeclaredMessage);
    }
}
