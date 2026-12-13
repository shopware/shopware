<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Api\ApiDefinition\Generator\OpenApi;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiEntitySchemaProvider;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

/**
 * The per-entity schema is the component the full OpenAPI document holds for that entity, built without
 * generating the whole document.
 *
 * @internal
 */
#[Package('framework')]
class OpenApiEntitySchemaProviderTest extends TestCase
{
    use KernelTestBehaviour;

    /**
     * @param 'api'|'store-api' $api
     */
    #[DataProvider('documentedEntities')]
    public function testTheSchemaEqualsTheComponentOfTheFullDocument(string $api, string $entity, string $schemaName): void
    {
        $provider = static::getContainer()->get(OpenApiEntitySchemaProvider::class);

        $document = static::getContainer()->get(DefinitionService::class)->generate('openapi-3', $api, DefinitionService::TYPE_JSON);

        $schemas = $provider->getSchema($api, $entity);
        static::assertIsArray($schemas);
        static::assertSame([$schemaName], array_keys($schemas));
        static::assertEquals($document['components']['schemas'][$schemaName], $schemas[$schemaName]);
    }

    /**
     * @return iterable<string, array{'api'|'store-api', string, string}>
     */
    public static function documentedEntities(): iterable
    {
        yield 'admin category' => [DefinitionService::API, 'category', 'Category'];
        yield 'admin order line item' => [DefinitionService::API, 'order_line_item', 'OrderLineItem'];
        yield 'store product (hand-written schema)' => [DefinitionService::STORE_API, 'product', 'Product'];
        yield 'store category (hand-written schema)' => [DefinitionService::STORE_API, 'category', 'Category'];
    }

    public function testEntitiesWithoutASchemaAreNotFound(): void
    {
        $provider = static::getContainer()->get(OpenApiEntitySchemaProvider::class);

        static::assertNull($provider->getSchema(DefinitionService::API, 'not_an_entity'));
        static::assertNull($provider->getSchema(DefinitionService::API, 'product_translation'), 'translations are part of their entity');
        static::assertNull($provider->getSchema(DefinitionService::STORE_API, 'acl_user_role'), 'the Store API exposes no field of it');
    }

    public function testTheEntityNamesAreSortedAndFollowTheApi(): void
    {
        $provider = static::getContainer()->get(OpenApiEntitySchemaProvider::class);

        $admin = $provider->getEntityNames(DefinitionService::API);
        $store = $provider->getEntityNames(DefinitionService::STORE_API);

        static::assertSame($admin, $this->sorted($admin));
        static::assertContains('acl_user_role', $admin);
        static::assertNotContains('acl_user_role', $store);
        static::assertContains('product', $store);
        static::assertNotContains('product_translation', $admin);
        static::assertNotContains('version', $admin);
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function sorted(array $names): array
    {
        sort($names);

        return $names;
    }
}
