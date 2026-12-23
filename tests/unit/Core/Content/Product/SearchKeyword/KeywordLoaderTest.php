<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\SearchKeyword;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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
    public function testFetch(): void
    {
        $slops = ['foo', 'bar'];

        $tokenSlops = [[
            'normal' => [$slops[0]],
            'reversed' => [$slops[1]],
        ]];

        $connection = static::createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->expects($this->once())
            ->method('executeQuery')
            ->with(static::anything(), static::callback(static function (array $params) use ($slops): bool {
                foreach ($slops as $slop) {
                    static::assertContains($slop, $params);
                }

                return true;
            }));

        (new KeywordLoader($connection))->fetch($tokenSlops, Context::createDefaultContext());
    }

    /**
     * @param list<string> $patterns
     * @param list<string> $expectedParameters
     */
    #[DataProvider('prefixProvider')]
    public function testKeywordsAreComparedWithTheCommonFirstCharacterOfThePatterns(array $patterns, array $expectedParameters): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->expects($this->once())->method('executeQuery')->with(
            static::anything(),
            static::callback(static function (array $parameters) use ($expectedParameters): bool {
                unset($parameters['language']);
                sort($parameters);
                sort($expectedParameters);

                return $parameters === $expectedParameters;
            })
        )->willReturn(static::createStub(Result::class));

        (new KeywordLoader($connection))->fetch([['normal' => $patterns, 'reversed' => []]], Context::createDefaultContext());
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function prefixProvider(): iterable
    {
        yield 'common first character' => [['foo%', 'f_o%'], ['foo%', 'f_o%', 'f%']];
        yield 'common multibyte character' => [['über%', 'ü_er%'], ['über%', 'ü_er%', 'ü%']];
        yield 'different first characters' => [['foo%', 'bar%'], ['foo%', 'bar%']];
        yield 'single pattern' => [['%123%'], ['%123%']];
        yield 'escape character' => [['\\foo%', '\\bar%'], ['\\foo%', '\\bar%']];
        yield 'wildcard' => [['_foo%', '_bar%'], ['_foo%', '_bar%']];
    }
}
