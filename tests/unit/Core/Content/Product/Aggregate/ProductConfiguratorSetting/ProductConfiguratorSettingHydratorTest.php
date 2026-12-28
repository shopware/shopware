<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Aggregate\ProductConfiguratorSetting;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductConfiguratorSetting\ProductConfiguratorSettingDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductConfiguratorSetting\ProductConfiguratorSettingEntity;
use Shopware\Core\Content\Product\Aggregate\ProductConfiguratorSetting\ProductConfiguratorSettingHydrator;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductConfiguratorSettingHydrator::class)]
class ProductConfiguratorSettingHydratorTest extends TestCase
{
    public function testHydration(): void
    {
        $container = new ContainerBuilder();
        $hydrator = new ProductConfiguratorSettingHydrator($container);
        $container->set(ProductConfiguratorSettingHydrator::class, $hydrator);
        $registry = new StaticDefinitionInstanceRegistry(
            [
                ProductConfiguratorSettingDefinition::class,
                ProductDefinition::class,
                MediaDefinition::class,
                PropertyGroupOptionDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(ProductConfiguratorSettingDefinition::class);
        $id = Uuid::randomBytes();
        $productId = Uuid::randomBytes();
        $mediaId = Uuid::randomBytes();
        $optionId = Uuid::randomBytes();

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => $id,
            'test.versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'test.productId' => $productId,
            'test.mediaId' => $mediaId,
            'test.optionId' => $optionId,
            'test.position' => '3',
            'test.price' => Json::encode([['currencyId' => Defaults::CURRENCY, 'net' => 5, 'gross' => 5.95, 'linked' => true]]),
            'test.customFields' => '{"foo":7}',
            'test.createdAt' => '2026-01-02 03:04:05.000',
            'test.updatedAt' => '2026-02-03 04:05:06.000',
        ]], 'test', Context::createDefaultContext());

        static::assertCount(1, $entities);
        $entity = $entities->first();
        static::assertInstanceOf(ProductConfiguratorSettingEntity::class, $entity);
        static::assertSame(Uuid::fromBytesToHex($id), $entity->getId());
        static::assertSame(Defaults::LIVE_VERSION, $entity->getVersionId());
        static::assertSame(Uuid::fromBytesToHex($productId), $entity->getProductId());
        static::assertSame(Uuid::fromBytesToHex($mediaId), $entity->getMediaId());
        static::assertSame(Uuid::fromBytesToHex($optionId), $entity->getOptionId());
        static::assertSame(3, $entity->getPosition());
        static::assertSame([['currencyId' => Defaults::CURRENCY, 'net' => 5, 'gross' => 5.95, 'linked' => true]], $entity->getPrice());
        static::assertSame(['foo' => 7], $entity->getCustomFields());
        static::assertSame('2026-01-02 03:04:05', $entity->getCreatedAt()?->format('Y-m-d H:i:s'));
        static::assertSame('2026-02-03 04:05:06', $entity->getUpdatedAt()?->format('Y-m-d H:i:s'));
    }
}
