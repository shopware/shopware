<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ProductStream\Aggregate\ProductStreamFilter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductStream\Aggregate\ProductStreamFilter\ProductStreamFilterDefinition;
use Shopware\Core\Content\ProductStream\Aggregate\ProductStreamFilter\ProductStreamFilterEntity;
use Shopware\Core\Content\ProductStream\Aggregate\ProductStreamFilter\ProductStreamFilterHydrator;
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
#[CoversClass(ProductStreamFilterHydrator::class)]
class ProductStreamFilterHydratorTest extends TestCase
{
    public function testHydration(): void
    {
        $container = new ContainerBuilder();
        $hydrator = new ProductStreamFilterHydrator($container);
        $container->set(ProductStreamFilterHydrator::class, $hydrator);
        $registry = new StaticDefinitionInstanceRegistry(
            [
                ProductStreamFilterDefinition::class,
                ProductStreamDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(ProductStreamFilterDefinition::class);
        $id = Uuid::randomBytes();
        $streamId = Uuid::randomBytes();
        $parentId = Uuid::randomBytes();

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => $id,
            'test.productStreamId' => $streamId,
            'test.parentId' => $parentId,
            'test.type' => 'equals',
            'test.field' => 'active',
            'test.operator' => 'AND',
            'test.value' => '1',
            'test.parameters' => '{"value":true}',
            'test.position' => '2',
            'test.customFields' => '{"foo":7}',
            'test.createdAt' => '2026-01-02 03:04:05.000',
            'test.updatedAt' => '2026-02-03 04:05:06.000',
        ]], 'test', Context::createDefaultContext());

        static::assertCount(1, $entities);
        $entity = $entities->first();
        static::assertInstanceOf(ProductStreamFilterEntity::class, $entity);
        static::assertSame(Uuid::fromBytesToHex($id), $entity->getId());
        static::assertSame(Uuid::fromBytesToHex($streamId), $entity->getProductStreamId());
        static::assertSame(Uuid::fromBytesToHex($parentId), $entity->getParentId());
        static::assertSame('equals', $entity->getType());
        static::assertSame('active', $entity->getField());
        static::assertSame('AND', $entity->getOperator());
        static::assertSame('1', $entity->getValue());
        static::assertSame(['value' => true], $entity->getParameters());
        static::assertSame(2, $entity->getPosition());
        static::assertSame(['foo' => 7], $entity->getCustomFields());
        static::assertSame('2026-01-02 03:04:05', $entity->getCreatedAt()?->format('Y-m-d H:i:s'));
        static::assertSame('2026-02-03 04:05:06', $entity->getUpdatedAt()?->format('Y-m-d H:i:s'));
    }
}
