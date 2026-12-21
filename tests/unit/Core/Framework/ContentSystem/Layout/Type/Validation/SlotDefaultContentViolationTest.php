<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\SlotDefaultContentViolation;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SlotDefaultContentViolation::class)]
class SlotDefaultContentViolationTest extends TestCase
{
    #[TestDox('names the type, its source and the slot whose default content the message rejects')]
    public function testKeepsTheTypeSlotAndMessage(): void
    {
        $violation = new SlotDefaultContentViolation('Sw:Product:Card', 'Storefront', 'footer', 'component "Sw:Product:Box" is not registered');

        static::assertSame('Sw:Product:Card', $violation->typeName);
        static::assertSame('Storefront', $violation->typeSource);
        static::assertSame('footer', $violation->slotName);
        static::assertSame('component "Sw:Product:Box" is not registered', $violation->message);
    }
}
