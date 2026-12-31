<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\DataAbstractionLayer\CheapestPrice;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CheapestPriceContainer;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPriceQuantitySelector;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPriceUpdater;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\ProductStream\Service\ProductStreamBuilder;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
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
    use SalesChannelApiTestBehaviour;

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

    public function testParentsMatchProductStreamWithCheapestPriceFilter(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();

        $this->getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'displayed'))
                ->price(100.0)
                ->visibility()
                ->variantListingConfig(['displayParent' => true])
                ->variant((new ProductBuilder($ids, 'displayed-s'))->price(80.0)->build())
                ->variant((new ProductBuilder($ids, 'displayed-m'))->build())
                ->build(),
            (new ProductBuilder($ids, 'regular'))
                ->price(100.0)
                ->visibility()
                ->variant((new ProductBuilder($ids, 'regular-s'))->price(80.0)->build())
                ->build(),
        ], $context);

        $this->getContainer()->get('product_stream.repository')->create([[
            'id' => $ids->get('stream'),
            'name' => 'With price',
            'filters' => [[
                'type' => 'range',
                'field' => 'cheapestPrice',
                'parameters' => ['gt' => 0],
            ]],
        ]], $context);

        $criteria = new Criteria($ids->getList(['displayed', 'displayed-s', 'displayed-m', 'regular', 'regular-s']));
        $this->getContainer()->get(ProductStreamBuilder::class)->enrichCriteria($criteria, $ids->get('stream'), $context);

        static::assertEqualsCanonicalizing(
            array_values($ids->getList(['displayed', 'displayed-s', 'displayed-m', 'regular', 'regular-s'])),
            $this->searchProductIds($criteria)
        );
    }

    public function testParentIsFilteredByItsCheapestVariantPrice(): void
    {
        $ids = new IdsCollection();

        $this->getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'parent'))
                ->price(100.0)
                ->visibility()
                ->variant((new ProductBuilder($ids, 'cheapest-by-default'))->price(80.0)->build())
                ->variant((new ProductBuilder($ids, 'cheapest-by-rule'))->price(90.0)->prices('rule', 60.0)->build())
                ->variant((new ProductBuilder($ids, 'inactive'))->price(10.0)->active(false)->build())
                ->build(),
        ], Context::createDefaultContext());

        static::assertSame([$ids->get('parent')], $this->searchProductIds($this->priceCriteria($ids->get('parent'), 80.0)));
        static::assertSame([], $this->searchProductIds($this->priceCriteria($ids->get('parent'), 60.0)));

        static::assertSame([$ids->get('parent')], $this->searchProductIds($this->priceCriteria($ids->get('parent'), 60.0), [$ids->get('rule')]));
        static::assertSame([], $this->searchProductIds($this->priceCriteria($ids->get('parent'), 80.0), [$ids->get('rule')]));
    }

    public function testVariantWithoutListPriceDoesNotInheritTheDiscountOfAnotherVariant(): void
    {
        $ids = new IdsCollection();

        $this->getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'parent'))
                ->price(100.0)
                ->visibility()
                ->variant((new ProductBuilder($ids, 'discounted'))->price(80.0, listPriceGross: 160.0)->build())
                ->variant((new ProductBuilder($ids, 'regular'))->price(90.0)->build())
                ->build(),
        ], Context::createDefaultContext());

        foreach (['product.cheapestPrice.percentage' => 50.0, 'product.cheapestPrice.listPrice' => 160.0] as $field => $value) {
            $criteria = (new Criteria(array_values($ids->getList(['parent', 'discounted', 'regular']))))
                ->addFilter(new EqualsFilter($field, $value));

            static::assertEqualsCanonicalizing(
                array_values($ids->getList(['parent', 'discounted'])),
                $this->searchProductIds($criteria),
                $field
            );
        }
    }

    public function testInactiveVariantDoesNotInheritThePriceOfAnotherVariant(): void
    {
        $ids = new IdsCollection();

        $this->getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'parent'))
                ->price(100.0)
                ->visibility()
                ->variant((new ProductBuilder($ids, 'active'))->price(80.0)->build())
                ->variant((new ProductBuilder($ids, 'inactive'))->price(999.0)->active(false)->build())
                ->build(),
        ], Context::createDefaultContext());

        // without the active check, like the product stream preview
        $availableFilter = new ProductAvailableFilter(TestDefaults::SALES_CHANNEL);
        $availableFilter->assign(['queries' => \array_slice($availableFilter->getQueries(), 0, -1)]);

        $criteria = (new Criteria(array_values($ids->getList(['parent', 'active', 'inactive']))))
            ->addFilter($availableFilter, new EqualsFilter('product.cheapestPrice', 80.0));

        static::assertEqualsCanonicalizing(array_values($ids->getList(['parent', 'active'])), $this->searchProductIds($criteria));
    }

    public function testParentLosesItsPriceWhenAllVariantsAreInactive(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        $repository = $this->getContainer()->get('product.repository');

        $repository->create([
            (new ProductBuilder($ids, 'parent'))
                ->price(100.0)
                ->visibility()
                ->variant((new ProductBuilder($ids, 'variant'))->price(80.0)->build())
                ->build(),
        ], $context);
        static::assertSame([$ids->get('parent')], $this->searchProductIds($this->priceCriteria($ids->get('parent'), 80.0)));

        $repository->update([['id' => $ids->get('variant'), 'active' => false]], $context);
        static::assertSame([], $this->searchProductIds($this->priceCriteria($ids->get('parent'), 80.0)));

        $repository->update([['id' => $ids->get('variant'), 'active' => true]], $context);
        static::assertSame([$ids->get('parent')], $this->searchProductIds($this->priceCriteria($ids->get('parent'), 80.0)));
    }

    public function testStandaloneProductThatBecomesAParentKeepsAnUpToDatePriceFilter(): void
    {
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        $repository = $this->getContainer()->get('product.repository');

        $repository->create([(new ProductBuilder($ids, 'parent'))->price(100.0)->visibility()->build()], $context);
        $repository->create([(new ProductBuilder($ids, 'variant'))->parent('parent')->price(80.0)->build()], $context);

        static::assertSame([$ids->get('parent')], $this->searchProductIds($this->priceCriteria($ids->get('parent'), 80.0)));
        static::assertSame([], $this->searchProductIds($this->priceCriteria($ids->get('parent'), 100.0)));
    }

    public function testParentPriceIgnoresVariantsHiddenInOneOfItsSalesChannels(): void
    {
        $ids = new IdsCollection();
        $otherSalesChannelId = Uuid::randomHex();
        $this->createSalesChannel(['id' => $otherSalesChannelId, 'domains' => []]);

        $this->getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'parent'))
                ->price(100.0)
                ->visibility()
                ->visibility($otherSalesChannelId)
                ->variant((new ProductBuilder($ids, 'hidden'))->price(40.0)->visibility($otherSalesChannelId)->build())
                ->variant((new ProductBuilder($ids, 'visible'))->price(90.0)->visibility()->visibility($otherSalesChannelId)->build())
                ->build(),
            (new ProductBuilder($ids, 'parent-in-one-channel'))
                ->price(100.0)
                ->visibility()
                ->variant((new ProductBuilder($ids, 'visible-in-more'))->price(80.0)->visibility()->visibility($otherSalesChannelId)->build())
                ->build(),
            (new ProductBuilder($ids, 'only-hidden-variants'))
                ->price(100.0)
                ->visibility()
                ->visibility($otherSalesChannelId)
                ->variant((new ProductBuilder($ids, 'hidden-only'))->price(40.0)->visibility($otherSalesChannelId)->build())
                ->build(),
        ], Context::createDefaultContext());

        static::assertSame([], $this->searchProductIds($this->priceCriteria($ids->get('parent'), 40.0)));
        static::assertSame([$ids->get('parent')], $this->searchProductIds($this->priceCriteria($ids->get('parent'), 90.0)));
        static::assertSame([$ids->get('parent-in-one-channel')], $this->searchProductIds($this->priceCriteria($ids->get('parent-in-one-channel'), 80.0)));
        static::assertSame([], $this->searchProductIds($this->priceCriteria($ids->get('only-hidden-variants'), 40.0)));
    }

    public function testRulePriceWithoutListPriceHasNoDiscount(): void
    {
        $ids = new IdsCollection();

        $this->getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'simple'))
                ->price(80.0, listPriceGross: 160.0)
                ->prices('rule', 60.0)
                ->visibility()
                ->build(),
            (new ProductBuilder($ids, 'parent'))
                ->price(100.0)
                ->visibility()
                ->variant((new ProductBuilder($ids, 'discounted'))->price(80.0, listPriceGross: 160.0)->build())
                ->variant((new ProductBuilder($ids, 'cheapest-by-rule'))->price(90.0)->prices('rule', 60.0)->build())
                ->build(),
        ], Context::createDefaultContext());

        $productIds = array_values($ids->getList(['simple', 'parent']));
        foreach (['product.cheapestPrice.percentage' => 50.0, 'product.cheapestPrice.listPrice' => 160.0] as $field => $value) {
            $criteria = (new Criteria($productIds))->addFilter(new EqualsFilter($field, $value));

            static::assertEqualsCanonicalizing($productIds, $this->searchProductIds($criteria), $field);
            static::assertSame([], $this->searchProductIds($criteria, [$ids->get('rule')]), $field);
        }
    }

    private function priceCriteria(string $productId, float $price): Criteria
    {
        return (new Criteria([$productId]))->addFilter(new EqualsFilter('product.cheapestPrice', $price));
    }

    /**
     * @param list<string> $ruleIds
     *
     * @return list<string>
     */
    private function searchProductIds(Criteria $criteria, array $ruleIds = []): array
    {
        $salesChannelContext = $this->getContainer()->get(SalesChannelContextFactory::class)
            ->create(Uuid::randomHex(), TestDefaults::SALES_CHANNEL);
        $salesChannelContext->setRuleIds($ruleIds);

        /** @var list<string> $productIds */
        $productIds = $this->getContainer()->get('sales_channel.product.repository')
            ->searchIds($criteria, $salesChannelContext)
            ->getIds();

        return $productIds;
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
