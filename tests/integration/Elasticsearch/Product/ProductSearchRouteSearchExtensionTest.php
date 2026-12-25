<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Elasticsearch\Product;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\QueueTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Elasticsearch\Test\ElasticsearchTestTestBehaviour;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * @internal
 */
#[Package('inventory')]
class ProductSearchRouteSearchExtensionTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use ElasticsearchTestTestBehaviour;
    use KernelTestBehaviour;
    use QueueTestBehaviour;
    use SalesChannelApiTestBehaviour;

    public function testSearchExtensionContainsOnlyTheSearchMetadata(): void
    {
        $this->clearElasticsearch();

        $browser = $this->createSalesChannelBrowser();

        $ids = new IdsCollection();
        static::getContainer()->get('product.repository')->create([
            (new ProductBuilder($ids, 'product'))
                ->name('Searchable product')
                ->price(100)
                ->visibility($this->getSalesChannelApiSalesChannelId())
                ->build(),
        ], Context::createDefaultContext());

        $this->setSearchConfiguration(andLogic: true, enabledFields: ['name']);
        $this->indexElasticSearch();

        $browser->request('POST', '/store-api/search', ['search' => 'Searchable']);

        $content = $browser->getResponse()->getContent();
        static::assertIsString($content);
        $response = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(1, $response['total']);
        static::assertSame($ids->get('product'), $response['elements'][0]['id']);

        $search = $response['elements'][0]['extensions']['search'];
        static::assertEqualsCanonicalizing(
            ['_score', 'autoIncrement', 'extensions', 'id', 'translated'],
            array_keys($search)
        );
    }

    protected function getDiContainer(): ContainerInterface
    {
        return static::getContainer();
    }
}
