<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework\DataAbstractionLayer;

use OpenSearch\Client;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntityAggregatorInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\ElasticsearchException;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\AbstractElasticsearchAggregationHydrator;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchEntityAggregator;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntityAggregatorSearchedEvent;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntityAggregatorSearchEvent;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ElasticsearchEntityAggregator::class)]
class ElasticsearchEntityAggregatorTest extends TestCase
{
    #[DataProvider('exceptionHandlingCases')]
    public function testSearchFailureRespectsExceptionHandling(bool $throwException): void
    {
        $criteria = (new Criteria())->setTerm('shoe');
        $criteria->addAggregation(new TermsAggregation('manufacturer', 'manufacturerId'));
        $definition = new ProductDefinition();
        $context = Context::createDefaultContext(new SalesChannelApiSource('sales-channel'));
        $error = new \RuntimeException('OpenSearch unavailable');
        $client = static::createStub(Client::class);
        $client->method('search')->willThrowException($error);
        $helper = $this->createMock(ElasticsearchHelper::class);
        $helper->method('allowSearch')->willReturn(true);
        $handler = $helper->expects($this->once())->method('logAndThrowException')->with($error);
        if ($throwException) {
            $handler->willThrowException($error);
        } else {
            $handler->willReturn(false);
        }
        $sql = $this->createMock(EntityAggregatorInterface::class);
        $result = new AggregationResultCollection();
        $sql->expects($throwException ? $this->never() : $this->once())->method('aggregate')
            ->with($definition, $criteria, $context)->willReturn($result);
        $aggregator = new ElasticsearchEntityAggregator(
            $helper,
            $client,
            $sql,
            static::createStub(AbstractElasticsearchAggregationHydrator::class),
            new EventDispatcher(),
            '5s',
            'dfs_query_then_fetch',
        );

        if ($throwException) {
            static::expectExceptionObject($error);
        }

        static::assertSame($result, $aggregator->aggregate($definition, $criteria, $context));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function exceptionHandlingCases(): iterable
    {
        yield 'suppressed errors fall back to SQL facets' => [false];
        yield 'propagated errors prevent SQL facets' => [true];
    }

    public function testNoAggregations(): void
    {
        $criteria = new Criteria();

        $client = $this->createMock(Client::class);
        // client should not be used if limit is 0
        $client->expects($this->never())
            ->method('search');

        $helper = static::createStub(ElasticsearchHelper::class);
        $helper
            ->method('allowSearch')
            ->willReturn(true);
        $helper
            ->method('addTerm')
            ->willThrowException(ElasticsearchException::emptyQuery());

        $searcher = new ElasticsearchEntityAggregator(
            $helper,
            $client,
            static::createStub(EntityAggregatorInterface::class),
            static::createStub(AbstractElasticsearchAggregationHydrator::class),
            new EventDispatcher(),
            '10s',
            'dfs_query_then_fetch'
        );

        $context = Context::createDefaultContext();

        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $result = $searcher->aggregate(
            new ProductDefinition(),
            $criteria,
            $context
        );

        static::assertCount(0, $result->getElements());
    }

    public function testEmptyQueryExceptionIsCatched(): void
    {
        $criteria = new Criteria();

        $client = $this->createMock(Client::class);
        // client should not be used if limit is 0
        $client->expects($this->never())
            ->method('search');

        $helper = static::createStub(ElasticsearchHelper::class);
        $helper
            ->method('allowSearch')
            ->willReturn(true);
        $helper
            ->method('addTerm')
            ->willThrowException(ElasticsearchException::emptyQuery());

        $searcher = new ElasticsearchEntityAggregator(
            $helper,
            $client,
            static::createStub(EntityAggregatorInterface::class),
            static::createStub(AbstractElasticsearchAggregationHydrator::class),
            new EventDispatcher(),
            '10s',
            'dfs_query_then_fetch'
        );

        $context = Context::createDefaultContext();

        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $result = $searcher->aggregate(
            new ProductDefinition(),
            $criteria,
            $context
        );

        static::assertCount(0, $result->getElements());
    }

    public function testAggregateWithTimeout(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);
        $criteria->addAggregation(new TermsAggregation('test', 'test'));

        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('search')->with([
                'index' => '',
                'body' => [
                    'timeout' => '10s',
                    'size' => 0,
                    'track_total_hits' => false,
                ],
                'search_type' => 'dfs_query_then_fetch',
            ])->willReturn([]);

        $helper = static::createStub(ElasticsearchHelper::class);
        $helper
            ->method('allowSearch')
            ->willReturn(true);

        $searcher = new ElasticsearchEntityAggregator(
            $helper,
            $client,
            static::createStub(EntityAggregatorInterface::class),
            static::createStub(AbstractElasticsearchAggregationHydrator::class),
            new EventDispatcher(),
            '10s',
            'dfs_query_then_fetch'
        );

        $context = Context::createDefaultContext();

        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        $searcher->aggregate(
            new ProductDefinition(),
            $criteria,
            $context
        );
    }

    public function testDispatchEvents(): void
    {
        $criteria = new Criteria();
        $criteria->setLimit(10);
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        $criteria->addAggregation(new TermsAggregation('test', 'test'));

        $context = Context::createDefaultContext();

        $client = $this->createMock(Client::class);

        $client->expects($this->once())
            ->method('search')->with([
                'index' => '',
                'body' => [
                    'timeout' => '10s',
                    'size' => 0,
                    'track_total_hits' => false,
                ],
                'search_type' => 'dfs_query_then_fetch',
            ])->willReturn([
                'hits' => [
                    'hits' => [],
                ],
            ]);

        $helper = static::createStub(ElasticsearchHelper::class);
        $helper
            ->method('allowSearch')
            ->willReturn(true);

        $dispatcher = new EventDispatcher();
        $searchEventDispatched = false;
        $searchedEventDispatched = false;

        $dispatcher->addListener(ElasticsearchEntityAggregatorSearchEvent::class, static function (ElasticsearchEntityAggregatorSearchEvent $event) use (&$searchEventDispatched): void {
            $searchEventDispatched = true;
        });

        $dispatcher->addListener(ElasticsearchEntityAggregatorSearchedEvent::class, static function (ElasticsearchEntityAggregatorSearchedEvent $event) use (&$searchedEventDispatched): void {
            $searchedEventDispatched = true;
        });

        $aggregator = new ElasticsearchEntityAggregator(
            $helper,
            $client,
            static::createStub(EntityAggregatorInterface::class),
            static::createStub(AbstractElasticsearchAggregationHydrator::class),
            $dispatcher,
            '10s',
            'dfs_query_then_fetch'
        );

        $aggregator->aggregate(
            new ProductDefinition(),
            $criteria,
            $context
        );

        static::assertTrue($searchEventDispatched);
        static::assertTrue($searchedEventDispatched);
    }
}
