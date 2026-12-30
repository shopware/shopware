<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApiNullableConverter;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(OpenApiNullableConverter::class)]
class OpenApiNullableConverterTest extends TestCase
{
    private const NULL_SCHEMA = ['type' => 'null'];

    private const REFERENCE = ['$ref' => '#/components/schemas/Referenced'];

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $expected
     */
    #[DataProvider('schemaProvider')]
    public function testConvertSchemaAllowsNull(array $schema, array $expected): void
    {
        static::assertSame($expected, (new OpenApiNullableConverter())->convertSchema($schema));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function schemaProvider(): iterable
    {
        yield 'type' => [
            ['type' => 'string', 'nullable' => true],
            ['type' => ['string', 'null']],
        ];

        yield 'type that already allows null' => [
            ['type' => ['string', 'null'], 'nullable' => true],
            ['type' => ['string', 'null']],
        ];

        yield 'enum' => [
            ['type' => 'string', 'enum' => ['', 'first'], 'nullable' => true],
            ['type' => ['string', 'null'], 'enum' => ['', 'first', null]],
        ];

        yield 'reference' => [
            ['description' => 'A nullable reference', '$ref' => self::REFERENCE['$ref'], 'nullable' => true],
            ['description' => 'A nullable reference', 'anyOf' => [self::REFERENCE, self::NULL_SCHEMA]],
        ];

        yield 'type next to a reference' => [
            ['type' => 'object', '$ref' => self::REFERENCE['$ref'], 'nullable' => true],
            ['type' => ['object', 'null'], 'anyOf' => [self::REFERENCE, self::NULL_SCHEMA]],
        ];

        yield 'allOf' => [
            ['allOf' => [self::REFERENCE], 'nullable' => true],
            ['anyOf' => [['allOf' => [self::REFERENCE]], self::NULL_SCHEMA]],
        ];

        yield 'oneOf' => [
            ['oneOf' => [['type' => 'string'], ['type' => 'integer']], 'nullable' => true],
            ['anyOf' => [['oneOf' => [['type' => 'string'], ['type' => 'integer']]], self::NULL_SCHEMA]],
        ];

        yield 'oneOf next to a reference' => [
            ['$ref' => self::REFERENCE['$ref'], 'oneOf' => [['type' => 'object']], 'nullable' => true],
            ['anyOf' => [['$ref' => self::REFERENCE['$ref'], 'oneOf' => [['type' => 'object']]], self::NULL_SCHEMA]],
        ];

        yield 'anyOf' => [
            ['anyOf' => [['type' => 'string'], ['type' => 'integer']], 'nullable' => true],
            ['anyOf' => [['type' => 'string'], ['type' => 'integer'], self::NULL_SCHEMA]],
        ];

        yield 'anyOf that already allows null' => [
            ['anyOf' => [['type' => 'string'], self::NULL_SCHEMA], 'nullable' => true],
            ['anyOf' => [['type' => 'string'], self::NULL_SCHEMA]],
        ];

        yield 'not nullable' => [
            ['type' => 'string', 'nullable' => false],
            ['type' => 'string'],
        ];

        yield 'nested properties and items' => [
            [
                'type' => 'object',
                'properties' => [
                    'list' => ['type' => 'array', 'items' => ['type' => 'integer', 'nullable' => true]],
                    'default' => ['type' => 'string', 'nullable' => true],
                ],
            ],
            [
                'type' => 'object',
                'properties' => [
                    'list' => ['type' => 'array', 'items' => ['type' => ['integer', 'null']]],
                    'default' => ['type' => ['string', 'null']],
                ],
            ],
        ];

        yield 'data keywords stay untouched' => [
            [
                'type' => 'object',
                'example' => ['type' => 'text', 'nullable' => true],
                'default' => ['type' => 'text', 'nullable' => true],
                'enum' => [['type' => 'text', 'nullable' => true]],
            ],
            [
                'type' => 'object',
                'example' => ['type' => 'text', 'nullable' => true],
                'default' => ['type' => 'text', 'nullable' => true],
                'enum' => [['type' => 'text', 'nullable' => true]],
            ],
        ];
    }

    public function testConvertDocumentConvertsSchemasOnly(): void
    {
        $document = [
            'paths' => [
                '/nullable' => [
                    'get' => [
                        'parameters' => [
                            ['name' => 'filter', 'in' => 'query', 'schema' => ['type' => 'string', 'nullable' => true]],
                        ],
                        'responses' => [
                            'default' => [
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['type' => 'object', 'nullable' => true],
                                        'example' => ['type' => 'text', 'nullable' => true],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'NullableFields' => [
                        'type' => 'object',
                        'properties' => ['scalar' => ['type' => 'string', 'nullable' => true]],
                    ],
                ],
            ],
        ];

        $converted = (new OpenApiNullableConverter())->convertDocument($document);

        $operation = $converted['paths']['/nullable']['get'];
        $mediaType = $operation['responses']['default']['content']['application/json'];

        static::assertSame(['type' => ['string', 'null']], $operation['parameters'][0]['schema']);
        static::assertSame(['type' => ['object', 'null']], $mediaType['schema']);
        static::assertSame(['type' => 'text', 'nullable' => true], $mediaType['example']);
        static::assertSame(
            ['type' => ['string', 'null']],
            $converted['components']['schemas']['NullableFields']['properties']['scalar']
        );
    }
}
