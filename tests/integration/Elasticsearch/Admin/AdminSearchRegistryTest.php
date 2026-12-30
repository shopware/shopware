<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Elasticsearch\Admin;

use Doctrine\DBAL\Connection;
use OpenSearch\Client;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IteratorFactory;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\QueueTestBehaviour;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Integration\Traits\OrderFixture;
use Shopware\Elasticsearch\Admin\AdminElasticsearchHelper;
use Shopware\Elasticsearch\Admin\AdminIndexingBehavior;
use Shopware\Elasticsearch\Admin\AdminSearchRegistry;
use Shopware\Elasticsearch\Admin\Indexer\OrderAdminSearchIndexer;
use Shopware\Elasticsearch\Admin\Indexer\PromotionAdminSearchIndexer;
use Shopware\Elasticsearch\Framework\ElasticsearchFieldBuilder;
use Shopware\Elasticsearch\Test\AdminElasticsearchTestBehaviour;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @internal
 */
#[Package('inventory')]
class AdminSearchRegistryTest extends TestCase
{
    use AdminApiTestBehaviour;
    use AdminElasticsearchTestBehaviour;
    use KernelTestBehaviour;
    use OrderFixture;
    use QueueTestBehaviour;

    private Connection $connection;

    private AdminSearchRegistry $registry;

    private Client $client;

    protected function setUp(): void
    {
        $this->clearElasticsearch();

        $this->connection = static::getContainer()->get(Connection::class);

        $this->client = static::getContainer()->get(Client::class);

        $indexer = new PromotionAdminSearchIndexer(
            $this->connection,
            static::getContainer()->get(IteratorFactory::class),
            static::getContainer()->get('promotion.repository'),
            static::getContainer()->get(ElasticsearchFieldBuilder::class),
            100
        );

        $searchHelper = new AdminElasticsearchHelper(true, true, 'sw-admin', 'test', true, static::createStub(LoggerInterface::class));
        $this->registry = new AdminSearchRegistry(
            ['promotion' => $indexer, 'order' => static::getContainer()->get(OrderAdminSearchIndexer::class)],
            $this->connection,
            $this->getDiContainer()->get(MessageBusInterface::class),
            static::createStub(EventDispatcherInterface::class),
            $this->client,
            $searchHelper,
            static::createStub(LoggerInterface::class),
            [
                'settings' => [
                    'analysis' => [
                        'normalizer' => [
                            'sw_lowercase_normalizer' => [
                                'type' => 'custom',
                                'filter' => ['lowercase'],
                            ],
                        ],
                        'char_filter' => [
                            'sw_decimal_normalize' => [
                                'type' => 'pattern_replace',
                                'pattern' => '(\\d),(\\d)',
                                'replacement' => '$1.$2',
                            ],
                            'sw_unit_glue' => [
                                'type' => 'pattern_replace',
                                'pattern' => '(^|\\s)(\\d+(?:[./,\'\\-]\\d+)*)\\s+([^\\d\\s])',
                                'replacement' => '$1$2$3',
                            ],
                            'sw_fraction_protect' => [
                                'type' => 'pattern_replace',
                                'pattern' => '(?<![0-9/]|[0-9]-)([0-9])/([0-9])(?![0-9/])',
                                'replacement' => "\$1\u{2044}\$2",
                            ],
                            'sw_decimal_protect' => [
                                'type' => 'pattern_replace',
                                'pattern' => '(?<![0-9.,])([0-9])[.,]([0-9]0?)(?![0-9]|[.,][0-9])',
                                'replacement' => "\$1\u{2396}\$2",
                            ],
                        ],
                        'analyzer' => [
                            'sw_whitespace_analyzer' => [
                                'type' => 'custom',
                                'tokenizer' => 'whitespace',
                                'filter' => ['lowercase'],
                            ],
                            'sw_ngram_analyzer' => [
                                'type' => 'custom',
                                'tokenizer' => 'whitespace',
                                'filter' => [
                                    'lowercase',
                                    'sw_ngram_filter',
                                ],
                            ],
                            'sw_admin_completion_index_analyzer' => [
                                'type' => 'custom',
                                'tokenizer' => 'whitespace',
                                'char_filter' => ['sw_decimal_normalize', 'sw_unit_glue', 'sw_fraction_protect', 'sw_decimal_protect'],
                                'filter' => ['sw_word_delimiter_filter', 'sw_fraction_restore', 'sw_decimal_restore', 'flatten_graph', 'lowercase', 'sw_length_min', 'remove_duplicates'],
                            ],
                            'sw_admin_completion_search_analyzer' => [
                                'type' => 'custom',
                                'tokenizer' => 'whitespace',
                                'char_filter' => ['sw_decimal_normalize', 'sw_unit_glue', 'sw_fraction_protect', 'sw_decimal_protect'],
                                'filter' => ['sw_short_part_keyword_marker', 'sw_plus_suffix_token', 'sw_word_delimiter_filter', 'sw_fraction_restore', 'sw_decimal_restore', 'lowercase', 'sw_length_min', 'remove_duplicates', 'sw_unique_filter'],
                            ],
                        ],
                        'filter' => [
                            'sw_ngram_filter' => [
                                'type' => 'ngram',
                                'min_gram' => 4,
                                'max_gram' => 5,
                            ],
                            'sw_word_delimiter_filter' => [
                                'type' => 'word_delimiter_graph',
                                'preserve_original' => true,
                                'catenate_all' => true,
                                'catenate_words' => true,
                                'catenate_numbers' => true,
                                'split_on_case_change' => true,
                                'generate_word_parts' => true,
                                'split_on_numerics' => true,
                                'ignore_keywords' => true,
                                'type_table' => ['\u2044 => DIGIT', '\u2396 => DIGIT'],
                            ],
                            'sw_fraction_restore' => [
                                'type' => 'pattern_replace',
                                'pattern' => "\u{2044}",
                                'replacement' => '/',
                            ],
                            'sw_decimal_restore' => [
                                'type' => 'pattern_replace',
                                'pattern' => "\u{2396}",
                                'replacement' => '.',
                            ],
                            'sw_short_part_keyword_marker' => [
                                'type' => 'keyword_marker',
                                'keywords_pattern' => '(?i)[a-z0-9]*(?:[a-z][0-9]|[0-9][a-z])\+*',
                            ],
                            'sw_plus_suffix_token' => [
                                'type' => 'pattern_capture',
                                'preserve_original' => true,
                                'patterns' => ['(?i)^([a-z0-9]*(?:[a-z][0-9]|[0-9][a-z]))\++$'],
                            ],
                            'sw_length_min' => [
                                'type' => 'length',
                                'min' => 2,
                            ],
                            'sw_unique_filter' => [
                                'type' => 'unique',
                                'only_on_same_position' => false,
                            ],
                        ],
                    ],
                ],
            ],
            [],
            'test',
            new NativeClock()
        );
    }

    protected function tearDown(): void
    {
        $this->clearElasticsearch();
    }

    public function testIterate(): void
    {
        $c = static::getContainer()->get(Connection::class);
        static::assertCount(0, $c->fetchAllAssociative('SELECT `index` FROM `admin_elasticsearch_index_task`'));

        $this->registry->iterate(new AdminIndexingBehavior(true));

        $index = $c->fetchOne('SELECT `index` FROM `admin_elasticsearch_index_task` WHERE `entity` = \'promotion\'');

        static::assertNotFalse($index);

        static::assertTrue($this->client->indices()->exists(['index' => $index]));

        $indices = array_values($this->client->indices()->getMapping(['index' => $index]))[0];
        $properties = $indices['mappings']['properties'];

        // Assert base properties exist
        static::assertArrayHasKey('id', $properties);
        static::assertArrayHasKey('text', $properties);
        static::assertArrayHasKey('entityName', $properties);
        static::assertArrayHasKey('parameters', $properties);
        static::assertArrayHasKey('textBoosted', $properties);

        if (Feature::isActive('ENABLE_OPENSEARCH_FOR_ADMIN_API')) {
            // Assert promotion-specific properties from mapping()
            static::assertArrayHasKey('active', $properties);
            static::assertArrayHasKey('name', $properties);
            static::assertArrayHasKey('validFrom', $properties);
            static::assertArrayHasKey('validUntil', $properties);
            static::assertArrayHasKey('createdAt', $properties);
        }
    }

    public function testIterateKeepsTheLiveIndexFromBeforeTheUpdateAsWriteTarget(): void
    {
        $live = 'sw-admin-promotion-listing_1000';
        $interrupted = 'sw-admin-promotion-listing_2000';

        $this->client->indices()->create(['index' => $live]);
        $this->client->indices()->putAlias(['index' => $live, 'name' => 'sw-admin-promotion-listing']);

        $this->connection->insert('admin_elasticsearch_index_task', [
            'id' => Uuid::randomBytes(),
            '`entity`' => 'promotion',
            '`index`' => $live,
            '`alias`' => 'sw-admin-promotion-listing',
            'doc_count' => 250,
        ]);
        $this->connection->insert('admin_elasticsearch_index_task', [
            'id' => Uuid::randomBytes(),
            '`entity`' => 'promotion',
            '`index`' => $interrupted,
            '`alias`' => 'sw-admin-promotion-listing',
            'doc_count' => 100,
            'total_count' => 250,
        ]);

        $this->connection->beginTransaction();

        try {
            static::getContainer()->get('promotion.repository')->create([['name' => 'promotion', 'active' => true]], Context::createDefaultContext());

            $this->registry->iterate(new AdminIndexingBehavior(false, [], ['promotion']));

            $targets = $this->connection->fetchFirstColumn('SELECT `index` FROM `admin_elasticsearch_index_task` WHERE `entity` = \'promotion\' ORDER BY `index`');
        } finally {
            $this->connection->rollBack();
        }

        static::assertCount(2, $targets);
        static::assertContains($live, $targets);
        static::assertNotContains($interrupted, $targets);
        static::assertSame([$live], array_keys($this->client->indices()->getAlias(['name' => 'sw-admin-promotion-listing'])));
    }

    public function testRefresh(): void
    {
        $c = static::getContainer()->get(Connection::class);
        static::assertCount(0, $c->fetchAllAssociative('SELECT `index` FROM `admin_elasticsearch_index_task`'));

        $this->registry->refresh(new EntityWrittenContainerEvent(Context::createDefaultContext(), new NestedEventCollection([
            new EntityWrittenEvent('promotion', [
                new EntityWriteResult(
                    'c1a28776116d4431a2208eb2960ec340',
                    [],
                    'promotion',
                    EntityWriteResult::OPERATION_INSERT
                ),
            ], Context::createDefaultContext()),
        ]), []));

        $this->runWorker();

        $index = $c->fetchOne('SELECT `index` FROM `admin_elasticsearch_index_task` WHERE `entity` = \'promotion\'');

        static::assertNotFalse($index);

        static::assertTrue($this->client->indices()->exists(['index' => $index]));

        $indices = array_values($this->client->indices()->getMapping(['index' => $index]))[0];
        $properties = $indices['mappings']['properties'];

        // Assert base properties exist
        static::assertArrayHasKey('id', $properties);
        static::assertArrayHasKey('text', $properties);
        static::assertArrayHasKey('entityName', $properties);
        static::assertArrayHasKey('parameters', $properties);
        static::assertArrayHasKey('textBoosted', $properties);

        if (Feature::isActive('ENABLE_OPENSEARCH_FOR_ADMIN_API')) {
            // Assert promotion-specific properties from mapping()
            static::assertArrayHasKey('active', $properties);
            static::assertArrayHasKey('name', $properties);
            static::assertArrayHasKey('validFrom', $properties);
            static::assertArrayHasKey('validUntil', $properties);
            static::assertArrayHasKey('createdAt', $properties);
        }
    }

    public function testRefreshReachesOrderIndexerThroughDocumentWrite(): void
    {
        $context = Context::createDefaultContext();
        $orderId = Uuid::randomHex();

        $this->connection->beginTransaction();

        try {
            static::getContainer()->get('order.repository')->create($this->getOrderData($orderId, $context), $context);

            $documentTypeId = $this->connection->fetchOne(
                'SELECT LOWER(HEX(id)) FROM document_type WHERE technical_name = :name',
                ['name' => 'invoice']
            );
            static::assertIsString($documentTypeId);

            $event = static::getContainer()->get('document.repository')->create([[
                'id' => Uuid::randomHex(),
                'orderId' => $orderId,
                'orderVersionId' => Defaults::LIVE_VERSION,
                'documentTypeId' => $documentTypeId,
                'typeName' => 'invoice',
                'deepLinkCode' => Random::getAlphanumericString(32),
                'config' => ['documentNumber' => '1000'],
            ]], $context);

            $this->registry->refresh($event);

            $index = $this->connection->fetchOne('SELECT `index` FROM `admin_elasticsearch_index_task` WHERE `entity` = \'order\'');
            static::assertIsString($index);
            static::assertTrue($this->client->exists(['index' => $index, 'id' => $orderId]));
        } finally {
            $this->connection->rollBack();
        }
    }

    protected function getDiContainer(): ContainerInterface
    {
        return static::getContainer();
    }
}
