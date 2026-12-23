<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\GeneratedDefaultTaxRatesMigration;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(GeneratedDefaultTaxRatesMigration::class)]
class GeneratedDefaultTaxRatesMigrationTest extends TestCase
{
    public function testCarriesClassNameMigrationAndTest(): void
    {
        $generated = new GeneratedDefaultTaxRatesMigration('Migration1DefaultTaxRates', '<?php // migration', '<?php // test');

        static::assertSame('Migration1DefaultTaxRates', $generated->className);
        static::assertSame('<?php // migration', $generated->migration);
        static::assertSame('<?php // test', $generated->test);
    }
}
