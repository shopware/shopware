<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Search;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Adapter\Cache\InvalidateCacheEvent;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\MemoizedSearchConfigLoader;
use Shopware\Core\Framework\DataAbstractionLayer\Search\SearchConfigLoader;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @phpstan-import-type SearchConfig from SearchConfigLoader
 */
#[Package('framework')]
#[CoversClass(MemoizedSearchConfigLoader::class)]
class MemoizedSearchConfigLoaderTest extends TestCase
{
    /**
     * @param non-empty-list<string> $firstChain
     * @param non-empty-list<string> $secondChain
     */
    #[DataProvider('languageChains')]
    public function testMemoizesEachLanguageChainSeparately(array $firstChain, array $secondChain): void
    {
        $firstConfig = self::config(100.0);
        $secondConfig = self::config(200.0);
        $inner = static::createMock(SearchConfigLoader::class);
        $inner->expects($this->exactly(2))->method('load')->willReturnCallback(
            static fn (Context $context): array => $context->getLanguageIdChain() === $firstChain ? $firstConfig : $secondConfig
        );
        $loader = new MemoizedSearchConfigLoader($inner, static::createStub(CacheTagCollector::class));

        static::assertSame($firstConfig, $loader->load(new Context(new SystemSource(), languageIdChain: $firstChain)));
        static::assertSame($secondConfig, $loader->load(new Context(new SystemSource(), languageIdChain: $secondChain)));
        static::assertSame($secondConfig, $loader->load(new Context(new SystemSource(), languageIdChain: $secondChain)));
        static::assertSame($firstConfig, $loader->load(new Context(new SystemSource(), languageIdChain: $firstChain)));
    }

    public function testResetClearsEveryLanguage(): void
    {
        $first = Context::createDefaultContext();
        $second = new Context(new SystemSource(), languageIdChain: ['aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', Defaults::LANGUAGE_SYSTEM]);
        $old = self::config(100.0);
        $new = self::config(200.0);
        $inner = static::createMock(SearchConfigLoader::class);
        $inner->expects($this->exactly(4))->method('load')->willReturnOnConsecutiveCalls($old, $old, $new, $new);
        $loader = new MemoizedSearchConfigLoader($inner, static::createStub(CacheTagCollector::class));

        static::assertSame($old, $loader->load($first));
        static::assertSame($old, $loader->load($second));
        $loader->reset();
        static::assertSame($new, $loader->load($first));
        static::assertSame($new, $loader->load($second));
    }

    public function testMemoizesAnEmptyResult(): void
    {
        $inner = static::createMock(SearchConfigLoader::class);
        $inner->expects($this->once())->method('load')->willReturn([]);
        $loader = new MemoizedSearchConfigLoader($inner, static::createStub(CacheTagCollector::class));

        static::assertSame([], $loader->load(Context::createDefaultContext()));
        static::assertSame([], $loader->load(Context::createDefaultContext()));
    }

    public function testFailedLoadsCanBeRetried(): void
    {
        $expected = self::config(100.0);
        $error = new \RuntimeException('Loading failed');
        $attempts = 0;
        $inner = static::createMock(SearchConfigLoader::class);
        $inner->expects($this->exactly(2))->method('load')->willReturnCallback(
            static function () use (&$attempts, $error, $expected): array {
                if (++$attempts === 1) {
                    throw $error;
                }

                return $expected;
            }
        );
        $loader = new MemoizedSearchConfigLoader($inner, static::createStub(CacheTagCollector::class));
        try {
            $loader->load(Context::createDefaultContext());
            static::fail('The failed load must propagate its exception');
        } catch (\RuntimeException $exception) {
            static::assertSame($error, $exception);
        }
        static::assertSame($expected, $loader->load(Context::createDefaultContext()));
    }

    public function testCollectsCacheTagsOnMemoizedHits(): void
    {
        $inner = static::createMock(SearchConfigLoader::class);
        $inner->expects($this->once())->method('load')->willReturn(self::config(100.0));
        $collector = static::createMock(CacheTagCollector::class);
        $collector->expects($this->exactly(2))->method('addTag')->with('search-config');
        $loader = new MemoizedSearchConfigLoader($inner, $collector);

        $loader->load(Context::createDefaultContext());
        $loader->load(Context::createDefaultContext());
    }

    public function testInvalidationRefreshesMemoizedConfiguration(): void
    {
        $old = self::config(100.0);
        $new = self::config(200.0);
        $inner = static::createMock(SearchConfigLoader::class);
        $inner->expects($this->exactly(2))->method('load')->willReturnOnConsecutiveCalls($old, $new);
        $loader = new MemoizedSearchConfigLoader($inner, static::createStub(CacheTagCollector::class));
        $context = Context::createDefaultContext();

        static::assertSame($old, $loader->load($context));
        $loader->invalidate(new InvalidateCacheEvent(['unrelated']));
        static::assertSame($old, $loader->load($context));
        $loader->invalidate(new InvalidateCacheEvent(['search-config']));
        static::assertSame($new, $loader->load($context));
    }

    /**
     * @return \Generator<string, array{non-empty-list<string>, non-empty-list<string>}>
     */
    public static function languageChains(): \Generator
    {
        yield 'different primary languages' => [
            ['aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', Defaults::LANGUAGE_SYSTEM],
            ['bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', Defaults::LANGUAGE_SYSTEM],
        ];
        yield 'same primary language with different fallbacks' => [
            ['aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', Defaults::LANGUAGE_SYSTEM],
            ['aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'cccccccccccccccccccccccccccccccc', Defaults::LANGUAGE_SYSTEM],
        ];
    }

    /**
     * @return array<SearchConfig>
     */
    private static function config(float $ranking): array
    {
        return [[
            'and_logic' => 'and',
            'excluded_terms' => [],
            'min_search_length' => 2,
            'field' => 'name',
            'tokenize' => 1,
            'ranking' => $ranking,
            'use_exact_subfield' => 0,
        ]];
    }
}
