<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Aggregate\ProductPrice;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductPrice\ProductPriceDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductPrice\ProductPriceEntity;
use Shopware\Core\Content\Product\Aggregate\ProductPrice\ProductPriceHydrator;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Rule\RuleDefinition;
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
#[CoversClass(ProductPriceHydrator::class)]
class ProductPriceHydratorTest extends TestCase
{
    public function testHydration(): void
    {
        $container = new ContainerBuilder();
        $hydrator = new ProductPriceHydrator($container);
        $container->set(ProductPriceHydrator::class, $hydrator);
        $registry = new StaticDefinitionInstanceRegistry(
            [
                ProductPriceDefinition::class,
                ProductDefinition::class,
                RuleDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
        $definition = $registry->get(ProductPriceDefinition::class);
        $id = Uuid::randomBytes();
        $productId = Uuid::randomBytes();
        $ruleId = Uuid::randomBytes();

        $entities = $hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => $id,
            'test.versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'test.productId' => $productId,
            'test.ruleId' => $ruleId,
            'test.quantityStart' => '5',
            'test.quantityEnd' => '10',
            'test.price' => Json::encode([['currencyId' => Defaults::CURRENCY, 'net' => 10, 'gross' => 11.9, 'linked' => true]]),
            'test.customFields' => '{"foo":7}',
            'test.createdAt' => '2026-01-02 03:04:05.000',
            'test.updatedAt' => '2026-02-03 04:05:06.000',
        ]], 'test', Context::createDefaultContext());

        static::assertCount(1, $entities);
        $entity = $entities->first();
        static::assertInstanceOf(ProductPriceEntity::class, $entity);
        static::assertSame(Uuid::fromBytesToHex($id), $entity->getId());
        static::assertSame(Defaults::LIVE_VERSION, $entity->getVersionId());
        static::assertSame(Uuid::fromBytesToHex($productId), $entity->getProductId());
        static::assertSame(Uuid::fromBytesToHex($ruleId), $entity->getRuleId());
        static::assertSame(5, $entity->getQuantityStart());
        static::assertSame(10, $entity->getQuantityEnd());
        $price = $entity->getPrice()->getCurrencyPrice(Defaults::CURRENCY);
        static::assertNotNull($price);
        static::assertSame(10.0, $price->getNet());
        static::assertSame(11.9, $price->getGross());
        static::assertTrue($price->getLinked());
        static::assertSame(['foo' => 7], $entity->getCustomFields());
        static::assertSame('2026-01-02 03:04:05', $entity->getCreatedAt()?->format('Y-m-d H:i:s'));
        static::assertSame('2026-02-03 04:05:06', $entity->getUpdatedAt()?->format('Y-m-d H:i:s'));
    }
}
