<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\Tax;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Tax\TaxEntity;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TaxEntity::class)]
class TaxEntityTest extends TestCase
{
    public function testTechnicalNameIsNullByDefault(): void
    {
        static::assertNull((new TaxEntity())->getTechnicalName());
    }

    public function testTechnicalNameRoundTrip(): void
    {
        $tax = new TaxEntity();
        $tax->setTechnicalName('standard_rate');

        static::assertSame('standard_rate', $tax->getTechnicalName());

        $tax->setTechnicalName(null);

        static::assertNull($tax->getTechnicalName());
    }
}
