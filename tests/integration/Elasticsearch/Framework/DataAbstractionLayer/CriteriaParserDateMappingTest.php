<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Elasticsearch\Framework\DataAbstractionLayer;

use OpenSearch\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\CriteriaParser;
use Shopware\Elasticsearch\Framework\ElasticsearchFieldBuilder;

/**
 * @internal
 */
#[Package('framework')]
class CriteriaParserDateMappingTest extends TestCase
{
    use KernelTestBehaviour;

    /**
     * @return iterable<string, array{string}>
     */
    public static function dateFormatProvider(): iterable
    {
        yield 'index created before the mapping accepted milliseconds' => ['yyyy-MM-dd HH:mm:ss.000||strict_date_optional_time||epoch_millis'];
        yield 'index with the current mapping' => [ElasticsearchFieldBuilder::datetime()['format']];
    }

    #[DataProvider('dateFormatProvider')]
    public function testDateFiltersRunOnDocumentsIndexedBeforeAndAfterTheMillisecondFix(string $format): void
    {
        $client = static::getContainer()->get(Client::class);
        $parser = static::getContainer()->get(CriteriaParser::class);
        $definition = static::getContainer()->get(ProductDefinition::class);
        $context = Context::createDefaultContext();

        $prefix = static::getContainer()->getParameter('elasticsearch.index_prefix');
        static::assertIsString($prefix);
        $index = $prefix . '_date_mapping_' . Uuid::randomHex();

        $client->indices()->create([
            'index' => $index,
            'body' => ['mappings' => ['properties' => [
                'createdAt' => ['type' => 'date', 'format' => $format, 'ignore_malformed' => true],
            ]]],
        ]);

        try {
            $client->bulk([
                'index' => $index,
                'refresh' => true,
                'body' => [
                    ['index' => ['_id' => 'whole-second']],
                    ['createdAt' => '2019-01-03T10:11:00+00:00'],
                    ['index' => ['_id' => 'milliseconds']],
                    ['createdAt' => '2019-01-03T10:11:00.357+00:00'],
                ],
            ]);

            $cases = [
                'equals with milliseconds' => [new EqualsFilter('createdAt', '2019-01-03 10:11:00.357'), ['milliseconds']],
                'equals the whole second' => [new EqualsFilter('createdAt', '2019-01-03 10:11:00'), ['whole-second']],
                'equals any' => [new EqualsAnyFilter('createdAt', ['2019-01-03 10:11:00', '2019-01-03 10:11:00.357']), ['milliseconds', 'whole-second']],
                'range from the whole second' => [new RangeFilter('createdAt', [RangeFilter::GTE => '2019-01-03 10:11:00']), ['milliseconds', 'whole-second']],
                'range from within the second' => [new RangeFilter('createdAt', [RangeFilter::GTE => '2019-01-03 10:11:00.200']), ['milliseconds']],
            ];

            foreach ($cases as $case => [$filter, $expected]) {
                $result = $client->search([
                    'index' => $index,
                    'body' => ['query' => $parser->parseFilter($filter, $definition, ProductDefinition::ENTITY_NAME, $context)->toArray()],
                ]);

                $ids = array_column($result['hits']['hits'], '_id');
                sort($ids);

                static::assertSame($expected, $ids, $case);
            }
        } finally {
            $client->indices()->delete(['index' => $index]);
        }
    }
}
