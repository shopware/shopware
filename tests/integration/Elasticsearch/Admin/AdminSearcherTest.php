<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Elasticsearch\Admin;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Test\Product\ProductBuilder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\QueueTestBehaviour;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Elasticsearch\Admin\AdminElasticsearchHelper;
use Shopware\Elasticsearch\Admin\AdminSearcher;
use Shopware\Elasticsearch\Profiler\ClientProfiler;
use Shopware\Elasticsearch\Test\AdminElasticsearchTestBehaviour;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * @internal
 */
#[Package('inventory')]
class AdminSearcherTest extends TestCase
{
    use AdminApiTestBehaviour;
    use AdminElasticsearchTestBehaviour;
    use KernelTestBehaviour;
    use QueueTestBehaviour;

    /**
     * @var EntityRepository<ProductCollection>
     */
    private EntityRepository $productRepository;

    private AdminSearcher $searcher;

    protected function setUp(): void
    {
        $this->productRepository = static::getContainer()->get('product.repository');
        $this->searcher = static::getContainer()->get(AdminSearcher::class);

        static::getContainer()->get(Connection::class)->executeStatement('DELETE FROM product');

        $this->clearElasticsearch();
    }

    protected function tearDown(): void
    {
        static::getContainer()->get(Connection::class)->executeStatement('DELETE FROM product');

        $this->clearElasticsearch();
    }

    public function testNonNumericSearchStillWorks(): void
    {
        $ids = new IdsCollection();
        $productLaptopId = $ids->get('TEST-LAPTOP');

        $products = [
            (new ProductBuilder($ids, 'TEST-LAPTOP', 10))
                ->name('Laptop Computer')
                ->price(100)
                ->build(),
        ];

        $this->productRepository->create($products, Context::createDefaultContext());

        $this->indexElasticSearch(['--only' => ['product']]);
        $this->refreshIndex();

        $results = $this->searcher->search('laptop', ['product'], Context::createDefaultContext());

        static::assertNotCount(0, $results);
        static::assertArrayHasKey('product', $results);
        static::assertGreaterThan(0, $results['product']['total']);

        static::assertInstanceOf(ProductCollection::class, $results['product']['data']);
        $foundProductIds = $results['product']['data']->getIds();
        static::assertContains($productLaptopId, $foundProductIds, 'Laptop should be found when searching for "laptop"');

        $prefixResults = $this->searcher->search('LAPTO', ['product'], Context::createDefaultContext());

        static::assertNotCount(0, $prefixResults, 'Case-insensitive product-name prefix search should find "Laptop Computer".');
        static::assertArrayHasKey('product', $prefixResults);
        static::assertInstanceOf(ProductCollection::class, $prefixResults['product']['data']);
        static::assertContains($productLaptopId, $prefixResults['product']['data']->getIds(), 'Laptop should be found when searching for the uppercase prefix "LAPTO"');
    }

    public function testNumericSearchFindsSubstringMatches(): void
    {
        $ids = new IdsCollection();
        $productX3800Id = $ids->get('TEST-X3800');
        $productABC3800XYZId = $ids->get('TEST-ABC3800XYZ');
        $product3800Id = $ids->get('TEST-3800');

        $products = [
            (new ProductBuilder($ids, 'TEST-X3800', 10))
                ->name('Product X38000')
                ->price(100)
                ->build(),
            (new ProductBuilder($ids, 'TEST-ABC3800XYZ', 10))
                ->name('Product ABC38000XYZ')
                ->price(100)
                ->build(),
            (new ProductBuilder($ids, 'TEST-3800', 10))
                ->name('Product 38000')
                ->price(100)
                ->build(),
        ];

        $this->productRepository->create($products, Context::createDefaultContext());

        $this->indexElasticSearch(['--only' => ['product']]);
        $this->refreshIndex();

        $results = $this->searcher->search('38000', ['product'], Context::createDefaultContext());

        static::assertNotCount(0, $results);
        static::assertArrayHasKey('product', $results);
        static::assertGreaterThanOrEqual(3, $results['product']['total'], 'Should find at least 3 products containing "3800"');

        static::assertInstanceOf(ProductCollection::class, $results['product']['data']);
        $foundProductIds = $results['product']['data']->getIds();

        static::assertContains($productX3800Id, $foundProductIds, 'Product X3800 should be found');
        static::assertContains($productABC3800XYZId, $foundProductIds, 'Product ABC3800XYZ should be found');
        static::assertContains($product3800Id, $foundProductIds, 'Product 3800 should be found');
    }

    public function testNumericSearchDoesNotMatchSimilarNumbers(): void
    {
        $ids = new IdsCollection();
        $product3800Id = $ids->get('TEST-3800');
        $product3000Id = $ids->get('TEST-3000');
        $product3801Id = $ids->get('TEST-3801');

        $products = [
            (new ProductBuilder($ids, 'TEST-3800', 10))
                ->name('Product 3800')
                ->price(100)
                ->build(),
            (new ProductBuilder($ids, 'TEST-3000', 10))
                ->name('Product 3000')
                ->price(100)
                ->build(),
            (new ProductBuilder($ids, 'TEST-3801', 10))
                ->name('Product 3801')
                ->price(100)
                ->build(),
        ];

        $this->productRepository->create($products, Context::createDefaultContext());

        $this->indexElasticSearch(['--only' => ['product']]);
        $this->refreshIndex();

        $results = $this->searcher->search('3800', ['product'], Context::createDefaultContext());

        static::assertNotCount(0, $results);
        static::assertArrayHasKey('product', $results);

        static::assertInstanceOf(ProductCollection::class, $results['product']['data']);
        $foundProductIds = $results['product']['data']->getIds();

        static::assertContains($product3800Id, $foundProductIds, 'Product 3800 should be found');

        static::assertNotContains($product3000Id, $foundProductIds, 'Product 3000 should NOT be found (no fuzziness)');

        static::assertNotContains($product3801Id, $foundProductIds, 'Product 3801 should NOT be found (different number)');
    }

    public function testShortNumericPrefixFindsProductName(): void
    {
        $ids = new IdsCollection();
        $productId = $ids->get('RUNNING-CLUB');
        $eanOwnerId = $ids->get('EAN-OWNER');

        $eanOwner = (new ProductBuilder($ids, 'EAN-OWNER', 10))
            ->name('Genuine Item')
            ->price(100)
            ->build();
        $eanOwner['ean'] = '4572324423421';

        $products = [
            (new ProductBuilder($ids, 'RUNNING-CLUB', 10))
                ->name('running club 4572324423420')
                ->price(100)
                ->build(),
            $eanOwner,
            (new ProductBuilder($ids, 'OTHER', 10))
                ->name('Wireless Headphones')
                ->price(100)
                ->build(),
        ];

        $this->productRepository->create($products, Context::createDefaultContext());

        $this->indexElasticSearch(['--only' => ['product']]);
        $this->refreshIndex();

        $profiler = $this->startRecordingAdminSearchRequests();

        $results = $this->searcher->search('457', ['product'], Context::createDefaultContext());

        // Control arm: the relevance order OpenSearch itself returned for the query the searcher sent.
        $hits = $this->recordedProductHits($profiler);

        static::assertNotCount(0, $hits, 'Raw OpenSearch search must return hits for a short numeric prefix in the product name.');
        static::assertSame(
            $productId,
            $hits[0]['id'],
            \sprintf(
                'Expected the product with "457" in its name to rank before the product with only an EAN prefix match. Raw hit order: %s',
                json_encode(array_column($hits, 'id'), \JSON_THROW_ON_ERROR)
            )
        );

        static::assertNotCount(0, $results, 'Search must return hits for a short numeric prefix in the product name.');
        static::assertArrayHasKey('product', $results);
        static::assertInstanceOf(ProductCollection::class, $results['product']['data']);

        $foundProductIds = array_values($results['product']['data']->getIds());
        static::assertSame(
            $productId,
            $foundProductIds[0] ?? null,
            \sprintf('Product name prefix match should rank before EAN prefix match. Hit order: %s', json_encode($foundProductIds, \JSON_THROW_ON_ERROR))
        );
        static::assertContains(
            $eanOwnerId,
            $foundProductIds,
            'Product with EAN prefix "457" should still be found, but not ranked before the name match.'
        );
    }

    /**
     * Regression guard for #15828: a full GTIN-13 EAN search must rank the
     * owning product first, even with an adversarial decoy whose name shares
     * trigrams with the EAN. The "Cable 4572324423420" decoy reproduces the
     * original failure shape.
     */
    public function testExactEanSearchRanksOwnerAboveTrigramOverlap(): void
    {
        $ids = new IdsCollection();
        $ean = '4572324423421';
        $ownerId = $ids->get('OWNER');

        $owner = (new ProductBuilder($ids, 'OWNER', 10))
            ->name('Genuine Item')
            ->price(100)
            ->build();
        $owner['ean'] = $ean;

        $products = [
            $owner,
            // Adversarial: name contains a digit string sharing nearly every
            // trigram with the searched EAN. The fix must isolate the owner
            // from this overlap.
            (new ProductBuilder($ids, 'DECOY-CABLE', 10))
                ->name('Cable 4572324423420')
                ->price(100)
                ->build(),
            (new ProductBuilder($ids, 'DECOY-1', 10))
                ->name('Wireless Headphones')
                ->price(100)
                ->build(),
            (new ProductBuilder($ids, 'DECOY-2', 10))
                ->name('Garden Hose 25ft')
                ->price(100)
                ->build(),
            (new ProductBuilder($ids, 'DECOY-3', 10))
                ->name('Office Chair Ergonomic')
                ->price(100)
                ->build(),
        ];

        $this->productRepository->create($products, Context::createDefaultContext());

        $this->indexElasticSearch(['--only' => ['product']]);
        $this->refreshIndex();

        $profiler = $this->startRecordingAdminSearchRequests();

        $results = $this->searcher->search($ean, ['product'], Context::createDefaultContext());

        // Control arm: the relevance order OpenSearch itself returned for the query the searcher sent.
        $hits = $this->recordedProductHits($profiler);

        static::assertNotCount(0, $hits, 'Raw OpenSearch search must return hits for the exact EAN.');
        $topHit = $hits[0];
        static::assertSame(
            $ownerId,
            $topHit['id'],
            \sprintf(
                'Expected the EAN-owning product to have the highest raw OpenSearch score, got "%s". Raw hit order: %s',
                $topHit['id'],
                json_encode(array_column($hits, 'id'), \JSON_THROW_ON_ERROR)
            )
        );

        static::assertNotCount(0, $results, 'Search must return hits for the exact EAN.');
        static::assertArrayHasKey('product', $results);
        static::assertInstanceOf(ProductCollection::class, $results['product']['data']);

        $foundProductIds = array_values($results['product']['data']->getIds());
        static::assertSame(
            $ownerId,
            $foundProductIds[0] ?? null,
            \sprintf(
                'Expected the EAN-owning product to rank first, got "%s". Hit order: %s',
                $foundProductIds[0] ?? 'null',
                json_encode($foundProductIds, \JSON_THROW_ON_ERROR)
            )
        );
    }

    /**
     * Whole-word autocomplete: "shirt" must find "T-Shirt" via the
     * word-delimiter token split on the `completion` main field, even though
     * the 5-char query is longer than the ngram subfield's max_gram.
     */
    public function testWholeWordAutocompleteFindsHyphenatedNames(): void
    {
        $ids = new IdsCollection();
        $shirtId = $ids->get('SHIRT');

        $products = [
            (new ProductBuilder($ids, 'SHIRT', 10))
                ->name('T-Shirt')
                ->price(100)
                ->build(),
            (new ProductBuilder($ids, 'PANTS', 10))
                ->name('Pants')
                ->price(100)
                ->build(),
        ];

        $this->productRepository->create($products, Context::createDefaultContext());

        $this->indexElasticSearch(['--only' => ['product']]);
        $this->refreshIndex();

        $results = $this->searcher->search('shirt', ['product'], Context::createDefaultContext());

        static::assertNotCount(0, $results, '"shirt" should find products whose names contain the word — including hyphenated forms like "T-Shirt".');
        static::assertArrayHasKey('product', $results);
        static::assertInstanceOf(ProductCollection::class, $results['product']['data']);

        $foundIds = array_values($results['product']['data']->getIds());
        static::assertContains(
            $shirtId,
            $foundIds,
            \sprintf('"T-Shirt" must be found by the whole-word "shirt" query. Hit order: %s', json_encode($foundIds, \JSON_THROW_ON_ERROR))
        );
    }

    public function testCompletionMatchesMultiWordTermWithShortLetterDigitWord(): void
    {
        $ids = new IdsCollection();

        $this->productRepository->create([
            (new ProductBuilder($ids, 'LG-G6', 10))
                ->name('LG G6 83 Zoll OLED TV')
                ->price(100)
                ->build(),
            (new ProductBuilder($ids, 'OTHER', 10))
                ->name('Wireless Headphones')
                ->price(100)
                ->build(),
        ], Context::createDefaultContext());

        $this->indexElasticSearch(['--only' => ['product']]);
        $this->refreshIndex();

        $response = static::getContainer()->get('admin.openSearch.client')->search([
            'index' => static::getContainer()->get(AdminElasticsearchHelper::class)->getIndex('product-listing'),
            'body' => ['query' => ['match' => ['completion' => 'LG G6 83']]],
        ]);

        static::assertSame([$ids->get('LG-G6')], array_column($response['hits']['hits'], '_id'));
    }

    protected function getDiContainer(): ContainerInterface
    {
        return static::getContainer();
    }

    /**
     * Starts recording the requests the searcher sends, so a test can compare the relevance order
     * OpenSearch returned against the order the public search() hands back. In debug mode, which the
     * test suite runs in, the admin client is a ClientProfiler that captures every request with its
     * verbatim params and raw response, so nothing has to be rebuilt or reflected into.
     */
    private function startRecordingAdminSearchRequests(): ClientProfiler
    {
        $client = static::getContainer()->get('admin.openSearch.client');

        if (!$client instanceof ClientProfiler) {
            static::markTestSkipped('The admin OpenSearch client only records requests when kernel.debug is enabled.');
        }

        // drop the indexing and refresh traffic, so only the search under test remains
        $client->resetRequests();

        return $client;
    }

    /**
     * Reads the product hits out of the recorded msearch, in the order OpenSearch scored them.
     *
     * @return list<array{id: string, score: float}>
     */
    private function recordedProductHits(ClientProfiler $profiler): array
    {
        $requests = $profiler->getCalledRequests();
        static::assertCount(1, $requests, 'The searcher is expected to issue exactly one msearch per search().');

        $responses = $requests[0]['response']['responses'] ?? null;
        static::assertIsArray($responses, 'The recorded msearch response must contain a responses list.');
        static::assertNotCount(0, $responses, 'The recorded msearch response must contain at least one sub-response.');

        $hits = $responses[0]['hits']['hits'] ?? [];
        static::assertIsArray($hits);

        // `_id` is the field the searcher itself reads (see AdminSearcher::parseResponse()), so the
        // control arm and the production path agree on what identifies a hit.
        return array_values(array_map(static function (array $hit): array {
            static::assertIsString($hit['_id'] ?? null);

            return [
                'id' => $hit['_id'],
                'score' => (float) $hit['_score'],
            ];
        }, $hits));
    }
}
