<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\DependencyInjection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DependencyInjection\FrameworkExtension;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Elasticsearch\DependencyInjection\Configuration;
use Shopware\Elasticsearch\DependencyInjection\ElasticsearchExtension;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ElasticsearchExtension::class)]
class ElasticsearchExtensionTest extends TestCase
{
    use EnvTestBehaviour;

    public function testLoad(): void
    {
        $extension = new ElasticsearchExtension();
        $container = new ContainerBuilder();
        $extension->load([
            'elasticsearch' => [
                'hosts' => 'localhost',
            ],
        ], $container);

        $parameters = $container->getParameterBag()->all();

        static::assertArrayHasKey('elasticsearch.hosts', $parameters);
        static::assertSame('localhost', $parameters['elasticsearch.hosts']);
    }

    public function testSearchTermMaxWordsDefaultsToTen(): void
    {
        $container = new ContainerBuilder();
        (new ElasticsearchExtension())->load([
            'elasticsearch' => [
                'search' => [],
            ],
        ], $container);

        static::assertSame(10, $container->getParameter('elasticsearch.search.term_max_words'));
    }

    public function testGetConfiguration(): void
    {
        $extension = new ElasticsearchExtension();
        $configuration = $extension->getConfiguration([], new ContainerBuilder());
        static::assertInstanceOf(Configuration::class, $configuration);
    }

    /**
     * @param array{enabled?: bool|string|null} $search
     */
    #[DataProvider('keywordIndexingSettings')]
    public function testSqlKeywordIndexing(array $search, ?bool $indexing, bool $expected, ?bool $searchParameter = null): void
    {
        $this->setEnvVars(['SHOPWARE_ES_ENABLED' => '1']);
        $container = new ContainerBuilder();
        $container->registerExtension(new FrameworkExtension());
        $container->registerExtension(new ElasticsearchExtension());
        $root = \dirname(__DIR__, 4);
        $container->setParameter('kernel.project_dir', $root);
        $container->setParameter('kernel.cache_dir', $root . '/var/cache');
        $container->setParameter('test.storefront_search', false);
        $loader = new YamlFileLoader($container, new FileLocator($root . '/src'));
        $loader->load('Core/Framework/Resources/config/packages/shopware.yaml');
        $loader->load('Elasticsearch/Resources/config/packages/elasticsearch.yaml');
        $container->loadFromExtension('elasticsearch', $search + [
            'indexing_enabled' => true,
            'administration' => ['enabled' => true],
        ]);
        if ($searchParameter !== null) {
            $container->setParameter('elasticsearch.enabled', $searchParameter);
        }
        if ($indexing !== null) {
            $container->loadFromExtension('shopware', ['product' => ['search_keyword' => ['indexing' => $indexing]]]);
        }

        $container->compile();

        static::assertSame($expected, $container->resolveEnvPlaceholders($container->getParameter('shopware.product.search_keyword.indexing'), true));
    }

    /**
     * @return iterable<string, array{array{enabled?: bool|string|null}, bool|null, bool, 3?: bool}>
     */
    public static function keywordIndexingSettings(): iterable
    {
        yield 'storefront search' => [['enabled' => true], null, false];
        yield 'storefront search from environment' => [[], null, false];
        yield 'enabled with YAML shorthand' => [['enabled' => null], null, false];
        yield 'only document indexing and admin search' => [['enabled' => false], null, true];
        yield 'storefront search references another parameter' => [['enabled' => '%test.storefront_search%'], null, true];
        yield 'storefront search overridden by a container parameter' => [['enabled' => true], null, true, false];
        yield 'explicitly enabled alongside OpenSearch' => [['enabled' => true], true, true];
        yield 'explicitly disabled for SQL search' => [['enabled' => false], false, false];
    }
}
