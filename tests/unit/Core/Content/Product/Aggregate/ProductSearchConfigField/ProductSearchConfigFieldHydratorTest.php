<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Aggregate\ProductSearchConfigField;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductSearchConfig\ProductSearchConfigDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductSearchConfigField\ProductSearchConfigFieldDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductSearchConfigField\ProductSearchConfigFieldEntity;
use Shopware\Core\Content\Product\Aggregate\ProductSearchConfigField\ProductSearchConfigFieldHydrator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\CustomField\CustomFieldDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductSearchConfigFieldHydrator::class)]
class ProductSearchConfigFieldHydratorTest extends TestCase
{
    public function testHydration(): void
    {
        $container = new ContainerBuilder();
        $hydrator = new ProductSearchConfigFieldHydrator($container);
        $container->set(ProductSearchConfigFieldHydrator::class, $hydrator);
        $registry = new StaticDefinitionInstanceRegistry(
            [
                ProductSearchConfigFieldDefinition::class,
                ProductSearchConfigDefinition::class,
                CustomFieldDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(ProductSearchConfigFieldDefinition::class);
        $id = Uuid::randomBytes();
        $searchConfigId = Uuid::randomBytes();
        $customFieldId = Uuid::randomBytes();

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => $id,
            'test.searchConfigId' => $searchConfigId,
            'test.customFieldId' => $customFieldId,
            'test.field' => 'customFields.brand',
            'test.tokenize' => '1',
            'test.searchable' => '0',
            'test.ranking' => '250',
            'test.createdAt' => '2026-01-02 03:04:05.000',
            'test.updatedAt' => '2026-02-03 04:05:06.000',
        ]], 'test', Context::createDefaultContext());

        static::assertCount(1, $entities);
        $entity = $entities->first();
        static::assertInstanceOf(ProductSearchConfigFieldEntity::class, $entity);
        static::assertSame(Uuid::fromBytesToHex($id), $entity->getId());
        static::assertSame(Uuid::fromBytesToHex($searchConfigId), $entity->getSearchConfigId());
        static::assertSame(Uuid::fromBytesToHex($customFieldId), $entity->getCustomFieldId());
        static::assertSame('customFields.brand', $entity->getField());
        static::assertTrue($entity->getTokenize());
        static::assertFalse($entity->getSearchable());
        static::assertSame(250, $entity->getRanking());
        static::assertSame('2026-01-02 03:04:05', $entity->getCreatedAt()?->format('Y-m-d H:i:s'));
        static::assertSame('2026-02-03 04:05:06', $entity->getUpdatedAt()?->format('Y-m-d H:i:s'));
    }
}
