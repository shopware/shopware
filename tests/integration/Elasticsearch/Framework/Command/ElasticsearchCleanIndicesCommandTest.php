<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Elasticsearch\Framework\Command;

use Doctrine\DBAL\Connection;
use OpenSearch\Client;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Elasticsearch\Framework\Command\ElasticsearchCleanIndicesCommand;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Shopware\Elasticsearch\Framework\Indexing\ElasticsearchIndexer;
use Shopware\Elasticsearch\Test\ElasticsearchTestTestBehaviour;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * @internal
 */
#[Package('framework')]
class ElasticsearchCleanIndicesCommandTest extends TestCase
{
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

    public function testKeepsLiveAndBuildingIndicesAndDeletesAbandonedOnes(): void
    {
        $indices = static::getContainer()->get(Client::class)->indices();
        $alias = static::getContainer()->get(ElasticsearchHelper::class)->getIndexName(
            static::getContainer()->get(ProductDefinition::class)
        );

        $live = $alias . '_1';
        $indices->create(['index' => $live]);
        $indices->putAlias(['index' => $live, 'name' => $alias]);

        $abandoned = $alias . '_2';
        $indices->create(['index' => $abandoned]);

        static::getContainer()->get(ElasticsearchIndexer::class)->iterate();

        $building = static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT `index` FROM elasticsearch_index_task WHERE `alias` = :alias',
            ['alias' => $alias]
        );
        static::assertIsString($building);
        static::assertTrue($indices->exists(['index' => $building]));
        static::assertSame([$live], array_keys($indices->getAlias(['name' => $alias])));

        $commandTester = new CommandTester(static::getContainer()->get(ElasticsearchCleanIndicesCommand::class));
        $commandTester->execute([]);

        $commandTester->assertCommandIsSuccessful();
        static::assertTrue($indices->exists(['index' => $live]));
        static::assertTrue($indices->exists(['index' => $building]));
        static::assertFalse($indices->exists(['index' => $abandoned]));
    }

    protected function getDiContainer(): ContainerInterface
    {
        return static::getContainer();
    }

    protected function runWorker(): void
    {
    }
}
