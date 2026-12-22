<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Event\ElasticsearchCustomFieldsMappingEvent;
use Shopware\Elasticsearch\Framework\ElasticsearchIndexingUtils;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ElasticsearchIndexingUtils::class)]
class ElasticsearchIndexingUtilsTest extends TestCase
{
    public function testGetCustomFieldTypes(): void
    {
        $dispatcher = new EventDispatcher();

        $customFieldsMappingEventDispatched = 0;

        $dispatcher->addListener(ElasticsearchCustomFieldsMappingEvent::class, static function (ElasticsearchCustomFieldsMappingEvent $event) use (&$customFieldsMappingEventDispatched): void {
            ++$customFieldsMappingEventDispatched;
        });

        $parameterBag = new ParameterBag(['elasticsearch.product.custom_fields_mapping' => [
            'cf_foo' => 'text',
            'cf_baz' => 'int',
        ]]);

        $connection = $this->createMock(Connection::class);

        // Mock the private fetch methods via fetchFirstColumn (called twice for sorting and stream)
        $connection->expects($this->exactly(2))
            ->method('fetchFirstColumn')
            ->willReturn([]);

        $connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->willReturn([
                'cf_bool' => 'bool',
            ]);

        $utils = new ElasticsearchIndexingUtils(
            $connection,
            $dispatcher,
            $parameterBag,
        );

        // run twice to make sure memoize works
        $formatted = $utils->getCustomFieldTypes(ProductDefinition::ENTITY_NAME, new Context(new SystemSource()));
        $utils->getCustomFieldTypes(ProductDefinition::ENTITY_NAME, new Context(new SystemSource()));

        static::assertSame([
            'cf_bool' => 'bool',
            'cf_foo' => 'text',
            'cf_baz' => 'int',
        ], $formatted);
    }

    public function testGetCustomFieldTypesOnlyReturnsSearchableFields(): void
    {
        $dispatcher = new EventDispatcher();
        $parameterBag = new ParameterBag([]);

        $connection = $this->createMock(Connection::class);

        // Mock the private fetch methods
        $connection->expects($this->exactly(2))
            ->method('fetchFirstColumn')
            ->willReturn([]);

        $connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->with(
                static::callback(static function (string $sql): bool {
                    return str_contains($sql, 'custom_field.include_in_search = 1')
                        && str_contains($sql, 'custom_field.active = 1');
                }),
                static::anything(),
                static::anything()
            )
            ->willReturn([
                'searchable_field' => 'text',
            ]);

        $utils = new ElasticsearchIndexingUtils(
            $connection,
            $dispatcher,
            $parameterBag,
        );

        $result = $utils->getCustomFieldTypes(ProductDefinition::ENTITY_NAME, new Context(new SystemSource()));

        static::assertSame([
            'searchable_field' => 'text',
        ], $result);
    }

    public function testGetCustomFieldTypesIncludesFieldsUsedInSortingAndStream(): void
    {
        $dispatcher = new EventDispatcher();
        $parameterBag = new ParameterBag([]);

        $connection = $this->createMock(Connection::class);

        // First call returns sorting JSON, second call returns stream api_filter JSON (with entity prefix)
        $connection->expects($this->exactly(2))
            ->method('fetchFirstColumn')
            ->willReturnOnConsecutiveCalls(
                [json_encode([['field' => 'customFields.sorting_field', 'order' => 'asc', 'priority' => 1, 'naturalSorting' => false]])],
                [json_encode([['type' => 'equals', 'field' => 'product.customFields.stream_field', 'value' => '1']])]
            );

        $connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->with(
                static::callback(static function (string $sql): bool {
                    return str_contains($sql, 'custom_field.name IN (:fields)');
                }),
                static::callback(static function (array $params): bool {
                    return \in_array('sorting_field', $params['fields'], true)
                        && \in_array('stream_field', $params['fields'], true);
                }),
                static::callback(static function (array $types): bool {
                    return isset($types['fields']) && $types['fields'] === ArrayParameterType::STRING;
                })
            )
            ->willReturn([
                'sorting_field' => 'int',
                'stream_field' => 'text',
            ]);

        $utils = new ElasticsearchIndexingUtils(
            $connection,
            $dispatcher,
            $parameterBag,
        );

        $result = $utils->getCustomFieldTypes(ProductDefinition::ENTITY_NAME, new Context(new SystemSource()));

        static::assertSame([
            'sorting_field' => 'int',
            'stream_field' => 'text',
        ], $result);
    }

    public function testStripText(): void
    {
        $input1 = '<p>This is <b>bold</b> text.</p>';
        $expected1 = 'This is bold text.';
        $result1 = ElasticsearchIndexingUtils::stripText($input1);
        static::assertSame($expected1, $result1);

        $input2 = 'This is a short text.';
        $result2 = ElasticsearchIndexingUtils::stripText($input2);
        static::assertSame($input2, $result2);

        $input3 = str_repeat('a', 32766);
        $result3 = ElasticsearchIndexingUtils::stripText($input3);
        static::assertSame($input3, $result3);

        $input4 = str_repeat('a', 33000);
        $expected4 = mb_substr($input4, 0, 32766);
        $result4 = ElasticsearchIndexingUtils::stripText($input4);
        static::assertSame($expected4, $result4);
    }

    public function testStripTextKeepsEntitiesAndWhitespace(): void
    {
        static::assertSame('Tom &amp; Jerry  &lt;b&gt;', ElasticsearchIndexingUtils::stripText('Tom &amp; Jerry  &lt;b&gt;'));
    }

    #[DataProvider('stripHtmlProvider')]
    public function testStripHtml(string $input, string $expected): void
    {
        static::assertSame($expected, ElasticsearchIndexingUtils::stripHtml($input));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function stripHtmlProvider(): iterable
    {
        yield 'adjacent paragraphs' => ['<p>first</p><p>second</p>', 'first second'];
        yield 'line break' => ['first<br>second<br/>third', 'first second third'];
        yield 'list items' => ['<ul><li>one</li><li>two</li></ul>', 'one two'];
        yield 'heading followed by paragraph' => ['<h2>Title</h2><p>Body</p>', 'Title Body'];
        yield 'table cells' => ['<table><tr><td>a</td><td>b</td></tr></table>', 'a b'];
        yield 'table caption' => ['<table><caption>Sizes</caption><tr><td>S</td></tr></table>', 'Sizes S'];
        yield 'details and summary' => ['<details><summary>Material</summary>Steel</details>', 'Material Steel'];
        yield 'inline tag inside a word' => ['H<sub>2</sub>O and <b>bo</b>ld', 'H2O and bold'];
        yield 'named entities' => ['<p>AT&amp;T &quot;501216&quot;</p>', 'AT&T "501216"'];
        yield 'non-breaking space' => ['<p>100&nbsp;ml</p>', '100 ml'];
        yield 'numeric entity' => ['Caf&#233; &#x2713;', 'Café ✓'];
        yield 'escaped markup stays text' => ['<p>use &lt;b&gt; for bold</p>', 'use <b> for bold'];
        yield 'whitespace is collapsed' => ["<p>first</p>\n\n  <p>second</p>\t", 'first second'];
        yield 'only markup' => ['<p></p><br>', ''];
        yield 'empty string' => ['', ''];
    }

    public function testStripHtmlTruncatesAfterCleaning(): void
    {
        $input = str_repeat('<p>a</p>', ElasticsearchIndexingUtils::TEXT_MAX_LENGTH);

        $result = ElasticsearchIndexingUtils::stripHtml($input);

        static::assertSame(ElasticsearchIndexingUtils::TEXT_MAX_LENGTH, mb_strlen($result));
        static::assertStringStartsWith('a a a', $result);
    }

    public function testParseJsonWithValidJson(): void
    {
        $record = [
            'data' => '{"key": "value"}', // Valid JSON string
        ];
        $field = 'data';

        $result = ElasticsearchIndexingUtils::parseJson($record, $field);

        static::assertSame(['key' => 'value'], $result);
    }

    public function testParseJsonWithNonExistField(): void
    {
        $record = [];
        $field = 'data';

        $result = ElasticsearchIndexingUtils::parseJson($record, $field);

        static::assertSame([], $result);
    }

    public function testParseJsonWithInvalidJson(): void
    {
        $record = [
            'data' => 'invalid-json', // Invalid JSON string
        ];
        $field = 'data';

        static::expectException(\JsonException::class);

        ElasticsearchIndexingUtils::parseJson($record, $field);
    }

    public function testExtractCustomFieldNamesSkipsInvalidJson(): void
    {
        $dispatcher = new EventDispatcher();
        $parameterBag = new ParameterBag([]);

        $connection = $this->createMock(Connection::class);

        $connection->expects($this->exactly(2))
            ->method('fetchFirstColumn')
            ->willReturnOnConsecutiveCalls(
                [
                    'not-valid-json{{{',
                    json_encode([
                        ['field' => 'customFields.valid_field', 'order' => 'asc', 'priority' => 1, 'naturalSorting' => false],
                    ]),
                ],
                []
            );

        $connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->with(
                static::callback(static function (string $sql): bool {
                    return str_contains($sql, 'custom_field.name IN (:fields)');
                }),
                static::callback(static function (array $params): bool {
                    return \in_array('valid_field', $params['fields'], true)
                        && \count($params['fields']) === 1;
                }),
                static::anything()
            )
            ->willReturn([
                'valid_field' => 'int',
            ]);

        $utils = new ElasticsearchIndexingUtils(
            $connection,
            $dispatcher,
            $parameterBag,
        );

        $result = $utils->getCustomFieldTypes(ProductDefinition::ENTITY_NAME, new Context(new SystemSource()));

        static::assertSame([
            'valid_field' => 'int',
        ], $result);
    }

    public function testExtractCustomFieldNamesSkipsNonArrayJson(): void
    {
        $dispatcher = new EventDispatcher();
        $parameterBag = new ParameterBag([]);

        $connection = $this->createMock(Connection::class);

        $connection->expects($this->exactly(2))
            ->method('fetchFirstColumn')
            ->willReturnOnConsecutiveCalls(
                [
                    '"just a string"',
                    '42',
                    'null',
                ],
                []
            );

        $connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->willReturn([]);

        $utils = new ElasticsearchIndexingUtils(
            $connection,
            $dispatcher,
            $parameterBag,
        );

        $result = $utils->getCustomFieldTypes(ProductDefinition::ENTITY_NAME, new Context(new SystemSource()));

        static::assertSame([], $result);
    }

    public function testExtractCustomFieldNamesHandlesNestedApiFilterStructure(): void
    {
        $dispatcher = new EventDispatcher();
        $parameterBag = new ParameterBag([]);

        $connection = $this->createMock(Connection::class);

        $nestedApiFilter = json_encode([
            [
                'type' => 'multi',
                'queries' => [
                    [
                        'type' => 'multi',
                        'queries' => [
                            ['type' => 'equals', 'field' => 'product.customFields.nested_field_a', 'value' => '0'],
                            ['type' => 'equals', 'field' => 'product.customFields.nested_field_b', 'value' => '1'],
                        ],
                        'operator' => 'AND',
                    ],
                ],
                'operator' => 'OR',
            ],
        ]);

        $connection->expects($this->exactly(2))
            ->method('fetchFirstColumn')
            ->willReturnOnConsecutiveCalls(
                [],
                [$nestedApiFilter]
            );

        $connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->with(
                static::callback(static function (string $sql): bool {
                    return str_contains($sql, 'custom_field.name IN (:fields)');
                }),
                static::callback(static function (array $params): bool {
                    return \in_array('nested_field_a', $params['fields'], true)
                        && \in_array('nested_field_b', $params['fields'], true);
                }),
                static::anything()
            )
            ->willReturn([
                'nested_field_a' => 'bool',
                'nested_field_b' => 'text',
            ]);

        $utils = new ElasticsearchIndexingUtils(
            $connection,
            $dispatcher,
            $parameterBag,
        );

        $result = $utils->getCustomFieldTypes(ProductDefinition::ENTITY_NAME, new Context(new SystemSource()));

        static::assertSame([
            'nested_field_a' => 'bool',
            'nested_field_b' => 'text',
        ], $result);
    }

    public function testExtractCustomFieldNamesDeduplicatesAcrossSortingAndStream(): void
    {
        $dispatcher = new EventDispatcher();
        $parameterBag = new ParameterBag([]);

        $connection = $this->createMock(Connection::class);

        $connection->expects($this->exactly(2))
            ->method('fetchFirstColumn')
            ->willReturnOnConsecutiveCalls(
                [
                    json_encode([
                        ['field' => 'customFields.shared_field', 'order' => 'asc', 'priority' => 1, 'naturalSorting' => false],
                        ['field' => 'customFields.sorting_only', 'order' => 'asc', 'priority' => 2, 'naturalSorting' => false],
                    ]),
                ],
                [
                    json_encode([
                        ['type' => 'equals', 'field' => 'product.customFields.shared_field', 'value' => '1'],
                        ['type' => 'equals', 'field' => 'product.customFields.stream_only', 'value' => '2'],
                    ]),
                ]
            );

        $connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->with(
                static::anything(),
                static::callback(static function (array $params): bool {
                    $fields = $params['fields'];

                    return \count($fields) === 3
                        && \in_array('shared_field', $fields, true)
                        && \in_array('sorting_only', $fields, true)
                        && \in_array('stream_only', $fields, true);
                }),
                static::anything()
            )
            ->willReturn([
                'shared_field' => 'int',
                'sorting_only' => 'text',
                'stream_only' => 'bool',
            ]);

        $utils = new ElasticsearchIndexingUtils(
            $connection,
            $dispatcher,
            $parameterBag,
        );

        $result = $utils->getCustomFieldTypes(ProductDefinition::ENTITY_NAME, new Context(new SystemSource()));

        static::assertSame([
            'shared_field' => 'int',
            'sorting_only' => 'text',
            'stream_only' => 'bool',
        ], $result);
    }

    public function testExtractCustomFieldNamesIgnoresNonCustomFieldEntries(): void
    {
        $dispatcher = new EventDispatcher();
        $parameterBag = new ParameterBag([]);

        $connection = $this->createMock(Connection::class);

        $connection->expects($this->exactly(2))
            ->method('fetchFirstColumn')
            ->willReturnOnConsecutiveCalls(
                [
                    json_encode([
                        ['field' => 'product.name', 'order' => 'asc', 'priority' => 1, 'naturalSorting' => false],
                        ['field' => 'product.price', 'order' => 'asc', 'priority' => 2, 'naturalSorting' => false],
                    ]),
                ],
                [
                    json_encode([
                        ['type' => 'equals', 'field' => 'product.active', 'value' => '1'],
                    ]),
                ]
            );

        $connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->willReturn([]);

        $utils = new ElasticsearchIndexingUtils(
            $connection,
            $dispatcher,
            $parameterBag,
        );

        $result = $utils->getCustomFieldTypes(ProductDefinition::ENTITY_NAME, new Context(new SystemSource()));

        static::assertSame([], $result);
    }
}
