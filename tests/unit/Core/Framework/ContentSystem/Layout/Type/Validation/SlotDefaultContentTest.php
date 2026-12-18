<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\SlotDefaultContent;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraint;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SlotDefaultContent::class)]
class SlotDefaultContentTest extends TestCase
{
    public function testTargetsTheSlotDeclaration(): void
    {
        static::assertSame(Constraint::CLASS_CONSTRAINT, (new SlotDefaultContent())->getTargets());
    }
}
