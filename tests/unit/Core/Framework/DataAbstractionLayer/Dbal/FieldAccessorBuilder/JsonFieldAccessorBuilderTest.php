<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Dbal\FieldAccessorBuilder;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\FieldAccessorBuilder\JsonFieldAccessorBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\DateTimeField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(JsonFieldAccessorBuilder::class)]
class JsonFieldAccessorBuilderTest extends TestCase
{
    #[DataProvider('accessorTypeProvider')]
    public function testAccessorIdentifiesJsonDateTimes(string $accessor, bool $expected): void
    {
        $builder = new JsonFieldAccessorBuilder(static::createStub(Connection::class));

        $field = new JsonField('data', 'data', [
            new DateTimeField('createdAt', 'createdAt'),
            new StringField('name', 'name'),
            new JsonField('child', 'child', [
                new DateField('birthday', 'birthday'),
            ]),
        ]);

        static::assertSame($expected, $builder->isDateTimeAccessor($field, $accessor));
    }

    public static function accessorTypeProvider(): \Generator
    {
        yield 'datetime property' => ['data.createdAt', true];
        yield 'date-only property' => ['data.child.birthday', false];
        yield 'string property' => ['data.name', false];
        yield 'unmapped property' => ['data.unknown', false];
        yield 'whole JSON field' => ['data', false];
    }

    public function testDoesNotIdentifyNonJsonDateTimeField(): void
    {
        $builder = new JsonFieldAccessorBuilder(static::createStub(Connection::class));

        static::assertFalse($builder->isDateTimeAccessor(new DateTimeField('created_at', 'createdAt'), 'createdAt'));
    }

    public function testBuildAccessorCastsAJsonDateTime(): void
    {
        $field = new JsonField('data', 'data', [new DateTimeField('createdAt', 'createdAt')]);

        $jsonValue = 'JSON_EXTRACT(`product`.`data`, \'$.createdAt\')';
        static::assertSame(
            'IF(JSON_TYPE(' . $jsonValue . ') != "NULL", CAST(JSON_UNQUOTE(' . $jsonValue . ') AS datetime(3)), NULL)',
            $this->createBuilderWithQuoting()->buildAccessor('product', $field, Context::createDefaultContext(), 'data.createdAt'),
        );
    }

    public function testBuildAccessorReadsTheColumnForTheWholeJsonField(): void
    {
        $field = new JsonField('data', 'data', [new DateTimeField('createdAt', 'createdAt')]);

        static::assertSame(
            '`product`.`data`',
            $this->createBuilderWithQuoting()->buildAccessor('product', $field, Context::createDefaultContext(), 'data'),
        );
    }

    private function createBuilderWithQuoting(): JsonFieldAccessorBuilder
    {
        $connection = static::createStub(Connection::class);
        $connection->method('quote')->willReturnCallback(static fn (string $value): string => '\'' . $value . '\'');

        return new JsonFieldAccessorBuilder($connection);
    }
}
