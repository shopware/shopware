<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Elasticsearch\Framework\Indexing;

use Doctrine\DBAL\Connection;
use OpenSearch\Client;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\BasicTestDataBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Shopware\Elasticsearch\Framework\Indexing\ElasticsearchIndexer;
use Shopware\Elasticsearch\Test\ElasticsearchTestTestBehaviour;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * @internal
 */
#[Package('framework')]
class ElasticsearchIndexerTest extends TestCase
{
    use BasicTestDataBehaviour;
    use DatabaseTransactionBehaviour;
    use ElasticsearchTestTestBehaviour;
    use KernelTestBehaviour;

    protected function setUp(): void
    {
        $this->clearElasticsearch();
    }

    protected function tearDown(): void
    {
        $this->clearElasticsearch();
    }

    public function testFirstIndexCreatesTaskForTheAliasedIndex(): void
    {
        $c = static::getContainer()->get(Connection::class);
        $client = static::getContainer()->get(Client::class);
        static::assertSame([], $c->fetchAllAssociative('SELECT * FROM elasticsearch_index_task'));

        $indexer = static::getContainer()->get(ElasticsearchIndexer::class);
        static::assertNotNull($indexer);
        $indexer->iterate(null);

        $task = $c->fetchAssociative('SELECT `index`, `alias`, `doc_count`, `total_count` FROM elasticsearch_index_task WHERE `entity` = :entity', ['entity' => 'product']);
        static::assertIsArray($task);
        static::assertSame($task['total_count'], $task['doc_count']);
        static::assertSame([$task['index']], array_keys($client->indices()->getAlias(['name' => $task['alias']])));
    }

    public function testCreateIndicesCreatesAliasWithoutIndexTask(): void
    {
        $c = static::getContainer()->get(Connection::class);
        $client = static::getContainer()->get(Client::class);
        $helper = static::getContainer()->get(ElasticsearchHelper::class);
        $definition = static::getContainer()->get(ProductDefinition::class);

        $alias = $helper->getIndexName($definition);
        static::assertFalse($client->indices()->existsAlias(['name' => $alias]));

        $indexer = static::getContainer()->get(ElasticsearchIndexer::class);
        static::assertNotNull($indexer);
        $indexer->createIndices();

        static::assertTrue($client->indices()->existsAlias(['name' => $alias]));
        static::assertSame([], $c->fetchAllAssociative('SELECT * FROM elasticsearch_index_task'));
    }

    public function testSecondIndexingCreatesTask(): void
    {
        $c = static::getContainer()->get(Connection::class);
        $before = $c->fetchAllAssociative('SELECT * FROM elasticsearch_index_task');
        static::assertCount(0, $before);

        $indexer = static::getContainer()->get(ElasticsearchIndexer::class);
        static::assertNotNull($indexer);

        $indexer->iterate(null);
        $indexer->iterate(null);

        $after = $c->fetchAllAssociative('SELECT * FROM elasticsearch_index_task');
        static::assertNotCount(0, $after);
    }

    public function testIterateWithEntitiesKeepsTasksOfOtherEntities(): void
    {
        $c = static::getContainer()->get(Connection::class);
        $indexer = static::getContainer()->get(ElasticsearchIndexer::class);
        static::assertNotNull($indexer);

        $indexer->iterate(null);
        $indexer->iterate(null);

        $otherTaskId = Uuid::randomBytes();
        $c->insert('elasticsearch_index_task', [
            'id' => $otherTaskId,
            '`entity`' => 'swag_other',
            '`index`' => 'swag_other_1',
            '`alias`' => 'swag_other',
            '`doc_count`' => 1,
        ]);

        $indexer->iterate(null, ['product']);

        static::assertSame(
            [['entity' => 'product'], ['entity' => 'swag_other']],
            $c->fetchAllAssociative('SELECT `entity` FROM elasticsearch_index_task ORDER BY `entity`')
        );
        static::assertSame('swag_other', $c->fetchOne('SELECT `entity` FROM elasticsearch_index_task WHERE id = :id', ['id' => $otherTaskId]));
    }

    public function testUpdateIdsCreatesTheIndicesWhenTheAliasIsMissing(): void
    {
        $ids = new IdsCollection();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'p1'))->price(100)->visibility()->build(),
        ], Context::createDefaultContext());

        $this->clearElasticsearch();

        $client = static::getContainer()->get(Client::class);
        $definition = static::getContainer()->get(ProductDefinition::class);
        $alias = static::getContainer()->get(ElasticsearchHelper::class)->getIndexName($definition);
        static::assertFalse($client->indices()->existsAlias(['name' => $alias]));

        static::getContainer()->get(ElasticsearchIndexer::class)->updateIds($definition, [$ids->get('p1')]);

        static::assertTrue($client->indices()->existsAlias(['name' => $alias]));
        $client->indices()->refresh(['index' => $alias]);
        static::assertTrue($client->exists(['index' => $alias, 'id' => $ids->get('p1')]));
    }

    protected function getDiContainer(): ContainerInterface
    {
        return static::getContainer();
    }

    protected function runWorker(): void
    {
    }
}
