<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\SearchKeyword;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\SearchKeyword\KeywordLoader;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(KeywordLoader::class)]
class KeywordLoaderTest extends TestCase
{
    private const WORD = ['foo' => ['normal' => ['foo%'], 'reversed' => ['oof%']]];

    private const NUMBER = [123 => ['normal' => ['%123%'], 'reversed' => []]];

    public function testFetchMergesTheMatchesOfBothIndexesInSortKeyOrder(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('iterateNumeric')->willReturn(new \ArrayIterator([
            ['3', 'foo 123', '0', '1'],
            ['1', 'abc 123', '0', '1'],
            ['3', 'foo 123', '1', '0'],
            ['2', 'barfoo', '1', '0'],
        ]));

        static::assertSame(
            [['abc 123', '0', '1'], ['barfoo', '1', '0'], ['foo 123', '1', '1']],
            (new KeywordLoader($connection))->fetch(self::WORD + self::NUMBER, Context::createDefaultContext())
        );
    }

    public function testFetchReturnsTheRowsOfTheDatabaseWhenOnlyTheKeywordIndexIsRead(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('iterateNumeric')->willReturn(new \ArrayIterator([]));
        $connection->method('fetchAllNumeric')->willReturn([['foo 123', '1']]);

        static::assertSame(
            [['foo 123', '1']],
            (new KeywordLoader($connection))->fetch(self::NUMBER, Context::createDefaultContext())
        );
    }
}
