<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Overview;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewValues;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(LayoutOverviewValues::class)]
class LayoutOverviewValuesTest extends TestCase
{
    #[TestDox('formats a stored date as a date in UTC with its offset')]
    public function testFormatsAStoredDateInUtc(): void
    {
        static::assertSame('2026-03-01T09:30:00+00:00', LayoutOverviewValues::formatDate('2026-03-01 09:30:00.000'));
    }
}
