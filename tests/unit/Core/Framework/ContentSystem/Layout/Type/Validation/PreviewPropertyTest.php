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
    public function testTargetsTheClass(): void
    {
        static::assertSame(Constraint::CLASS_CONSTRAINT, (new PreviewProperty())->getTargets());
    }
}
