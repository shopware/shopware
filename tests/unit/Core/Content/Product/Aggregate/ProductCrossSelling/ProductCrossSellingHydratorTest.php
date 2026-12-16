<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Aggregate\ProductCrossSelling;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductCrossSelling\ProductCrossSellingDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductCrossSelling\ProductCrossSellingEntity;
use Shopware\Core\Content\Product\Aggregate\ProductCrossSelling\ProductCrossSellingHydrator;
use Shopware\Core\Content\Product\Aggregate\ProductCrossSellingTranslation\ProductCrossSellingTranslationDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\ProductStream\ProductStreamDefinition;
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
#[CoversClass(ProductCrossSellingHydrator::class)]
class ProductCrossSellingHydratorTest extends TestCase
{
    public function testHydration(): void
    {
        $container = new ContainerBuilder();
        $hydrator = new ProductCrossSellingHydrator($container);
        $container->set(ProductCrossSellingHydrator::class, $hydrator);
        $registry = new StaticDefinitionInstanceRegistry(
            [
                ProductCrossSellingDefinition::class,
                ProductCrossSellingTranslationDefinition::class,
                ProductDefinition::class,
                ProductStreamDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(ProductCrossSellingDefinition::class);
        $id = Uuid::randomBytes();
        $productId = Uuid::randomBytes();
        $streamId = Uuid::randomBytes();

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => $id,
            'test.productId' => $productId,
            'test.productStreamId' => $streamId,
            'test.position' => '2',
            'test.sortBy' => 'price',
            'test.sortDirection' => 'ASC',
            'test.type' => 'productStream',
            'test.active' => '1',
            'test.limit' => '12',
            'test.name' => 'Accessories',
            'test.translation.name' => 'Accessories',
            'test.createdAt' => '2026-01-02 03:04:05.000',
            'test.updatedAt' => '2026-02-03 04:05:06.000',
        ]], 'test', Context::createDefaultContext());

        static::assertCount(1, $entities);
        $entity = $entities->first();
        static::assertInstanceOf(ProductCrossSellingEntity::class, $entity);
        static::assertSame(Uuid::fromBytesToHex($id), $entity->getId());
        static::assertSame(Uuid::fromBytesToHex($productId), $entity->getProductId());
        static::assertSame(Uuid::fromBytesToHex($streamId), $entity->getProductStreamId());
        static::assertSame(2, $entity->getPosition());
        static::assertSame('price', $entity->getSortBy());
        static::assertSame('ASC', $entity->getSortDirection());
        static::assertSame('productStream', $entity->getType());
        static::assertTrue($entity->isActive());
        static::assertSame(12, $entity->getLimit());
        static::assertSame('Accessories', $entity->getName());
        static::assertSame('2026-01-02 03:04:05', $entity->getCreatedAt()?->format('Y-m-d H:i:s'));
        static::assertSame('2026-02-03 04:05:06', $entity->getUpdatedAt()?->format('Y-m-d H:i:s'));
    }
}
