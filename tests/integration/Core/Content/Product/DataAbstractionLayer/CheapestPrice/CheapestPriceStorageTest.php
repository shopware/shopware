<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\DataAbstractionLayer\CheapestPrice;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CheapestPriceContainer;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductDefinition;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Read\EntityReaderInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('framework')]
class CheapestPriceStorageTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    /**
     * @return \Generator<string, array{?string, ?string, ?string, ?string, ?string}>
     */
    public static function inheritanceProvider(): \Generator
    {
        yield 'legacy child wins over its stale blob and migrated parent' => [null, 'parent blob', 'child legacy', 'stale child blob', 'child legacy'];
        yield 'migrated child wins over legacy parent' => ['parent legacy', 'stale parent blob', null, 'child blob', 'child blob'];
        yield 'empty child inherits legacy parent instead of stale parent blob' => ['parent legacy', 'stale parent blob', null, null, 'parent legacy'];
        yield 'empty child inherits migrated parent' => [null, 'parent blob', null, null, 'parent blob'];
        yield 'both generations may be empty' => [null, null, null, null, null];
    }

    #[DataProvider('inheritanceProvider')]
    public function testLegacyAndBlobSelectionPrecedesInheritance(?string $parentLegacy, ?string $parentBlob, ?string $childLegacy, ?string $childBlob, ?string $expected): void
    {
        if (Feature::has('v6.9.0.0')) {
            Feature::skipTestIfActive('v6.9.0.0', $this);
        }

        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        $product = (new ProductBuilder($ids, 'parent'))->price(100)
            ->variant((new ProductBuilder($ids, 'child'))->build())
            ->build();
        static::getContainer()->get('product.repository')->create([$product], $context);
        $connection = static::getContainer()->get(Connection::class);
        foreach ([['parent', $parentLegacy, $parentBlob], ['child', $childLegacy, $childBlob]] as [$key, $legacy, $blob]) {
            $connection->update('product', [
                'cheapest_price' => $this->serializePrice($legacy),
                'cheapest_price_blob' => $this->serializePrice($blob),
            ], ['id' => $ids->getBytes($key)]);
        }
        $context->setConsiderInheritance(true);
        $criteria = new Criteria([$ids->get('child')]);

        $loaded = static::getContainer()->get(EntityReaderInterface::class)->read(
            static::getContainer()->get(SalesChannelProductDefinition::class),
            $criteria,
            $context,
        )->first();

        static::assertNotNull($loaded);
        $price = $loaded->get('cheapestPrice');
        static::assertSame($this->serializePrice($expected), $price === null ? null : serialize($price));

        // A parent join needed by a filter must not enable inheritance for a partial read.
        $context->setConsiderInheritance(false);
        $criteria->addFilter(new EqualsFilter('parent.productNumber', $product['productNumber']));
        $criteria->addFields(['id', 'cheapestPrice']);
        $loaded = static::getContainer()->get(EntityReaderInterface::class)->read(
            static::getContainer()->get(SalesChannelProductDefinition::class),
            $criteria,
            $context,
        )->first();
        static::assertNotNull($loaded);
        $price = $loaded->get('cheapestPrice');
        static::assertSame($this->serializePrice($childLegacy ?? $childBlob), $price === null ? null : serialize($price));
    }

    public function testPreservesSerializedBytesWhenTextResultsAreConverted(): void
    {
        if (Feature::has('v6.9.0.0')) {
            Feature::skipTestIfActive('v6.9.0.0', $this);
        }

        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        static::getContainer()->get('product.repository')->create([(new ProductBuilder($ids, 'product'))->price(100)->build()], $context);
        $payload = $this->serializePrice('Größe 🐘');
        $connection = static::getContainer()->get(Connection::class);
        $connection->update('product', ['cheapest_price' => $payload, 'cheapest_price_blob' => null], ['id' => $ids->getBytes('product')]);
        $charset = $connection->fetchOne('SELECT @@character_set_results');
        $criteria = (new Criteria([$ids->get('product')]))->addFields(['id', 'cheapestPrice']);

        try {
            $connection->executeStatement('SET character_set_results = latin1');
            $loaded = static::getContainer()->get(EntityReaderInterface::class)->read(
                static::getContainer()->get(SalesChannelProductDefinition::class),
                $criteria,
                $context,
            )->first();

            static::assertNotNull($loaded);
            static::assertSame($payload, serialize($loaded->get('cheapestPrice')));
        } finally {
            $connection->executeStatement('SET character_set_results = ?', [$charset]);
        }
    }

    public function testPrefersLegacyUntilTheBlobOnlyCutover(): void
    {
        $blobOnly = Feature::has('v6.9.0.0') && Feature::isActive('v6.9.0.0');
        $ids = new IdsCollection();
        $context = Context::createDefaultContext();
        static::getContainer()->get('product.repository')->create([(new ProductBuilder($ids, 'product'))->price(100)->build()], $context);
        $values = ['cheapest_price_blob' => $this->serializePrice('blob')];
        if (!$blobOnly) {
            $values['cheapest_price'] = $this->serializePrice('legacy');
        }
        static::getContainer()->get(Connection::class)->update('product', $values, ['id' => $ids->getBytes('product')]);
        $criteria = (new Criteria([$ids->get('product')]))->addFields(['id', 'cheapestPrice']);

        $loaded = static::getContainer()->get(EntityReaderInterface::class)->read(
            static::getContainer()->get(SalesChannelProductDefinition::class),
            $criteria,
            $context,
        )->first();

        static::assertNotNull($loaded);
        static::assertSame($this->serializePrice($blobOnly ? 'blob' : 'legacy'), serialize($loaded->get('cheapestPrice')));
    }

    private function serializePrice(?string $marker): ?string
    {
        return $marker === null ? null : serialize(new CheapestPriceContainer(['marker' => $marker]));
    }
}
