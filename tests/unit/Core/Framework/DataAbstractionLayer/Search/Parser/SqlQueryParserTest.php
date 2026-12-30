<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Search\Parser;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\FieldAccessorBuilder\CustomFieldsAccessorBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\FieldAccessorBuilder\JsonFieldAccessorBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\SuffixFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Parser\SqlQueryParser;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Query\ScoreQuery;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\TestDefinition\JsonDefinition;
use Shopware\Core\Framework\Test\DataAbstractionLayer\Field\TestDefinition\ListDefinition;
use Shopware\Core\System\CustomField\CustomFieldService;
use Shopware\Core\System\Unit\Aggregate\UnitTranslation\UnitTranslationDefinition;
use Shopware\Core\System\Unit\UnitDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\Doctrine\FakeConnection;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SqlQueryParser::class)]
class SqlQueryParserTest extends TestCase
{
    public function testParseUnsupportedQueryFilter(): void
    {
        $this->expectException(DataAbstractionLayerException::class);

        $parser = new SqlQueryParser(new EntityDefinitionQueryHelper(), static::createStub(Connection::class));

        $parser->parse(
            new ScoreQuery(new ContainsFilter('description', 'test'), 250),
            new UnitDefinition(),
            Context::createDefaultContext(),
        );
    }

    public function testParseNegatedEqualsAnyFilterKeepsNullableRows(): void
    {
        $parser = new SqlQueryParser(new EntityDefinitionQueryHelper(), static::createStub(Connection::class));

        $result = $parser->parse(
            new NotFilter(NotFilter::CONNECTION_AND, [
                new EqualsAnyFilter('shortCode', ['foo']),
            ]),
            $this->getRegistry()->getByEntityName(UnitDefinition::ENTITY_NAME),
            Context::createDefaultContext(),
        );

        static::assertCount(1, $result->getWheres());
        static::assertStringStartsWith('NOT ((', $result->getWheres()[0]);
        static::assertStringContainsString(' IN (:param_', $result->getWheres()[0]);
        static::assertStringContainsString('IS NOT NULL', $result->getWheres()[0]);

        $parameters = array_values($result->getParameters());
        static::assertCount(1, $parameters);
        static::assertSame(['foo'], $parameters[0]);
    }

    #[DataProvider('nullableFilterProvider')]
    public function testParseChecksForEmptyFieldsOnlyWhenNegated(string $entityName, Filter $filter, string $condition): void
    {
        $parser = new SqlQueryParser(new EntityDefinitionQueryHelper(), static::createStub(Connection::class));
        $definition = $this->getRegistry([UnitDefinition::class, UnitTranslationDefinition::class, ListDefinition::class])->getByEntityName($entityName);

        $plain = $parser->parse($filter, $definition, Context::createDefaultContext());
        $negated = $parser->parse(new NotFilter(NotFilter::CONNECTION_AND, [$filter]), $definition, Context::createDefaultContext());

        static::assertCount(1, $plain->getWheres());
        static::assertStringContainsString($condition, $plain->getWheres()[0]);
        static::assertStringNotContainsString('IS NOT NULL', $plain->getWheres()[0]);

        static::assertCount(1, $negated->getWheres());
        static::assertStringStartsWith('NOT ((', $negated->getWheres()[0]);
        static::assertStringContainsString(' IS NOT NULL AND ', $negated->getWheres()[0]);
        static::assertStringContainsString($condition, $negated->getWheres()[0]);
        static::assertSame(array_values($plain->getParameters()), array_values($negated->getParameters()));
    }

    public static function nullableFilterProvider(): \Generator
    {
        yield 'contains' => [UnitDefinition::ENTITY_NAME, new ContainsFilter('shortCode', 'foo'), ' LIKE :param_'];
        yield 'prefix' => [UnitDefinition::ENTITY_NAME, new PrefixFilter('shortCode', 'foo'), ' LIKE :param_'];
        yield 'suffix' => [UnitDefinition::ENTITY_NAME, new SuffixFilter('shortCode', 'foo'), ' LIKE :param_'];
        yield 'range' => [UnitDefinition::ENTITY_NAME, new RangeFilter('createdAt', [RangeFilter::LT => '1990-01-01']), ' < :param_'];
        yield 'equals on a list field' => [ListDefinition::ENTITY_NAME, new EqualsFilter('data', 'foo'), 'JSON_CONTAINS('];
        yield 'equals any on a list field' => [ListDefinition::ENTITY_NAME, new EqualsAnyFilter('data', ['foo', 'bar']), ' OR JSON_CONTAINS('];
    }

    public function testParseEmptyEqualsAnyFilterOnListFieldMatchesNothing(): void
    {
        $parser = new SqlQueryParser(new EntityDefinitionQueryHelper(), static::createStub(Connection::class));

        $result = $parser->parse(
            new EqualsAnyFilter('data', []),
            $this->getRegistry([ListDefinition::class])->getByEntityName(ListDefinition::ENTITY_NAME),
            Context::createDefaultContext(),
        );

        static::assertSame(['1 = 0'], $result->getWheres());
        static::assertSame([], $result->getParameters());
    }

    #[DataProvider('equalsFilterOnJsonFieldProvider')]
    public function testParseEqualsFilterCastsOnlyJsonDateTimeValues(string $entityName, string $field, string $expectedValueSql, string $expectedValue): void
    {
        $parser = new SqlQueryParser(new EntityDefinitionQueryHelper(), static::createStub(Connection::class));

        $result = $parser->parse(
            new EqualsFilter($field, '1990-01-01T12:00:00.001234+02:00'),
            $this->getRegistry([UnitDefinition::class, UnitTranslationDefinition::class, JsonDefinition::class])->getByEntityName($entityName),
            Context::createDefaultContext(),
        );

        $key = array_key_first($result->getParameters());
        static::assertIsString($key);
        static::assertCount(1, $result->getWheres());
        static::assertStringEndsWith(' = ' . str_replace('#key#', $key, $expectedValueSql), $result->getWheres()[0]);
        static::assertSame($expectedValue, $result->getParameters()[$key]);
    }

    public static function equalsFilterOnJsonFieldProvider(): \Generator
    {
        yield 'datetime custom field' => [UnitDefinition::ENTITY_NAME, 'customFields.my_date', 'CAST(:#key# AS datetime(6))', '1990-01-01 10:00:00.001234'];
        yield 'datetime custom field behind an association' => [UnitTranslationDefinition::ENTITY_NAME, 'unit_translation.unit.customFields.my_date', 'CAST(:#key# AS datetime(6))', '1990-01-01 10:00:00.001234'];
        yield 'datetime custom field behind an extension segment' => [UnitTranslationDefinition::ENTITY_NAME, 'unit_translation.extensions.unit.customFields.my_date', 'CAST(:#key# AS datetime(6))', '1990-01-01 10:00:00.001234'];
        yield 'text custom field keeps the original value' => [UnitDefinition::ENTITY_NAME, 'customFields.my_text', ':#key#', '1990-01-01T12:00:00.001234+02:00'];
        yield 'date-only JSON field keeps the original value' => [JsonDefinition::ENTITY_NAME, 'root.child.childDate', ':#key#', '1990-01-01T12:00:00.001234+02:00'];
    }

    public function testParseRangeFilterCastsBothBoundsOfADatetimeCustomField(): void
    {
        $parser = new SqlQueryParser(new EntityDefinitionQueryHelper(), static::createStub(Connection::class));

        $result = $parser->parse(
            new RangeFilter('customFields.my_date', [RangeFilter::GTE => '1990-01-01', RangeFilter::LT => '1990-01-02T00:00:00Z']),
            $this->getRegistry()->getByEntityName(UnitDefinition::ENTITY_NAME),
            Context::createDefaultContext(),
        );

        $keys = array_keys($result->getParameters());
        static::assertCount(2, $keys);
        static::assertCount(1, $result->getWheres());
        static::assertStringContainsString(' >= CAST(:' . $keys[0] . ' AS datetime(6))', $result->getWheres()[0]);
        static::assertStringContainsString(' < CAST(:' . $keys[1] . ' AS datetime(6))', $result->getWheres()[0]);
        static::assertSame(['1990-01-01 00:00:00.000000', '1990-01-02 00:00:00.000000'], array_values($result->getParameters()));
    }

    public function testParseRangeFilterCastsExclusiveLowerAndInclusiveUpperBoundOfADatetimeCustomField(): void
    {
        $parser = new SqlQueryParser(new EntityDefinitionQueryHelper(), static::createStub(Connection::class));

        $result = $parser->parse(
            new RangeFilter('customFields.my_date', [RangeFilter::GT => '1990-01-01T02:00:00+02:00', RangeFilter::LTE => '1990-01-02']),
            $this->getRegistry()->getByEntityName(UnitDefinition::ENTITY_NAME),
            Context::createDefaultContext(),
        );

        $keys = array_keys($result->getParameters());
        static::assertCount(2, $keys);
        static::assertCount(1, $result->getWheres());
        static::assertStringContainsString(' > CAST(:' . $keys[0] . ' AS datetime(6))', $result->getWheres()[0]);
        static::assertStringContainsString(' <= CAST(:' . $keys[1] . ' AS datetime(6))', $result->getWheres()[0]);
        static::assertSame(['1990-01-01 00:00:00.000000', '1990-01-02 00:00:00.000000'], array_values($result->getParameters()));
    }

    #[DataProvider('noValidDateTimeProvider')]
    public function testParseEqualsFilterKeepsAValueThatIsNoValidDateTime(string $value): void
    {
        $parser = new SqlQueryParser(new EntityDefinitionQueryHelper(), static::createStub(Connection::class));

        $result = $parser->parse(
            new EqualsFilter('customFields.my_date', $value),
            $this->getRegistry()->getByEntityName(UnitDefinition::ENTITY_NAME),
            Context::createDefaultContext(),
        );

        static::assertSame([$value], array_values($result->getParameters()));
    }

    public static function noValidDateTimeProvider(): \Generator
    {
        yield 'relative date' => ['tomorrow'];
        yield 'day out of range' => ['1990-02-30'];
        yield 'month out of range' => ['1990-13-01'];
    }

    /**
     * @param list<class-string<EntityDefinition>> $definitions
     */
    private function getRegistry(array $definitions = [UnitDefinition::class, UnitTranslationDefinition::class]): DefinitionInstanceRegistry
    {
        $connection = static::createStub(Connection::class);
        $connection->method('quote')->willReturnCallback(static fn (string $value): string => '\'' . $value . '\'');

        $customFieldService = new CustomFieldService(new FakeConnection([['my_date', 'datetime'], ['my_text', 'text']]));

        return new StaticDefinitionInstanceRegistry(
            $definitions,
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
            accessorBuilders: [
                JsonFieldAccessorBuilder::class => new JsonFieldAccessorBuilder($connection),
                CustomFieldsAccessorBuilder::class => new CustomFieldsAccessorBuilder($customFieldService, $connection),
            ],
        );
    }
}
