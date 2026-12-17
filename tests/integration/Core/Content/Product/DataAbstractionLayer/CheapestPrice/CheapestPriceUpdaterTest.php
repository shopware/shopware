<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\DataAbstractionLayer\CheapestPrice;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CheapestPriceContainer;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPriceQuantitySelector;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPriceUpdater;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\Test\Assert\Serialization;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;

/**
 * @internal
 */
#[Package('framework')]
class CheapestPriceUpdaterTest extends TestCase
{
    use IntegrationTestBehaviour;

    public function testUnchangedPricesStillMigrateStorage(): void
    {
        if (Feature::has('v6.9.0.0')) {
            Feature::skipTestIfActive('v6.9.0.0', $this);
        }

        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        $product = (new ProductBuilder($ids, 'unchanged'))->price(100)->build();
        static::getContainer()->get('product.repository')->create([$product], $context);
        $connection = static::getContainer()->get(Connection::class);
        $key = ['id' => $ids->getBytes('unchanged')];
        $blob = $connection->fetchOne('SELECT cheapest_price_blob FROM product WHERE id = :id', $key);
        static::assertIsString($blob);

        // A pre-upgrade row has the same price, but still needs a storage migration.
        $connection->update('product', ['cheapest_price' => $blob, 'cheapest_price_blob' => null], $key);
        static::getContainer()->get(CheapestPriceUpdater::class)->update([$product['id']], $context);

        $row = $connection->fetchAssociative('SELECT cheapest_price, cheapest_price_blob FROM product WHERE id = :id', $key);
        static::assertIsArray($row);
        static::assertSame($blob, $row['cheapest_price_blob']);
        static::assertSame(Feature::isActive('v6.8.0.0') ? null : $blob, $row['cheapest_price']);

        // A dual-written 6.7 row also needs clearing when its price is unchanged in 6.8.
        $connection->update('product', ['cheapest_price' => $blob], $key);
        static::getContainer()->get(CheapestPriceUpdater::class)->update([$product['id']], $context);
        static::assertSame(
            Feature::isActive('v6.8.0.0') ? null : $blob,
            $connection->fetchOne('SELECT cheapest_price FROM product WHERE id = :id', $key)
        );
    }

    public function testLegacyWritesStopOnlyAtTheMajorCutover(): void
    {
        $blobOnly = Feature::has('v6.9.0.0') && Feature::isActive('v6.9.0.0');
        $ids = new IdsCollection();
        $product = (new ProductBuilder($ids, 'cutover'))->price(100)->build();
        $context = Context::createDefaultContext();
        $connection = static::getContainer()->get(Connection::class);
        static::getContainer()->get('product.repository')->create([$product], $context);
        if (!$blobOnly) {
            $connection->executeStatement('UPDATE product SET cheapest_price = :legacy WHERE id = :id', [
                'legacy' => 'old-writer',
                'id' => $ids->getBytes('cutover'),
            ]);
        }

        static::getContainer()->get(CheapestPriceUpdater::class)->update([$product['id']], $context);

        $columns = $blobOnly ? 'cheapest_price_blob' : 'cheapest_price, cheapest_price_blob';
        $row = $connection->fetchAssociative('SELECT ' . $columns . ' FROM product WHERE id = :id', ['id' => $ids->getBytes('cutover')]);
        static::assertIsArray($row);
        static::assertIsString($row['cheapest_price_blob']);
        Serialization::assertUnserializedInstanceOf(CheapestPriceContainer::class, $row['cheapest_price_blob']);
        if (!$blobOnly) {
            static::assertSame(Feature::isActive('v6.8.0.0') ? null : $row['cheapest_price_blob'], $row['cheapest_price']);
        }
    }

    public function testCheapestPriceFilteredBySalesChannelId(): void
    {
        $ids = new IdsCollection();

        $salesChannelId1 = TestDefaults::SALES_CHANNEL;

        $context = Context::createDefaultContext();

        $productBuilder = (new ProductBuilder($ids, 'testSalesChannelFilter_p1'))
            ->price(100.0)
            ->variant((new ProductBuilder($ids, 'testSalesChannelFilter_v1'))
                ->price(80.0)
                ->visibility($salesChannelId1)
                ->build())
            ->variant((new ProductBuilder($ids, 'testSalesChannelFilter_v2'))
                ->price(90.0)
                ->visibility()
                ->build());

        $productData = $productBuilder->build();
        $this->getContainer()->get('product.repository')->create([$productData], $context);

        $parentId = $productData['id'];
        $variantId1 = $productData['children'][0]['id'];

        $connection = $this->getContainer()->get(Connection::class);
        $quantitySelector = new CheapestPriceQuantitySelector();
        $eventDispatcher = $this->getContainer()->get('event_dispatcher');

        $updater = new CheapestPriceUpdater($connection, $quantitySelector, $eventDispatcher);
        $updater->update([$parentId], $context);

        $cheapestPriceRaw = $connection->fetchOne(
            'SELECT cheapest_price_blob FROM product WHERE id = UNHEX(:id) AND version_id = UNHEX(:version)',
            [
                'id' => str_replace('-', '', $parentId),
                'version' => str_replace('-', '', $context->getVersionId()),
            ]
        );

        static::assertIsString($cheapestPriceRaw, 'Cheapest price should be stored');
        static::assertNotSame('', $cheapestPriceRaw, 'Cheapest price should be stored');

        if (!Feature::isActive('v6.8.0.0')) {
            static::assertSame($cheapestPriceRaw, $connection->fetchOne(
                'SELECT cheapest_price FROM product WHERE id = UNHEX(:id) AND version_id = UNHEX(:version)',
                ['id' => $parentId, 'version' => $context->getVersionId()]
            ));
        }

        $cheapestPrice = Serialization::assertUnserializedInstanceOf(CheapestPriceContainer::class, $cheapestPriceRaw);

        $context = new Context(
            new SalesChannelApiSource($salesChannelId1)
        );

        $resolvedPrice = $cheapestPrice->resolve($context);
        static::assertNotNull($resolvedPrice);
        static::assertSame($variantId1, $resolvedPrice->getVariantId());

        $price = $resolvedPrice->getPrice()->first();
        static::assertNotNull($price);
        static::assertSame(80.0, $price->getGross());
    }

    public function testStandaloneProductThatBecomesAVariantInheritsTheParentCheapestPrice(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        $repository = $this->getContainer()->get('product.repository');

        $repository->create([
            (new ProductBuilder($ids, 'parent'))->price(20.0)->visibility()->build(),
            (new ProductBuilder($ids, 'formerStandalone'))->price(20.0, listPriceGross: 40.0)->visibility()->build(),
        ], $context);

        static::assertNotNull($this->fetchOwnCheapestPrice($ids->get('formerStandalone')), 'The standalone product stores its own cheapest price');

        $repository->update([['id' => $ids->get('formerStandalone'), 'parentId' => $ids->get('parent')]], $context);
        $repository->update([['id' => $ids->get('formerStandalone'), 'price' => [[
            'currencyId' => Defaults::CURRENCY,
            'gross' => 20.0,
            'net' => 20.0 / 115 * 100,
            'linked' => false,
        ]]]], $context);

        static::assertNull($this->fetchOwnCheapestPrice($ids->get('formerStandalone')), 'The variant must inherit the cheapest price of its parent');

        $salesChannelContext = $this->getContainer()->get(SalesChannelContextFactory::class)
            ->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);

        $variant = $this->getContainer()->get('sales_channel.product.repository')
            ->search(new Criteria([$ids->get('formerStandalone')]), $salesChannelContext)
            ->getEntities()
            ->first();

        static::assertInstanceOf(SalesChannelProductEntity::class, $variant);
        static::assertNull($variant->getCalculatedPrice()->getListPrice());
        static::assertNull($variant->getCalculatedCheapestPrice()->getListPrice(), 'The list price of the former standalone product must not survive');
    }

    public function testUpdateRemovesAStaleCheapestPriceFromAVariant(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();

        $this->getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'parent'))
                ->price(20.0)
                ->variant((new ProductBuilder($ids, 'variant'))->price(20.0)->build())
                ->build(),
        ], $context);

        $connection = $this->getContainer()->get(Connection::class);
        $storage = ['cheapest_price_blob' => $this->fetchOwnCheapestPrice($ids->get('parent'))];
        if (!Feature::has('v6.9.0.0') || !Feature::isActive('v6.9.0.0')) {
            $storage['cheapest_price'] = $storage['cheapest_price_blob'];
        }
        $connection->update('product', $storage, ['id' => $ids->getBytes('variant')]);
        static::assertNotNull($this->fetchOwnCheapestPrice($ids->get('variant')));

        $updater = new CheapestPriceUpdater($connection, new CheapestPriceQuantitySelector(), $this->getContainer()->get('event_dispatcher'));
        $updater->update([$ids->get('parent')], $context);

        static::assertNull($this->fetchOwnCheapestPrice($ids->get('variant')));
        static::assertNotNull($this->fetchOwnCheapestPrice($ids->get('parent')));
        if (!Feature::has('v6.9.0.0') || !Feature::isActive('v6.9.0.0')) {
            static::assertNull($connection->fetchOne('SELECT cheapest_price FROM product WHERE id = :id', ['id' => $ids->getBytes('variant')]));
        }
    }

    public function testHiddenCloseoutVariantsFollowTheStockInsteadOfTheStoredAvailableFlag(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();

        $this->getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'parent'))
                ->price(20.0)
                ->closeout()
                ->variant((new ProductBuilder($ids, 'soldOut'))->closeout()->stock(0)->build())
                ->variant((new ProductBuilder($ids, 'restocked'))->closeout()->stock(10)->build())
                ->build(),
        ], $context);

        $connection = $this->getContainer()->get(Connection::class);
        $connection->executeStatement(
            'UPDATE product SET available = :available WHERE id = :id',
            ['available' => 1, 'id' => Uuid::fromHexToBytes($ids->get('soldOut'))]
        );
        $connection->executeStatement(
            'UPDATE product SET available = :available WHERE id = :id',
            ['available' => 0, 'id' => Uuid::fromHexToBytes($ids->get('restocked'))]
        );

        $updater = new CheapestPriceUpdater($connection, new CheapestPriceQuantitySelector(), $this->getContainer()->get('event_dispatcher'));
        $updater->update([$ids->get('parent')], $context);

        $container = Serialization::assertUnserializedInstanceOf(CheapestPriceContainer::class, (string) $this->fetchOwnCheapestPrice($ids->get('parent')));

        static::assertSame([$ids->get('soldOut') => true], $container->getVars()['hiddenCloseoutVariantIds']);
    }

    private function fetchOwnCheapestPrice(string $productId): ?string
    {
        $value = $this->getContainer()->get(Connection::class)->fetchOne(
            'SELECT cheapest_price_blob FROM product WHERE id = :id AND version_id = :version',
            ['id' => Uuid::fromHexToBytes($productId), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)]
        );

        static::assertNotFalse($value, 'Product row must exist');

        return $value;
    }
}
