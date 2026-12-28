<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\CmsPageDefinition;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductFeatureSet\ProductFeatureSetDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductMedia\ProductMediaDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductTranslation\ProductTranslationDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\ProductHydrator;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityHydrator;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityReader;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Util\Json;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\DeliveryTime\DeliveryTimeDefinition;
use Shopware\Core\System\Tax\TaxDefinition;
use Shopware\Core\System\Unit\UnitDefinition;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductHydrator::class)]
class ProductHydratorTest extends TestCase
{
    private ProductHydrator $hydrator;

    private StaticDefinitionInstanceRegistry $registry;

    protected function setUp(): void
    {
        $container = new ContainerBuilder();
        $this->hydrator = new ProductHydrator($container);
        $container->set(ProductHydrator::class, $this->hydrator);
        $container->set(EntityHydrator::class, new EntityHydrator($container));
        $this->registry = new StaticDefinitionInstanceRegistry(
            [
                ProductDefinition::class,
                ProductTranslationDefinition::class,
                DeliveryTimeDefinition::class,
                TaxDefinition::class,
                ProductManufacturerDefinition::class,
                UnitDefinition::class,
                ProductMediaDefinition::class,
                ProductFeatureSetDefinition::class,
                CmsPageDefinition::class,
                MediaDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testNullStatesPreserveTheEmptyArrayDefault(): void
    {
        $definition = $this->registry->get(ProductDefinition::class);

        $entities = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => Uuid::randomBytes(),
            'test.versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'test.states' => null,
        ]], 'test', Context::createDefaultContext());

        $entity = $entities->first();
        static::assertInstanceOf(ProductEntity::class, $entity);
        static::assertSame([], $entity->getStates());
    }

    public function testHydration(): void
    {
        $definition = $this->registry->get(ProductDefinition::class);
        $id = Uuid::randomBytes();
        $taxId = Uuid::randomBytes();
        $manufacturerId = Uuid::randomBytes();
        $unitId = Uuid::randomBytes();
        $categoryId = Uuid::randomHex();
        $optionId = Uuid::randomHex();
        $price = [['currencyId' => Defaults::CURRENCY, 'net' => 10, 'gross' => 11.9, 'linked' => true]];

        $entities = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => $id,
            'test.versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'test.taxId' => $taxId,
            'test.manufacturerId' => $manufacturerId,
            'test.unitId' => $unitId,
            'test.productNumber' => 'SHIRT-RED',
            'test.price' => Json::encode($price),
            'test.purchasePrices' => Json::encode($price),
            'test.stock' => '12',
            'test.availableStock' => '9',
            'test.restockTime' => '5',
            'test.autoIncrement' => '42',
            'test.active' => '1',
            'test.available' => '1',
            'test.type' => 'physical',
            'test.isCloseout' => '0',
            'test.displayGroup' => 'red-shirts',
            'test.manufacturerNumber' => 'ACME-RED',
            'test.ean' => '1234567890123',
            'test.purchaseSteps' => '2',
            'test.minPurchase' => '2',
            'test.maxPurchase' => '10',
            'test.purchaseUnit' => '0.5',
            'test.referenceUnit' => '1',
            'test.shippingFree' => '0',
            'test.markAsTopseller' => '1',
            'test.weight' => '0.25',
            'test.width' => '10.5',
            'test.height' => '20.5',
            'test.length' => '30.5',
            'test.releaseDate' => '2026-01-02 03:04:05.000',
            'test.ratingAverage' => '4.5',
            'test.categoryTree' => Json::encode([$categoryId]),
            'test.categoryIds' => Json::encode([$categoryId]),
            'test.options.id_mapping' => $optionId,
            'test.childCount' => '3',
            'test.customFieldSetSelectionActive' => '1',
            'test.sales' => '15',
            'test.name' => 'Red shirt',
            'test.translation.name' => 'Red shirt',
            'test.customFields' => '{"foo":7,"unset":null}',
            'test.translation.customFields' => '{"foo":7,"unset":null}',
            'test.tax.id' => $taxId,
            'test.tax.taxRate' => '19',
            'test.tax.name' => 'Standard rate',
            'test.tax.position' => '1',
            'test.createdAt' => '2026-01-02 03:04:05.000',
            'test.updatedAt' => '2026-02-03 04:05:06.000',
        ]], 'test', Context::createDefaultContext());

        static::assertCount(1, $entities);
        $entity = $entities->first();
        static::assertInstanceOf(ProductEntity::class, $entity);
        static::assertSame(Uuid::fromBytesToHex($id), $entity->getId());
        static::assertSame(Defaults::LIVE_VERSION, $entity->getVersionId());
        static::assertSame(Uuid::fromBytesToHex($taxId), $entity->getTaxId());
        static::assertSame(Uuid::fromBytesToHex($manufacturerId), $entity->getManufacturerId());
        static::assertSame(Uuid::fromBytesToHex($unitId), $entity->getUnitId());
        static::assertSame('SHIRT-RED', $entity->getProductNumber());
        $currencyPrice = $entity->getCurrencyPrice(Defaults::CURRENCY);
        static::assertNotNull($currencyPrice);
        static::assertSame(10.0, $currencyPrice->getNet());
        static::assertSame(11.9, $currencyPrice->getGross());
        $purchasePrice = $entity->getPurchasePrices()?->getCurrencyPrice(Defaults::CURRENCY);
        static::assertNotNull($purchasePrice);
        static::assertSame(11.9, $purchasePrice->getGross());
        static::assertSame(12, $entity->getStock());
        static::assertSame(9, $entity->getAvailableStock());
        static::assertSame(5, $entity->getRestockTime());
        static::assertSame(42, $entity->getAutoIncrement());
        static::assertTrue($entity->getActive());
        static::assertTrue($entity->getAvailable());
        static::assertSame('physical', $entity->getType());
        static::assertFalse($entity->getIsCloseout());
        static::assertSame('red-shirts', $entity->getDisplayGroup());
        static::assertSame('ACME-RED', $entity->getManufacturerNumber());
        static::assertSame('1234567890123', $entity->getEan());
        static::assertSame(2, $entity->getPurchaseSteps());
        static::assertSame(2, $entity->getMinPurchase());
        static::assertSame(10, $entity->getMaxPurchase());
        static::assertSame(0.5, $entity->getPurchaseUnit());
        static::assertSame(1.0, $entity->getReferenceUnit());
        static::assertFalse($entity->getShippingFree());
        static::assertTrue($entity->getMarkAsTopseller());
        static::assertSame(0.25, $entity->getWeight());
        static::assertSame(10.5, $entity->getWidth());
        static::assertSame(20.5, $entity->getHeight());
        static::assertSame(30.5, $entity->getLength());
        static::assertSame('2026-01-02 03:04:05', $entity->getReleaseDate()?->format('Y-m-d H:i:s'));
        static::assertSame(4.5, $entity->getRatingAverage());
        static::assertSame([$categoryId], $entity->getCategoryTree());
        static::assertSame([$categoryId], $entity->getCategoryIds());
        static::assertSame(3, $entity->getChildCount());
        static::assertTrue($entity->getCustomFieldSetSelectionActive());
        static::assertSame(15, $entity->getSales());
        static::assertSame('Red shirt', $entity->getName());
        static::assertSame('Red shirt', $entity->getTranslation('name'));
        static::assertSame(['foo' => 7, 'unset' => null], $entity->getCustomFields());
        static::assertSame(['foo' => 7], $entity->getTranslation('customFields'));
        $mapping = $entity->getExtension(EntityReader::INTERNAL_MAPPING_STORAGE);
        static::assertInstanceOf(ArrayStruct::class, $mapping);
        static::assertSame([$optionId], $mapping->get('options'));
        $tax = $entity->getTax();
        static::assertNotNull($tax);
        static::assertSame('Standard rate', $tax->getName());
        static::assertSame(19.0, $tax->getTaxRate());
        static::assertSame('2026-01-02 03:04:05', $entity->getCreatedAt()?->format('Y-m-d H:i:s'));
        static::assertSame('2026-02-03 04:05:06', $entity->getUpdatedAt()?->format('Y-m-d H:i:s'));
    }

    public function testHydrationMergesInheritedCustomFieldsAcrossLanguages(): void
    {
        $definition = $this->registry->get(ProductDefinition::class);
        $parentId = Uuid::randomBytes();
        $context = new Context(new SystemSource(), languageIdChain: [str_repeat('1', 32), Defaults::LANGUAGE_SYSTEM], considerInheritance: true);

        $entities = $this->hydrator->hydrate(new EntityCollection(), $definition->getEntityClass(), $definition, [[
            'test.id' => Uuid::randomBytes(),
            'test.versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'test.parentId' => $parentId,
            'test.name' => 'Fallback shirt',
            'test.translation.name' => 'Fallback shirt',
            'test.translation.override_1.name' => null,
            'test.translation.override_1.customFields' => '{"child":true,"shared":null}',
            'test.parent.translation.override_1.customFields' => '{"parent":true,"shared":"parent"}',
            'test.translation.customFields' => '{"fallback":true}',
            'test.parent.translation.customFields' => '{"root":true}',
        ]], 'test', $context);

        $entity = $entities->first();
        static::assertInstanceOf(ProductEntity::class, $entity);
        static::assertSame(Uuid::fromBytesToHex($parentId), $entity->getParentId());
        static::assertNull($entity->getName());
        static::assertSame('Fallback shirt', $entity->getTranslation('name'));
        static::assertSame(['parent' => true, 'shared' => 'parent', 'child' => true], $entity->getCustomFields());
        static::assertSame(['root' => true, 'fallback' => true, 'parent' => true, 'shared' => 'parent', 'child' => true], $entity->getTranslation('customFields'));
    }
}
