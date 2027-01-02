<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Dbal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\CriteriaQueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityAggregator;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\UpdatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Aggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\DateHistogramAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\BucketResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\DateHistogramResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\EntityScoreQueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\SearchTermInterpreter;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\Doctrine\FakeResultFactory;
use Symfony\Component\Validator\Validator\ValidatorInterface;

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

    /**
     * @param DateHistogramAggregation::PER_* $interval
     */
    #[DataProvider('intervalProvider')]
    public function testDateHistogramMergesTheRowsOfAnIntervalThatABucketSubAggregationSplits(
        string $interval,
        string $first,
        string $second,
        string $expectedKey,
        ?string $format = null,
    ): void {
        $histogram = $this->aggregate(
            new DateHistogramAggregation('histogram', 'updatedAt', $interval, null, new TermsAggregation('manufacturers', 'manufacturerId'), $format),
            [
                ['histogram.key' => $first, 'histogram.count' => '2', 'manufacturers.key' => 'm1', 'manufacturers.count' => '2'],
                ['histogram.key' => $second, 'histogram.count' => '1', 'manufacturers.key' => 'm2', 'manufacturers.count' => '1'],
            ],
        );

        static::assertInstanceOf(DateHistogramResult::class, $histogram);
        static::assertSame([[$expectedKey, 3]], self::bucketCounts($histogram));

        $manufacturers = $histogram->get($expectedKey)?->getResult();
        static::assertInstanceOf(TermsResult::class, $manufacturers);
        static::assertSame([['m1', 2], ['m2', 1]], self::bucketCounts($manufacturers));
    }

    /**
     * @return iterable<string, array{DateHistogramAggregation::PER_*, string, string, string, 4?: string}>
     */
    public static function intervalProvider(): iterable
    {
        yield 'minute' => [DateHistogramAggregation::PER_MINUTE, '2019-01-05 10:11:05', '2019-01-05 10:11:40', '2019-01-05 10:11:00'];
        yield 'hour' => [DateHistogramAggregation::PER_HOUR, '2019-01-05 10:11:00', '2019-01-05 10:45:00', '2019-01-05 10:00:00'];
        yield 'day' => [DateHistogramAggregation::PER_DAY, '2019-01-05 08:00:00', '2019-01-05 17:00:00', '2019-01-05 00:00:00'];
        yield 'week' => [DateHistogramAggregation::PER_WEEK, '2019-01-07 10:00:00', '2019-01-09 10:00:00', '2019 02'];
        yield 'month' => [DateHistogramAggregation::PER_MONTH, '2019-01-05 10:00:00', '2019-01-20 10:00:00', '2019-01-01 00:00:00'];
        yield 'quarter' => [DateHistogramAggregation::PER_QUARTER, '2019-01-05 10:00:00', '2019-03-20 10:00:00', '2019 1'];
        yield 'year' => [DateHistogramAggregation::PER_YEAR, '2019-01-05 10:00:00', '2019-11-20 10:00:00', '2019-01-01 00:00:00'];
        yield 'month with custom format' => [DateHistogramAggregation::PER_MONTH, '2019-01-05 10:00:00', '2019-01-20 10:00:00', 'January 2019', 'F Y'];
        yield 'hour with a finer format is keyed by its first minute' => [DateHistogramAggregation::PER_HOUR, '2019-01-05 10:11:00', '2019-01-05 10:45:00', '2019-01-05 10:00', 'Y-m-d H:i'];
        yield 'week with a finer format is keyed by its Monday' => [DateHistogramAggregation::PER_WEEK, '2019-01-13 10:00:00', '2019-01-09 10:00:00', '2019-01-07 00:00', 'Y-m-d H:i'];
        yield 'week with a finer format that starts in the previous year' => [DateHistogramAggregation::PER_WEEK, '2021-01-01 10:00:00', '2021-01-03 10:00:00', '2020-12-28 00:00', 'Y-m-d H:i'];
        yield 'month with a finer format is keyed by its first day' => [DateHistogramAggregation::PER_MONTH, '2019-01-05 10:00:00', '2019-01-20 10:00:00', '2019-01-01 00:00', 'Y-m-d H:i'];
        yield 'quarter with a finer format is keyed by its first day' => [DateHistogramAggregation::PER_QUARTER, '2019-12-31 10:00:00', '2019-11-20 10:00:00', '2019-10-01 00:00', 'Y-m-d H:i'];
        yield 'year with a finer format is keyed by its first day' => [DateHistogramAggregation::PER_YEAR, '2019-02-05 10:00:00', '2019-11-20 10:00:00', '2019-01-01 00:00', 'Y-m-d H:i'];
    }

    public function testDateHistogramHasNoBucketForRowsWithoutADate(): void
    {
        $histogram = $this->aggregate(
            new DateHistogramAggregation('histogram', 'updatedAt', DateHistogramAggregation::PER_MONTH),
            [
                ['histogram.key' => null, 'histogram.count' => '1'],
                ['histogram.key' => '2019-01-05 10:00:00', 'histogram.count' => '3'],
            ],
        );

        static::assertInstanceOf(DateHistogramResult::class, $histogram);
        static::assertSame([['2019-01-01 00:00:00', 3]], self::bucketCounts($histogram));
    }

    public function testDateHistogramInsideTermsKeepsRowsWithoutADateInTheTermsCount(): void
    {
        $manufacturers = $this->aggregate(
            new TermsAggregation('manufacturers', 'manufacturerId', null, null, new DateHistogramAggregation('histogram', 'updatedAt', DateHistogramAggregation::PER_MONTH)),
            [
                ['manufacturers.key' => 'm2', 'manufacturers.count' => '1', 'histogram.key' => null, 'histogram.count' => '1'],
                ['manufacturers.key' => 'm2', 'manufacturers.count' => '1', 'histogram.key' => '2019-01-20 10:00:00', 'histogram.count' => '1'],
            ],
        );

        static::assertInstanceOf(TermsResult::class, $manufacturers);
        static::assertSame([['m2', 2]], self::bucketCounts($manufacturers));

        $histogram = $manufacturers->get('m2')?->getResult();
        static::assertInstanceOf(DateHistogramResult::class, $histogram);
        static::assertSame([['2019-01-01 00:00:00', 1]], self::bucketCounts($histogram));
    }

    /**
     * @param list<array<string, string|null>> $rows
     */
    private function aggregate(Aggregation $aggregation, array $rows): ?AggregationResult
    {
        $connection = static::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $connection->method('executeQuery')->willReturnCallback(static fn (): Result => FakeResultFactory::createResult($rows, $connection));

        $criteriaQueryBuilder = static::createStub(CriteriaQueryBuilder::class);
        $criteriaQueryBuilder->method('build')->willReturnArgument(0);

        $aggregator = new EntityAggregator(
            $connection,
            new EntityDefinitionQueryHelper(),
            static::createStub(DefinitionInstanceRegistry::class),
            $criteriaQueryBuilder,
            false,
            static::createStub(SearchTermInterpreter::class),
            static::createStub(EntityScoreQueryBuilder::class),
        );

        $registry = new StaticDefinitionInstanceRegistry(
            [EntityAggregatorTestDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );

        $criteria = new Criteria();
        $criteria->addAggregation($aggregation);

        return $aggregator
            ->aggregate($registry->get(EntityAggregatorTestDefinition::class), $criteria, Context::createDefaultContext())
            ->get($aggregation->getName());
    }

    /**
     * @return list<array{string|null, int}>
     */
    private static function bucketCounts(BucketResult $result): array
    {
        return array_map(static fn (Bucket $bucket): array => [$bucket->getKey(), $bucket->getCount()], $result->getBuckets());
    }
}

/**
 * @internal
 */
class EntityAggregatorTestDefinition extends EntityDefinition
{
    public function getEntityName(): string
    {
        return 'entity_aggregator_test';
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            new UpdatedAtField(),
            new IdField('manufacturer_id', 'manufacturerId'),
        ]);
    }
}
