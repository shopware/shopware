<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\ImportExport\Event\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\ImportExport\Event\ImportExportBeforeImportRecordEvent;
use Shopware\Core\Content\ImportExport\Event\Subscriber\PriceMergeSubscriber;
use Shopware\Core\Content\ImportExport\Struct\Config;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\Price;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\PriceCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[CoversClass(PriceMergeSubscriber::class)]
class PriceMergeSubscriberTest extends TestCase
{
    private const PRODUCT_ID = '0195d1a7c8e47a1e8b9f2c3d4e5f6a7b';
    private const USD = '0195d1a7c8e47a1e8b9f2c3d4e5f6a7c';

    public function testKeepsStoredListPriceRegulationPriceAndCurrenciesTheRowDoesNotProvide(): void
    {
        $stored = new PriceCollection([
            new Price(Defaults::CURRENCY, 10.0, 11.9, false, new Price(Defaults::CURRENCY, 20.0, 23.8, false), null, new Price(Defaults::CURRENCY, 9.0, 10.71, false)),
            new Price(self::USD, 12.0, 14.28, false),
        ]);

        $record = $this->dispatch($stored, [
            'id' => self::PRODUCT_ID,
            'price' => [
                Defaults::CURRENCY => ['currencyId' => Defaults::CURRENCY, 'net' => 15.0, 'gross' => 17.85, 'linked' => true, 'listPrice' => null, 'regulationPrice' => null],
            ],
        ]);

        $default = $record['price'][Defaults::CURRENCY];
        static::assertSame(15.0, $default['net'], 'The row price wins for a currency it provides');
        static::assertTrue($default['linked']);
        static::assertSame(20.0, $default['listPrice']['net'], 'An unmapped list price keeps the stored one');
        static::assertSame(9.0, $default['regulationPrice']['net'], 'An unmapped regulation price keeps the stored one');
        static::assertSame(12.0, $record['price'][self::USD]['net'], 'A currency missing from the row keeps its stored price');
    }

    public function testRowListPriceOverridesStoredListPrice(): void
    {
        $stored = new PriceCollection([
            new Price(Defaults::CURRENCY, 10.0, 11.9, false, new Price(Defaults::CURRENCY, 20.0, 23.8, false)),
        ]);
        $rowListPrice = ['currencyId' => Defaults::CURRENCY, 'net' => 30.0, 'gross' => 35.7, 'linked' => false];

        $record = $this->dispatch($stored, [
            'id' => self::PRODUCT_ID,
            'price' => [
                Defaults::CURRENCY => ['currencyId' => Defaults::CURRENCY, 'net' => 10.0, 'gross' => 11.9, 'linked' => false, 'listPrice' => $rowListPrice],
            ],
        ]);

        static::assertSame($rowListPrice, $record['price'][Defaults::CURRENCY]['listPrice']);
    }

    public function testLeavesRecordOfNewEntityUntouched(): void
    {
        $record = [
            'id' => self::PRODUCT_ID,
            'price' => [
                Defaults::CURRENCY => ['currencyId' => Defaults::CURRENCY, 'net' => 10.0, 'gross' => 11.9, 'linked' => false, 'listPrice' => null],
            ],
        ];

        static::assertSame($record, $this->dispatch(null, $record));
    }

    public function testLeavesRecordUntouchedWhenUserCannotReadEntity(): void
    {
        $stored = new PriceCollection([
            new Price(Defaults::CURRENCY, 10.0, 11.9, false, new Price(Defaults::CURRENCY, 20.0, 23.8, false)),
            new Price(self::USD, 12.0, 14.28, false),
        ]);
        $record = [
            'id' => self::PRODUCT_ID,
            'price' => [
                Defaults::CURRENCY => ['currencyId' => Defaults::CURRENCY, 'net' => 15.0, 'gross' => 17.85, 'linked' => false, 'listPrice' => null],
            ],
        ];

        $source = new AdminApiSource('0195d1a7c8e47a1e8b9f2c3d4e5f6a7d');
        $source->setPermissions(['product:update']);

        static::assertSame(
            $record,
            $this->dispatch($stored, $record, Context::createDefaultContext($source)),
            'Stored prices must not reach a record that may end up in the invalid-records file of a user without read access',
        );
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array<string, mixed>
     */
    private function dispatch(?PriceCollection $storedPrice, array $record, ?Context $context = null): array
    {
        $products = new ProductCollection();
        if ($storedPrice !== null) {
            $product = new ProductEntity();
            $product->setId(self::PRODUCT_ID);
            $product->setPrice($storedPrice);
            $products->add($product);
        }

        $staticRegistry = new StaticDefinitionInstanceRegistry(
            [ProductDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );

        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $registry->method('has')->willReturn(true);
        $registry->method('getByEntityName')->willReturn($staticRegistry->getByEntityName(ProductDefinition::ENTITY_NAME));
        $registry->method('getRepository')->willReturn(new StaticEntityRepository([$products]));

        $event = new ImportExportBeforeImportRecordEvent(
            $record,
            [],
            new Config([], ['sourceEntity' => ProductDefinition::ENTITY_NAME], []),
            $context ?? Context::createDefaultContext(),
        );

        (new PriceMergeSubscriber($registry))->onBeforeImportRecord($event);

        return $event->getRecord();
    }
}
