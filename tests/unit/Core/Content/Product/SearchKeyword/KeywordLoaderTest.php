<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\SearchKeyword;

use Doctrine\DBAL\Cache\ArrayResult;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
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

    public function testFetchMergesTheMatchesOfAllTokensInSortKeyOrder(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('iterateNumeric')->willReturn(new \ArrayIterator([
            ['3', 'foo 123-45', '1,2'],
            ['1', 'abc 123', '1'],
            ['3', 'foo 123-45', '0'],
            ['2', 'barfoo', '0'],
        ]));

        static::assertSame(
            [['abc 123', '0', '1', '0'], ['barfoo', '1', '0', '0'], ['foo 123-45', '1', '1', '1']],
            (new KeywordLoader($connection))->fetch(
                self::WORD + self::NUMBER + ['3-4' => ['normal' => ['%3-4%'], 'reversed' => []]],
                Context::createDefaultContext()
            )
        );
    }

    public function testFetchReadsTheWholeTableWhenAnIndexIsMissing(): void
    {
        $connection = $this->createConnectionWithTableScanResult([['foo', '1']]);
        $connection->method('iterateNumeric')->willThrowException($this->createDriverException(1176));

        static::assertSame(
            [['foo', '1']],
            (new KeywordLoader($connection))->fetch(self::WORD, Context::createDefaultContext())
        );
    }

    public function testFetchThrowsOtherDatabaseErrors(): void
    {
        $exception = $this->createDriverException(2006);
        $connection = $this->createConnectionWithTableScanResult([['foo', '1']]);
        $connection->method('iterateNumeric')->willThrowException($exception);

        $this->expectExceptionObject($exception);

        (new KeywordLoader($connection))->fetch(self::WORD, Context::createDefaultContext());
    }

    public function testFetchReadsTheWholeTableWhenOnlyNumbersAreSearched(): void
    {
        $connection = $this->createConnectionWithTableScanResult([['foo 123', '1']]);
        $connection->method('iterateNumeric')->willReturn(new \ArrayIterator([]));

        static::assertSame(
            [['foo 123', '1']],
            (new KeywordLoader($connection))->fetch(self::NUMBER, Context::createDefaultContext())
        );
    }

    public function testFetchReadsTheWholeTableWhenAWordEndsWithAWildcard(): void
    {
        $connection = $this->createConnectionWithTableScanResult([['foobar', '1']]);
        $connection->method('iterateNumeric')->willReturn(new \ArrayIterator([]));

        static::assertSame(
            [['foobar', '1']],
            (new KeywordLoader($connection))->fetch(
                ['foo_' => ['normal' => ['foo_%'], 'reversed' => ['_oof%']]],
                Context::createDefaultContext()
            )
        );
    }

    /**
     * @param list<list<string>> $rows
     */
    private function createConnectionWithTableScanResult(array $rows): Connection&Stub
    {
        $connection = static::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('executeQuery')->willReturn(new Result(new ArrayResult(['keyword', '0'], $rows), $connection));

        return $connection;
    }

    private function createDriverException(int $code): DriverException
    {
        return new DriverException(new class('Database error', null, $code) extends AbstractException {
        }, null);
    }
}
