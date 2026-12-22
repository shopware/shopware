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
    #[DataProvider('apis')]
    public function testEverySchemaEqualsTheComponentOfTheFullDocument(string $api): void
    {
        $provider = static::getContainer()->get(OpenApiEntitySchemaProvider::class);

        $components = static::getContainer()->get(DefinitionService::class)->generate('openapi-3', $api, DefinitionService::TYPE_JSON)['components']['schemas'];

        $names = $provider->getEntityNames($api);
        static::assertNotSame([], $names);

        foreach ($names as $entity) {
            $schemas = $provider->getSchema($api, $entity);
            static::assertIsArray($schemas, $entity);
            static::assertCount(1, $schemas, $entity);

            $schemaName = array_key_first($schemas);
            static::assertArrayHasKey($schemaName, $components, \sprintf('The %s document has no schema of "%s".', $api, $entity));
            static::assertEquals($components[$schemaName], $schemas[$schemaName], $entity);
        }
    }

    /**
     * @return iterable<string, array{'api'|'store-api'}>
     */
    public static function apis(): iterable
    {
        yield 'admin api' => [DefinitionService::API];
        yield 'store api' => [DefinitionService::STORE_API];
    }

    public function testTheStoreApiOffersNoEntityItsDocumentLacks(): void
    {
        $provider = static::getContainer()->get(OpenApiEntitySchemaProvider::class);

        $store = $provider->getEntityNames(DefinitionService::STORE_API);

        foreach (['user', 'integration', 'promotion', 'acl_role', 'app'] as $entity) {
            static::assertNotContains($entity, $store);
            static::assertNull($provider->getSchema(DefinitionService::STORE_API, $entity), $entity);
            static::assertNotNull($provider->getSchema(DefinitionService::API, $entity), $entity);
        }

        static::assertContains('product', $store);
        static::assertContains('category', $store);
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
