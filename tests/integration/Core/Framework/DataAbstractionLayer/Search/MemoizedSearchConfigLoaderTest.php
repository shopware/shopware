<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\DataAbstractionLayer\Search;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\CachedSearchConfigLoader;
use Shopware\Core\Framework\DataAbstractionLayer\Search\MemoizedSearchConfigLoader;
use Shopware\Core\Framework\DataAbstractionLayer\Search\SearchConfigLoader;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * @internal
 */
#[Package('framework')]
class MemoizedSearchConfigLoaderTest extends TestCase
{
    use IntegrationTestBehaviour;

    public function testPersistentCacheLoaderIsNotRegistered(): void
    {
        static::assertFalse(static::getContainer()->has(CachedSearchConfigLoader::class));
    }

    public function testServiceResetRefreshesConfiguration(): void
    {
        $context = Context::createDefaultContext();
        $loader = static::getContainer()->get(SearchConfigLoader::class);
        static::assertInstanceOf(MemoizedSearchConfigLoader::class, $loader);
        $before = $loader->load($context);
        static::assertNotCount(0, $before);
        $connection = static::getContainer()->get(Connection::class);
        $id = $connection->fetchOne(
            'SELECT LOWER(HEX(field.id)) FROM product_search_config_field field JOIN product_search_config config ON config.id = field.product_search_config_id WHERE config.language_id = UNHEX(?) AND field.field = ?',
            [$context->getLanguageId(), $before[0]['field']]
        );
        static::assertIsString($id);

        static::getContainer()->get('product_search_config_field.repository')->update([
            ['id' => $id, 'ranking' => (int) $before[0]['ranking'] + 1000],
        ], $context);

        $expected = (new SearchConfigLoader($connection))->load($context);
        static::assertNotSame($before, $expected);
        static::assertSame($before, $loader->load($context));
        static::getContainer()->get('services_resetter')->reset();
        static::assertSame($expected, $loader->load($context));
    }

    public function testServiceUsesDatabaseConfigurationInsteadOfThePersistentCache(): void
    {
        $loader = static::getContainer()->get(SearchConfigLoader::class);
        static::assertInstanceOf(MemoizedSearchConfigLoader::class, $loader);
        static::assertSame($loader, static::getContainer()->get(MemoizedSearchConfigLoader::class));
        $loader->reset();
        $cache = static::getContainer()->get('cache.object');
        static::assertInstanceOf(CacheInterface::class, $cache);
        $context = Context::createDefaultContext();
        $expected = (new SearchConfigLoader(static::getContainer()->get(Connection::class)))->load($context);
        static::assertNotCount(0, $expected);
        $stale = $expected;
        $stale[array_key_first($stale)]['ranking'] += 1000.0;
        $keys = ['search-config', 'search-config-' . implode('-', $context->getLanguageIdChain())];

        try {
            foreach ($keys as $key) {
                $cache->delete($key);
                $cache->get($key, static fn (): array => $stale);
            }

            static::assertSame($expected, $loader->load($context));
            static::assertSame($expected, $loader->load($context));
        } finally {
            foreach ($keys as $key) {
                $cache->delete($key);
            }
            $loader->reset();
        }
    }
}
