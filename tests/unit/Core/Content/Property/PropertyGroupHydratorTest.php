<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Property;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupTranslation\PropertyGroupTranslationDefinition;
use Shopware\Core\Content\Property\PropertyGroupDefinition;
use Shopware\Core\Content\Property\PropertyGroupEntity;
use Shopware\Core\Content\Property\PropertyGroupHydrator;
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
#[CoversClass(PropertyGroupHydrator::class)]
class PropertyGroupHydratorTest extends TestCase
{
    public function testHydration(): void
    {
        $container = new ContainerBuilder();
        $hydrator = new PropertyGroupHydrator($container);
        $container->set(PropertyGroupHydrator::class, $hydrator);
        $registry = new StaticDefinitionInstanceRegistry(
            [
                PropertyGroupDefinition::class,
                PropertyGroupTranslationDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(PropertyGroupDefinition::class);
        $id = Uuid::randomBytes();

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => $id,
            'test.displayType' => 'color',
            'test.sortingType' => 'alphanumeric',
            'test.filterable' => '1',
            'test.visibleOnProductDetailPage' => '0',
            'test.name' => 'Color',
            'test.translation.name' => 'Color',
            'test.position' => '2',
            'test.translation.position' => '2',
            'test.customFields' => '{"foo":7}',
            'test.translation.customFields' => '{"foo":7}',
            'test.createdAt' => '2026-01-02 03:04:05.000',
            'test.updatedAt' => '2026-02-03 04:05:06.000',
        ]], 'test', Context::createDefaultContext());

        static::assertCount(1, $entities);
        $entity = $entities->first();
        static::assertInstanceOf(PropertyGroupEntity::class, $entity);
        static::assertSame(Uuid::fromBytesToHex($id), $entity->getId());
        static::assertSame('color', $entity->getDisplayType());
        static::assertSame('alphanumeric', $entity->getSortingType());
        static::assertTrue($entity->getFilterable());
        static::assertFalse($entity->getVisibleOnProductDetailPage());
        static::assertSame('Color', $entity->getName());
        static::assertSame(2, $entity->getPosition());
        static::assertSame(['foo' => 7], $entity->getCustomFields());
        static::assertSame('2026-01-02 03:04:05', $entity->getCreatedAt()?->format('Y-m-d H:i:s'));
        static::assertSame('2026-02-03 04:05:06', $entity->getUpdatedAt()?->format('Y-m-d H:i:s'));
    }
}
