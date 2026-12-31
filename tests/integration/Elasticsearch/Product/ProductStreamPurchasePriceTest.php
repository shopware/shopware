<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Elasticsearch\Product;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Content\ProductStream\Service\ProductStreamBuilder;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Elasticsearch\Framework\Command\ElasticsearchIndexingCommand;
use Shopware\Elasticsearch\Test\ElasticsearchTestTestBehaviour;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * @internal
 */
#[Package('inventory')]
class ProductStreamPurchasePriceTest extends TestCase
{
    use ElasticsearchTestTestBehaviour;
    use KernelTestBehaviour;

    private const PRODUCTS = ['cheap', 'medium', 'expensive', 'foreign', 'unset', 'parent.inherited', 'parent.own'];

    private const FOREIGN_CURRENCY = 'c0d2554b0ce847cd82f3ac9bd1c0dfca';

    private IdsCollection $ids;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();

        $this->clearElasticsearch();

        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'cheap'))->price(100)->purchasePrice(2)->visibility()->build(),
            (new ProductBuilder($this->ids, 'medium'))->price(100)->purchasePrice(10)->visibility()->build(),
            (new ProductBuilder($this->ids, 'expensive'))->price(100)->purchasePrice(20)->visibility()->build(),
            (new ProductBuilder($this->ids, 'foreign'))->price(100)->visibility()->add('purchasePrices', [
                ['currencyId' => Defaults::CURRENCY, 'gross' => 100, 'net' => 90, 'linked' => false],
                ['currencyId' => self::FOREIGN_CURRENCY, 'gross' => 10, 'net' => 9, 'linked' => false],
            ])->build(),
            (new ProductBuilder($this->ids, 'unset'))->price(100)->visibility()->build(),
            (new ProductBuilder($this->ids, 'parent'))
                ->price(100)
                ->purchasePrice(10)
                ->visibility()
                ->variant((new ProductBuilder($this->ids, 'parent.inherited'))->build())
                ->variant((new ProductBuilder($this->ids, 'parent.own'))->purchasePrice(20)->build())
                ->build(),
        ], Context::createDefaultContext());

        static::getContainer()->get(ElasticsearchIndexingCommand::class)->run(new ArrayInput(['--no-queue' => true]), new NullOutput());
        $this->refreshIndex();
    }

    protected function tearDown(): void
    {
        $context = Context::createDefaultContext();

        static::getContainer()->get('product_stream.repository')->delete([['id' => $this->ids->get('stream')]], $context);
        static::getContainer()->get('product.repository')->delete(array_map(
            fn (string $key): array => ['id' => $this->ids->get($key)],
            ['cheap', 'medium', 'expensive', 'foreign', 'unset', 'parent']
        ), $context);

        $this->clearElasticsearch();
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('filterProvider')]
    public function testFilterFindsTheProductsOfTheDatabaseSearch(Filter $filter, string $currencyId, float $factor, string $taxState, array $expected): void
    {
        $context = new Context(new SystemSource(), [], $currencyId, [Defaults::LANGUAGE_SYSTEM], Defaults::LIVE_VERSION, $factor, true, $taxState);

        $criteria = (new Criteria())->addFilter($filter);
        static::assertSame($expected, $this->search($criteria, $context));

        $criteria = (new Criteria())->addFilter($filter);
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        static::assertSame($expected, $this->search($criteria, $context));
    }

    /**
     * @return iterable<string, array{Filter, string, float, string, list<string>}>
     */
    public static function filterProvider(): iterable
    {
        yield 'gross prices, own and inherited' => [
            new RangeFilter('purchasePrices', [RangeFilter::GTE => 5, RangeFilter::LTE => 15]),
            Defaults::CURRENCY, 1, CartPrice::TAX_STATE_GROSS, ['medium', 'parent.inherited'],
        ];
        yield 'net prices are rounded before they are compared' => [
            new EqualsFilter('purchasePrices', 8.7),
            Defaults::CURRENCY, 1, CartPrice::TAX_STATE_NET, ['medium', 'parent.inherited'],
        ];
        yield 'prices are converted unless the product has one in that currency' => [
            new RangeFilter('purchasePrices', [RangeFilter::GTE => 5, RangeFilter::LTE => 15]),
            self::FOREIGN_CURRENCY, 5, CartPrice::TAX_STATE_GROSS, ['cheap', 'foreign'],
        ];
        yield 'a missing price does not count as zero' => [
            new RangeFilter('purchasePrices', [RangeFilter::GTE => 0, RangeFilter::LTE => 2]),
            Defaults::CURRENCY, 1, CartPrice::TAX_STATE_GROSS, ['cheap'],
        ];
        yield 'no price in any currency' => [
            new EqualsFilter('purchasePrices', null),
            self::FOREIGN_CURRENCY, 5, CartPrice::TAX_STATE_GROSS, ['unset'],
        ];
    }

    public function testDynamicProductGroupFindsTheProductsOfTheDatabaseSearch(): void
    {
        $context = Context::createDefaultContext();
        $context->setConsiderInheritance(true);

        static::getContainer()->get('product_stream.repository')->create([[
            'id' => $this->ids->get('stream'),
            'name' => 'purchase price',
            'filters' => [['type' => 'not', 'operator' => 'AND', 'queries' => [
                ['type' => 'equals', 'field' => 'purchasePrices', 'value' => '20'],
            ]]],
        ]], $context);

        $criteria = new Criteria();
        static::getContainer()->get(ProductStreamBuilder::class)->enrichCriteria($criteria, $this->ids->get('stream'), $context);
        $expected = $this->search($criteria, $context);
        static::assertNotContains('expensive', $expected);

        $criteria = new Criteria();
        static::getContainer()->get(ProductStreamBuilder::class)->enrichCriteria($criteria, $this->ids->get('stream'), $context);
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        static::assertSame($expected, $this->search($criteria, $context));
    }

    protected function getDiContainer(): ContainerInterface
    {
        return static::getContainer();
    }

    protected function runWorker(): void
    {
    }

    /**
     * @return list<string>
     */
    private function search(Criteria $criteria, Context $context): array
    {
        $criteria->addFilter(new EqualsAnyFilter('id', $this->ids->getList(self::PRODUCTS)));

        $found = static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds();

        return array_values(array_filter(self::PRODUCTS, fn (string $key): bool => \in_array($this->ids->get($key), $found, true)));
    }
}
