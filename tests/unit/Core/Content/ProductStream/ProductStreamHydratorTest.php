<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ProductStream;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ProductStream\Aggregate\ProductStreamTranslation\ProductStreamTranslationDefinition;
use Shopware\Core\Content\ProductStream\ProductStreamDefinition;
use Shopware\Core\Content\ProductStream\ProductStreamEntity;
use Shopware\Core\Content\ProductStream\ProductStreamHydrator;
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
#[CoversClass(ProductStreamHydrator::class)]
class ProductStreamHydratorTest extends TestCase
{
    public function testHydration(): void
    {
        $container = new ContainerBuilder();
        $hydrator = new ProductStreamHydrator($container);
        $container->set(ProductStreamHydrator::class, $hydrator);
        $registry = new StaticDefinitionInstanceRegistry(
            [
                ProductStreamDefinition::class,
                ProductStreamTranslationDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(ProductStreamDefinition::class);
        $id = Uuid::randomBytes();

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => $id,
            'test.apiFilter' => '[{"type":"equals","field":"active","value":true}]',
            'test.invalid' => '0',
            'test.internal' => '1',
            'test.displayAsGroup' => '0',
            'test.name' => 'Active products',
            'test.translation.name' => 'Active products',
            'test.customFields' => '{"foo":7}',
            'test.translation.customFields' => '{"foo":7}',
            'test.createdAt' => '2026-01-02 03:04:05.000',
            'test.updatedAt' => '2026-02-03 04:05:06.000',
        ]], 'test', Context::createDefaultContext());

        static::assertCount(1, $entities);
        $entity = $entities->first();
        static::assertInstanceOf(ProductStreamEntity::class, $entity);
        static::assertSame(Uuid::fromBytesToHex($id), $entity->getId());
        static::assertSame([['type' => 'equals', 'field' => 'active', 'value' => true]], $entity->getApiFilter());
        static::assertFalse($entity->isInvalid());
        static::assertTrue($entity->isInternal());
        static::assertFalse($entity->isDisplayAsGroup());
        static::assertSame('Active products', $entity->getName());
        static::assertSame(['foo' => 7], $entity->getCustomFields());
        static::assertSame(['foo' => 7], $entity->getTranslation('customFields'));
        static::assertSame('2026-01-02 03:04:05', $entity->getCreatedAt()?->format('Y-m-d H:i:s'));
        static::assertSame('2026-02-03 04:05:06', $entity->getUpdatedAt()?->format('Y-m-d H:i:s'));
    }
}
