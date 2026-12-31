<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Elasticsearch\Product;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\ProductStream\Service\ProductStreamBuilder;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\System\DeliveryTime\DeliveryTimeEntity;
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
class ProductStreamDeliveryTimeTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use ElasticsearchTestTestBehaviour;
    use KernelTestBehaviour;

    private const PRODUCTS = ['fast', 'slow', 'unset', 'parent.inherited', 'parent.own'];

    private IdsCollection $ids;

    private Context $context;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->context = Context::createDefaultContext();

        $this->clearElasticsearch();

        static::getContainer()->get('delivery_time.repository')->create([
            ['id' => $this->ids->get('one-day'), 'name' => 'One day', 'min' => 1, 'max' => 1, 'unit' => DeliveryTimeEntity::DELIVERY_TIME_DAY],
            ['id' => $this->ids->get('one-week'), 'name' => 'One week', 'min' => 1, 'max' => 1, 'unit' => DeliveryTimeEntity::DELIVERY_TIME_WEEK],
        ], $this->context);

        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($this->ids, 'fast'))->price(10)->visibility()->add('deliveryTimeId', $this->ids->get('one-day'))->build(),
            (new ProductBuilder($this->ids, 'slow'))->price(10)->visibility()->add('deliveryTimeId', $this->ids->get('one-week'))->build(),
            (new ProductBuilder($this->ids, 'unset'))->price(10)->visibility()->build(),
            (new ProductBuilder($this->ids, 'parent'))
                ->price(10)
                ->visibility()
                ->add('deliveryTimeId', $this->ids->get('one-day'))
                ->variant((new ProductBuilder($this->ids, 'parent.inherited'))->build())
                ->variant((new ProductBuilder($this->ids, 'parent.own'))->add('deliveryTimeId', $this->ids->get('one-week'))->build())
                ->build(),
        ], $this->context);

        static::getContainer()->get(ElasticsearchIndexingCommand::class)->run(new ArrayInput(['--no-queue' => true]), new NullOutput());
        $this->refreshIndex();
    }

    protected function tearDown(): void
    {
        $this->clearElasticsearch();
    }

    public function testEqualsFindsVariantsThatInheritTheDeliveryTime(): void
    {
        $stream = $this->createStream(['type' => 'equals', 'field' => 'deliveryTime.id', 'value' => $this->ids->get('one-day')]);

        static::assertSame(['fast', 'parent.inherited'], $this->searchDatabase($this->createStreamCriteria($stream)));
        static::assertSame(['fast', 'parent.inherited'], $this->searchElasticsearch($this->createStreamCriteria($stream)));
    }

    public function testNotEqualsLeavesOutVariantsThatInheritTheDeliveryTime(): void
    {
        $stream = $this->createStream(['type' => 'not', 'operator' => 'AND', 'queries' => [
            ['type' => 'equals', 'field' => 'deliveryTime.id', 'value' => $this->ids->get('one-day')],
        ]]);

        static::assertSame(['slow', 'unset', 'parent.own'], $this->searchDatabase($this->createStreamCriteria($stream)));
        static::assertSame(['slow', 'unset', 'parent.own'], $this->searchElasticsearch($this->createStreamCriteria($stream)));
    }

    public function testVariantsInheritTheDeliveryTimeName(): void
    {
        $filter = new EqualsFilter('deliveryTime.name', 'One day');

        static::assertSame(['fast', 'parent.inherited'], $this->searchDatabase((new Criteria())->addFilter($filter)));
        static::assertSame(['fast', 'parent.inherited'], $this->searchElasticsearch((new Criteria())->addFilter($filter)));
    }

    protected function getDiContainer(): ContainerInterface
    {
        return static::getContainer();
    }

    protected function runWorker(): void
    {
    }

    /**
     * @param array<string, mixed> $filter
     */
    private function createStream(array $filter): string
    {
        static::getContainer()->get('product_stream.repository')->create([[
            'id' => $this->ids->get('stream'),
            'name' => 'delivery time',
            'filters' => [$filter],
        ]], $this->context);

        return $this->ids->get('stream');
    }

    private function createStreamCriteria(string $streamId): Criteria
    {
        $criteria = new Criteria();
        static::getContainer()->get(ProductStreamBuilder::class)->enrichCriteria($criteria, $streamId, $this->context);

        return $criteria;
    }

    /**
     * @return list<string>
     */
    private function searchDatabase(Criteria $criteria): array
    {
        $criteria->addFilter(new EqualsAnyFilter('id', $this->ids->getList(self::PRODUCTS)));

        $context = Context::createDefaultContext();
        $context->setConsiderInheritance(true);

        return $this->mapToProductKeys(static::getContainer()->get('product.repository')->searchIds($criteria, $context));
    }

    /**
     * @return list<string>
     */
    private function searchElasticsearch(Criteria $criteria): array
    {
        $criteria->addFilter(new EqualsAnyFilter('id', $this->ids->getList(self::PRODUCTS)));
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        return $this->mapToProductKeys(
            $this->createEntitySearcher()->search(static::getContainer()->get(ProductDefinition::class), $criteria, $this->context)
        );
    }

    /**
     * @return list<string>
     */
    private function mapToProductKeys(IdSearchResult $result): array
    {
        return array_values(array_filter(self::PRODUCTS, fn (string $key): bool => $result->has($this->ids->get($key))));
    }
}
