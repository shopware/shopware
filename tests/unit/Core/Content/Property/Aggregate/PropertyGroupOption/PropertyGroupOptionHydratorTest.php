<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Property\Aggregate\PropertyGroupOption;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionDefinition;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionEntity;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionHydrator;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOptionTranslation\PropertyGroupOptionTranslationDefinition;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupTranslation\PropertyGroupTranslationDefinition;
use Shopware\Core\Content\Property\PropertyGroupDefinition;
use Shopware\Core\Content\Property\PropertyGroupHydrator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityReader;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(PropertyGroupOptionHydrator::class)]
class PropertyGroupOptionHydratorTest extends TestCase
{
    public function testHydration(): void
    {
        $container = new ContainerBuilder();
        $hydrator = new PropertyGroupOptionHydrator($container);
        $container->set(PropertyGroupOptionHydrator::class, $hydrator);
        $registry = new StaticDefinitionInstanceRegistry(
            [
                PropertyGroupOptionDefinition::class,
                PropertyGroupOptionTranslationDefinition::class,
                PropertyGroupDefinition::class,
                PropertyGroupTranslationDefinition::class,
                MediaDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(PropertyGroupOptionDefinition::class);
        $id = Uuid::randomBytes();
        $groupId = Uuid::randomBytes();
        $mediaId = Uuid::randomBytes();
        $productId = Uuid::randomHex();
        $container->set(PropertyGroupHydrator::class, new PropertyGroupHydrator($container));

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => $id,
            'test.groupId' => $groupId,
            'test.mediaId' => $mediaId,
            'test.colorHexCode' => '#ff0000',
            'test.name' => 'Red',
            'test.translation.name' => 'Red',
            'test.position' => '2',
            'test.translation.position' => '2',
            'test.customFields' => '{"foo":7}',
            'test.translation.customFields' => '{"foo":7}',
            'test.group.id' => $groupId,
            'test.group.name' => 'Color',
            'test.group.translation.name' => 'Color',
            'test.productProperties.id_mapping' => $productId,
            'test.createdAt' => '2026-01-02 03:04:05.000',
            'test.updatedAt' => '2026-02-03 04:05:06.000',
        ]], 'test', Context::createDefaultContext());

        static::assertCount(1, $entities);
        $entity = $entities->first();
        static::assertInstanceOf(PropertyGroupOptionEntity::class, $entity);
        static::assertSame(Uuid::fromBytesToHex($id), $entity->getId());
        static::assertSame(Uuid::fromBytesToHex($groupId), $entity->getGroupId());
        static::assertSame(Uuid::fromBytesToHex($mediaId), $entity->getMediaId());
        static::assertSame('#ff0000', $entity->getColorHexCode());
        static::assertSame('Red', $entity->getName());
        static::assertSame(2, $entity->getPosition());
        static::assertSame(['foo' => 7], $entity->getCustomFields());
        $group = $entity->getGroup();
        static::assertNotNull($group);
        static::assertSame(Uuid::fromBytesToHex($groupId), $group->getId());
        static::assertSame('Color', $group->getName());
        $mapping = $entity->getExtension(EntityReader::INTERNAL_MAPPING_STORAGE);
        static::assertInstanceOf(ArrayStruct::class, $mapping);
        static::assertSame([$productId], $mapping->get('productProperties'));
        static::assertSame('2026-01-02 03:04:05', $entity->getCreatedAt()?->format('Y-m-d H:i:s'));
        static::assertSame('2026-02-03 04:05:06', $entity->getUpdatedAt()?->format('Y-m-d H:i:s'));
    }
}
