<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Field\Flag;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\LegacyStorage;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(LegacyStorage::class)]
class LegacyStorageTest extends TestCase
{
    public function testDeclaresTheAuthoritativeLegacyColumn(): void
    {
        $flag = new LegacyStorage('cheapest_price');

        static::assertSame('cheapest_price', $flag->getStorageName());
        static::assertSame(['legacy_storage' => 'cheapest_price'], iterator_to_array($flag->parse()));
    }
}
