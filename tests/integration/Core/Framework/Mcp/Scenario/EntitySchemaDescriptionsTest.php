<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\Scenario;

use Doctrine\DBAL\Connection;
use Mcp\Schema\Content\TextResourceContents;
use OpenApi\Annotations\Property;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiDefinitionSchemaBuilder;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiEntitySchemaProvider;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Resource\OpenApiEntityResource;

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

    #[DataProvider('entitiesWithAllowedValues')]
    public function testEntitySchemaAndTheAdminResourceAgreeOnAllowedValuesAndReadOnlyFlags(string $entity): void
    {
        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn(Context::createDefaultContext());
        $resource = new OpenApiEntityResource(static::getContainer()->get(OpenApiEntitySchemaProvider::class), $contextProvider);

        $read = $resource($entity);
        $contents = $read->contents[0];
        static::assertInstanceOf(TextResourceContents::class, $contents);
        $document = json_decode($contents->text, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($document);
        $properties = array_values($document['schemas'])[0]['properties'];

        $compared = 0;
        foreach ($this->fieldsOf($entity) as $name => $field) {
            $property = $properties[$name] ?? null;
            if ($property === null) {
                continue;
            }

            static::assertEqualsCanonicalizing(
                array_values($property['enum'] ?? []),
                array_values($field['allowedValues'] ?? []),
                \sprintf('%s.%s: the resource and shopware-entity-schema disagree on the allowed values', $entity, $name),
            );
            static::assertSame(
                $property['readOnly'] ?? false,
                $field['readOnly'] ?? false,
                \sprintf('%s.%s: the resource and shopware-entity-schema disagree on read-only', $entity, $name),
            );
            ++$compared;
        }

        static::assertGreaterThan(5, $compared);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function entitiesWithAllowedValues(): iterable
    {
        yield 'category (Choice flag)' => ['category'];
        yield 'product (enum provider)' => ['product'];
        yield 'order' => ['order'];
        yield 'customer' => ['customer'];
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
