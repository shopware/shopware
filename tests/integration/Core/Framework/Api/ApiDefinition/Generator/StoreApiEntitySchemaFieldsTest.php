<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Api\ApiDefinition\Generator;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityHydrator;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelDefinitionInstanceRegistry;

/**
 * The Store API entity schemas under `Schema/StoreApi/components/schemas` are written by hand, and the generator
 * takes them as they are. This test keeps such a schema in line with what the Store API returns for its entity:
 * a field is returned when it is API aware for the Store API and either the entity uses the generic hydrator or
 * the entity class has a property for it.
 *
 * @internal
 */
#[Package('framework')]
class StoreApiEntitySchemaFieldsTest extends TestCase
{
    use KernelTestBehaviour;

    /**
     * No Store API entity schema lists the raw `translations` (the schemas document `translated`), and
     * `extensions` holds whatever plugins add.
     */
    private const NOT_DOCUMENTED = ['translations', 'extensions'];

    /**
     * Non-field properties added by the serializer / entity struct itself.
     */
    private const STRUCT_PROPERTIES = ['translated', 'apiAlias'];

    /**
     * Fields that the definitions drop with 6.8, while the schemas list them until the cleanup.
     */
    private const REMOVED_WITH_6_8 = ['product' => ['states']];

    #[DataProvider('schemaProvider')]
    public function testSchemaListsExactlyTheFieldsTheStoreApiReturns(string $schemaName, string $entityName): void
    {
        $definition = self::getContainer()->get(SalesChannelDefinitionInstanceRegistry::class)->getByEntityName($entityName);
        $entityClass = $definition->getEntityClass();
        $hasGeneratedHydrator = $definition->getHydratorClass() !== EntityHydrator::class;
        $properties = $this->schemaProperties($schemaName);

        $missing = [];
        $neverReturned = [];
        $knownFields = [];
        foreach ($definition->getFields() as $field) {
            $property = $field->getPropertyName();
            $knownFields[$property] = true;
            $returned = $this->isReturned($field, $entityClass, $hasGeneratedHydrator);

            if ($returned && !isset($properties[$property]) && !\in_array($property, self::NOT_DOCUMENTED, true)) {
                $missing[] = $property;
            }

            if (!$returned && isset($properties[$property])) {
                $neverReturned[] = $property;
            }
        }

        $ignored = self::STRUCT_PROPERTIES;
        if (Feature::isActive('v6.8.0.0')) {
            $ignored = [...$ignored, ...(self::REMOVED_WITH_6_8[$entityName] ?? [])];
        }

        foreach (array_keys($properties) as $property) {
            if (!isset($knownFields[$property]) && !\in_array($property, $ignored, true)) {
                $neverReturned[] = $property;
            }
        }

        static::assertSame([], $missing, \sprintf('The Store API returns these fields of %s, but %s.json does not list them.', $entityName, $schemaName));
        static::assertSame([], $neverReturned, \sprintf('%s.json lists these fields of %s, but the Store API never returns them.', $schemaName, $entityName));
    }

    public static function schemaProvider(): \Generator
    {
        yield 'Product' => ['Product', 'product'];
    }

    /**
     * @return array<string, mixed>
     */
    private function schemaProperties(string $schemaName): array
    {
        $bundles = self::getContainer()->getParameter('kernel.bundles_metadata');
        static::assertIsArray($bundles);

        $file = $bundles['Framework']['path'] . '/Api/ApiDefinition/Generator/Schema/StoreApi/components/schemas/' . $schemaName . '.json';
        $content = file_get_contents($file);
        static::assertIsString($content, \sprintf('Cannot read %s.', $file));

        $schema = Json::decodeToArray($content)['components']['schemas'][$schemaName] ?? null;
        static::assertIsArray($schema);
        static::assertIsArray($schema['properties'] ?? null);

        return $schema['properties'];
    }

    private function isReturned(Field $field, string $entityClass, bool $hasGeneratedHydrator): bool
    {
        $flag = $field->getFlag(ApiAware::class);

        return $flag instanceof ApiAware
            && $flag->isSourceAllowed(SalesChannelApiSource::class)
            && (!$hasGeneratedHydrator || property_exists($entityClass, $field->getPropertyName()));
    }
}
