<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Dbal;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityAggregator;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\DateHistogramAggregation;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(EntityAggregator::class)]
class EntityAggregatorTest extends TestCase
{
    #[DataProvider('weekProvider')]
    public function testFormatDateKeysAWeekByItsIsoWeekYear(string $date, string $expected): void
    {
        static::assertSame($expected, EntityAggregator::formatDate(DateHistogramAggregation::PER_WEEK, new \DateTime($date)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function weekProvider(): iterable
    {
        yield 'December day in week 1 of the next year' => ['2018-12-31 10:00:00', '2019 01'];
        yield 'January day in week 1' => ['2019-01-01 10:00:00', '2019 01'];
        yield 'mid-year day' => ['2019-06-15 10:00:00', '2019 24'];
        yield 'last Monday of a year in week 1 of the next year' => ['2019-12-30 10:00:00', '2020 01'];
        yield 'January day in week 53 of the previous year' => ['2021-01-01 10:00:00', '2020 53'];
    }
}
