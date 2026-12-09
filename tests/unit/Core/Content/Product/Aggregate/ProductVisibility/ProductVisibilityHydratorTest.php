<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Aggregate\ProductVisibility;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityEntity;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityHydrator;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductVisibilityHydrator::class)]
class ProductVisibilityHydratorTest extends TestCase
{
    public function testHydration(): void
    {
        $container = new ContainerBuilder();
        $hydrator = new ProductVisibilityHydrator($container);
        $container->set(ProductVisibilityHydrator::class, $hydrator);
        $registry = new StaticDefinitionInstanceRegistry(
            [
                ProductVisibilityDefinition::class,
                ProductDefinition::class,
                SalesChannelDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(ProductVisibilityDefinition::class);
        $id = Uuid::randomBytes();
        $productId = Uuid::randomBytes();
        $salesChannelId = Uuid::randomBytes();

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => $id,
            'test.productId' => $productId,
            'test.salesChannelId' => $salesChannelId,
            'test.visibility' => '30',
            'test.createdAt' => '2026-01-02 03:04:05.000',
            'test.updatedAt' => '2026-02-03 04:05:06.000',
        ]], 'test', Context::createDefaultContext());

        static::assertCount(1, $entities);
        $entity = $entities->first();
        static::assertInstanceOf(ProductVisibilityEntity::class, $entity);
        static::assertSame(Uuid::fromBytesToHex($id), $entity->getId());
        static::assertSame(Uuid::fromBytesToHex($productId), $entity->getProductId());
        static::assertSame(Uuid::fromBytesToHex($salesChannelId), $entity->getSalesChannelId());
        static::assertSame(ProductVisibilityDefinition::VISIBILITY_ALL, $entity->getVisibility());
        static::assertNull($entity->getProduct());
        static::assertNull($entity->getSalesChannel());
        static::assertSame('2026-01-02 03:04:05', $entity->getCreatedAt()?->format('Y-m-d H:i:s'));
        static::assertSame('2026-02-03 04:05:06', $entity->getUpdatedAt()?->format('Y-m-d H:i:s'));
    }
}
