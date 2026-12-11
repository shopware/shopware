<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Aggregate\ProductFeatureSet;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductFeatureSet\ProductFeatureSetDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductFeatureSet\ProductFeatureSetEntity;
use Shopware\Core\Content\Product\Aggregate\ProductFeatureSet\ProductFeatureSetHydrator;
use Shopware\Core\Content\Product\Aggregate\ProductFeatureSetTranslation\ProductFeatureSetTranslationDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductFeatureSetHydrator::class)]
class ProductFeatureSetHydratorTest extends TestCase
{
    public function testHydration(): void
    {
        $container = new ContainerBuilder();
        $hydrator = new ProductFeatureSetHydrator($container);
        $container->set(ProductFeatureSetHydrator::class, $hydrator);
        $registry = new StaticDefinitionInstanceRegistry(
            [
                ProductFeatureSetDefinition::class,
                ProductFeatureSetTranslationDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(ProductFeatureSetDefinition::class);
        $id = Uuid::randomBytes();

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => $id,
            'test.features' => '[{"type":"property","id":"material"}]',
            'test.name' => 'Specifications',
            'test.translation.name' => 'Specifications',
            'test.description' => 'Material and dimensions',
            'test.translation.description' => 'Material and dimensions',
            'test.createdAt' => '2026-01-02 03:04:05.000',
            'test.updatedAt' => '2026-02-03 04:05:06.000',
        ]], 'test', Context::createDefaultContext());

        static::assertCount(1, $entities);
        $entity = $entities->first();
        static::assertInstanceOf(ProductFeatureSetEntity::class, $entity);
        static::assertSame(Uuid::fromBytesToHex($id), $entity->getId());
        static::assertSame([['type' => 'property', 'id' => 'material']], $entity->getFeatures());
        static::assertSame('Specifications', $entity->getName());
        static::assertSame('Specifications', $entity->getTranslation('name'));
        static::assertSame('Material and dimensions', $entity->getDescription());
        static::assertSame('2026-01-02 03:04:05', $entity->getCreatedAt()?->format('Y-m-d H:i:s'));
        static::assertSame('2026-02-03 04:05:06', $entity->getUpdatedAt()?->format('Y-m-d H:i:s'));
    }
}
