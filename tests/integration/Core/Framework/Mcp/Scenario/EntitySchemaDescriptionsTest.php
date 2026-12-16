<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\Scenario;

use Doctrine\DBAL\Connection;
use OpenApi\Annotations\Property;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiDefinitionSchemaBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * The entity schema tool and the OpenAPI schema read allowed values from one source.
 */
#[Package('framework')]
class EntitySchemaDescriptionsTest extends McpScenarioTestCase
{
    public function testCategoryTypeIsANonStrictChoice(): void
    {
        $fields = $this->fieldsOf('category');

        static::assertSame('Type of categories like `page`, `folder`, `link`.', $fields['type']['description']);
        static::assertEqualsCanonicalizing(['page', 'link', 'folder'], array_values($fields['type']['allowedValues']));
        static::assertFalse($fields['type']['strict']);
        static::assertTrue($fields['type']['required']);
        static::assertTrue($fields['createdAt']['readOnly']);
        static::assertTrue($fields['name']['requiredOnCreate']);
        static::assertArrayNotHasKey('storedValues', $fields['type'], 'stored values are only read on request');
    }

    public function testProductTypeIsImmutable(): void
    {
        $type = $this->fieldsOf('product')['type'];

        static::assertTrue($type['immutable']);
        static::assertArrayNotHasKey('readOnly', $type);
    }

    public function testEntitySchemaAndOpenApiAgreeOnCategoryType(): void
    {
        $registry = static::getContainer()->get(DefinitionInstanceRegistry::class);
        $builder = static::getContainer()->get(OpenApiDefinitionSchemaBuilder::class);

        $schema = $builder->getSchemaByDefinition($registry->get(CategoryDefinition::class), '/category', false);

        $enum = null;
        foreach ($schema['Category']->properties as $property) {
            \assert($property instanceof Property);
            if ($property->property === 'type') {
                $enum = $property->enum;
            }
        }

        static::assertIsArray($enum);
        static::assertEqualsCanonicalizing(array_values($enum), array_values($this->fieldsOf('category')['type']['allowedValues']));
    }

    public function testStoredValuesNameTypesAddedByExtensions(): void
    {
        // The categories of the test database all use declared types; one stored with an extension type is enough.
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE `category` SET `type` = :type ORDER BY `id` LIMIT 1',
            ['type' => 'extension_type']
        );

        $result = $this->assertToolSucceeded(($this->entitySchemaTool)('category', true));
        $type = array_column($result->data['fields'], null, 'name')['type'];

        static::assertSame(['extension_type'], $type['storedValues']);
        static::assertEqualsCanonicalizing(['page', 'link', 'folder'], array_values($type['allowedValues']));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function fieldsOf(string $entity): array
    {
        $result = $this->assertToolSucceeded(($this->entitySchemaTool)($entity));

        return array_column($result->data['fields'], null, 'name');
    }
}
