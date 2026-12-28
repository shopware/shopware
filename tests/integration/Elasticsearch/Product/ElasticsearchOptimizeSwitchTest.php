<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Elasticsearch\Product;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Elasticsearch\Framework\Indexing\CreateAliasTaskHandler;
use Shopware\Elasticsearch\Framework\Indexing\ElasticsearchIndexer;
use Shopware\Elasticsearch\Product\ElasticsearchOptimizeSwitch;
use Shopware\Elasticsearch\Test\ElasticsearchTestTestBehaviour;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * @internal
 *
 * @deprecated tag:v6.8.0 - Will be removed together with ElasticsearchOptimizeSwitch
 */
#[Package('inventory')]
class ElasticsearchOptimizeSwitchTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use ElasticsearchTestTestBehaviour;
    use KernelTestBehaviour;

    protected function setUp(): void
    {
        if (Feature::isActive('v6.8.0.0')) {
            static::markTestSkipped('ElasticsearchOptimizeSwitch is removed in v6.8.0');
        }

        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder(new IdsCollection(), 'optimize-switch-product'))->price(10)->visibility()->build(),
        ], Context::createDefaultContext());

        $this->clearElasticsearch();
        static::getContainer()->get(AbstractKeyValueStorage::class)->remove(ElasticsearchOptimizeSwitch::FLAG);
    }

    protected function tearDown(): void
    {
        $this->clearElasticsearch();
    }

    public function testFlagIsSetOnceTheFirstIndexingSwitchedTheProductAlias(): void
    {
        $storage = static::getContainer()->get(AbstractKeyValueStorage::class);

        $this->handleAllIndexingMessages();

        static::assertFalse($storage->has(ElasticsearchOptimizeSwitch::FLAG));

        static::getContainer()->get(CreateAliasTaskHandler::class)->run();

        static::assertTrue($storage->has(ElasticsearchOptimizeSwitch::FLAG));
    }

    public function testFlagIsSetOnlyOnceTheProductAliasSwitchedToTheNewIndex(): void
    {
        $storage = static::getContainer()->get(AbstractKeyValueStorage::class);
        static::getContainer()->get(ElasticsearchIndexer::class)->createIndices();

        $this->handleAllIndexingMessages();

        static::assertFalse($storage->has(ElasticsearchOptimizeSwitch::FLAG));

        static::getContainer()->get(CreateAliasTaskHandler::class)->run();

        static::assertTrue($storage->has(ElasticsearchOptimizeSwitch::FLAG));
    }

    protected function getDiContainer(): ContainerInterface
    {
        return static::getContainer();
    }

    protected function runWorker(): void
    {
    }

    private function handleAllIndexingMessages(): void
    {
        $indexer = static::getContainer()->get(ElasticsearchIndexer::class);

        foreach ($indexer->iterateMessages() as $message) {
            $indexer($message);
        }
    }
}
