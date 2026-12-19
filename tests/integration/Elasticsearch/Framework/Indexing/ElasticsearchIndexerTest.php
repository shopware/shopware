<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Elasticsearch\Framework\Indexing;

use Doctrine\DBAL\Connection;
use OpenSearch\Client;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\BasicTestDataBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\Framework\Adapter\Storage\ArrayKeyValueStorage;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Shopware\Elasticsearch\Framework\Indexing\ElasticsearchIndexer;
use Shopware\Elasticsearch\Product\DisplayGroupKeySwitch;
use Shopware\Elasticsearch\Test\ElasticsearchTestTestBehaviour;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * @internal
 */
#[Package('framework')]
class ElasticsearchIndexerTest extends TestCase
{
    use BasicTestDataBehaviour;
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

    public function testIncrementalWriteToLegacyIndexPreservesLongMappingWithoutSwitchingReads(): void
    {
        Feature::skipTestIfActive('v6.8.0.0', $this);

        $client = static::getContainer()->get(Client::class);
        $alias = static::getContainer()->get(ElasticsearchHelper::class)->getIndexName(static::getContainer()->get(ProductDefinition::class));
        $index = $alias . '_legacy';
        $client->indices()->create([
            'index' => $index,
            'body' => [
                'aliases' => [$alias => new \stdClass()],
                'mappings' => ['dynamic_templates' => [
                    ['long_to_double' => ['match_mapping_type' => 'long', 'mapping' => ['type' => 'double']]],
                ]],
            ],
        ]);
        $switch = new DisplayGroupKeySwitch(new ArrayKeyValueStorage(), $client, \substr($alias, 0, -\strlen('_product')));
        $switch->prepareWrite($alias);
        $client->index(['index' => $alias, 'body' => ['displayGroupKey' => \PHP_INT_MAX]]);

        $mapping = $client->indices()->getMapping(['index' => $alias]);
        static::assertSame('long', $mapping[$index]['mappings']['properties']['displayGroupKey']['type']);
        static::assertFalse($switch->isActive());
    }

    public function testFirstIndexDoesNotCreateTask(): void
    {
        $c = static::getContainer()->get(Connection::class);
        $beforeResult = $c->fetchAllAssociative('SELECT * FROM elasticsearch_index_task');
        static::assertSame([], $beforeResult);

        $indexer = static::getContainer()->get(ElasticsearchIndexer::class);
        static::assertNotNull($indexer);
        $indexer->iterate(null);

        $afterResult = $c->fetchAllAssociative('SELECT * FROM elasticsearch_index_task');
        static::assertSame([], $afterResult);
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

    protected function getDiContainer(): ContainerInterface
    {
        return static::getContainer();
    }

    protected function runWorker(): void
    {
    }
}
