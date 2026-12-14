<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\OpenApi;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiPathBuilder;
use Shopware\Core\Framework\Log\Package;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\_fixtures\SimpleDefinition;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(OpenApiPathBuilder::class)]
class OpenApiPathBuilderTest extends TestCase
{
    #[DataProvider('readOperations')]
    public function testQuerySerializesWithJsonCriteriaAndAUniqueOperationId(string $path, string $operationId): void
    {
        $paths = (new OpenApiPathBuilder())->getPathActions(new SimpleDefinition(), '/simple');
        $item = json_decode(json_encode($paths[$path], \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('query', $item);
        $operation = $item['query'];
        static::assertSame($operationId, $operation['operationId']);
        $bodySchema = $operation['requestBody']['content']['application/json']['schema'];
        if ($path === '/aggregate/simple') {
            static::assertSame(['aggregations'], $bodySchema['required']);
            static::assertSame('#/components/schemas/Aggregation', $bodySchema['properties']['aggregations']['items']['$ref']);
        } else {
            static::assertSame(['$ref' => '#/components/schemas/Criteria'], $bodySchema);
        }
        static::assertArrayHasKey('200', $operation['responses']);
        static::assertArrayHasKey('401', $operation['responses']);
        foreach ($operation['parameters'] ?? [] as $parameter) {
            static::assertNotSame('query', $parameter['in']);
        }

        if ($path === '/simple/{id}') {
            static::assertArrayHasKey('404', $operation['responses']);
            static::assertSame('id', $operation['parameters'][0]['name']);
            static::assertSame('path', $operation['parameters'][0]['in']);
            static::assertTrue($operation['parameters'][0]['required']);
        }
    }

    public function testIdSearchDescribesScalarAndCompositeIds(): void
    {
        $paths = (new OpenApiPathBuilder())->getPathActions(new SimpleDefinition(), '/simple');
        $item = json_decode(json_encode($paths['/search-ids/simple'], \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
        $schema = $item['query']['responses']['200']['content']['application/json']['schema'];

        static::assertSame(['total', 'data'], $schema['required']);
        static::assertSame('integer', $schema['properties']['total']['type']);
        static::assertSame('array', $schema['properties']['data']['type']);
        static::assertSame([
            ['type' => 'string'],
            ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
        ], $schema['properties']['data']['items']['oneOf']);
        static::assertSame('#/components/responses/400', $item['query']['responses']['400']['$ref']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function readOperations(): iterable
    {
        yield 'collection moves URL criteria into the body' => ['/simple', 'getSimpleListQuery'];
        yield 'detail keeps its path identifier' => ['/simple/{id}', 'getSimpleQuery'];
        yield 'search keeps its JSON body' => ['/search/simple', 'searchSimpleQuery'];
        yield 'ID search has its own operation ID' => ['/search-ids/simple', 'searchIdsSimpleQuery'];
        yield 'aggregation keeps its JSON body' => ['/aggregate/simple', 'aggregateSimpleQuery'];
    }
}
