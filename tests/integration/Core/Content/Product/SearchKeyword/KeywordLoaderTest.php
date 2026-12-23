<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\SearchKeyword;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\SearchKeyword\KeywordLoader;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('inventory')]
class KeywordLoaderTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private const KEYWORDS = ['überzug', 'uberzüge', 'umzug', 'zug', 'écharpe', 'echo', 'straße', 'strassen', '100%', '1000', '%off', '_foo', 'afoo', '\\foo', 'foo'];

    private const OTHER_PATTERNS = ['zu%', 'z_g'];

    /**
     * @param list<string> $patterns
     */
    #[DataProvider('patternProvider')]
    public function testFindsTheSameKeywordsAsEachPatternOnItsOwn(array $patterns): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $connection->executeStatement('DELETE FROM product_keyword_dictionary');
        $languageId = Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM);
        foreach (self::KEYWORDS as $keyword) {
            $connection->insert('product_keyword_dictionary', ['id' => Uuid::randomBytes(), 'language_id' => $languageId, 'keyword' => $keyword]);
        }

        $loader = static::getContainer()->get(KeywordLoader::class);

        foreach (['keyword', 'reversed'] as $column) {
            $matches = [];
            foreach ([$patterns, self::OTHER_PATTERNS] as $index => $tokenPatterns) {
                $matches[$index] = [];
                foreach ($tokenPatterns as $pattern) {
                    $matches[$index] = [...$matches[$index], ...$connection->fetchFirstColumn('SELECT keyword FROM product_keyword_dictionary WHERE ' . $column . ' LIKE :pattern', ['pattern' => $pattern])];
                }
            }

            $expected = array_map(
                static fn (string $keyword): string => $keyword . ':' . (int) \in_array($keyword, $matches[0], true) . ':' . (int) \in_array($keyword, $matches[1], true),
                array_unique([...$matches[0], ...$matches[1]])
            );

            $rows = $loader->fetch(array_map(
                static fn (array $tokenPatterns): array => $column === 'keyword' ? ['normal' => $tokenPatterns, 'reversed' => []] : ['normal' => [], 'reversed' => $tokenPatterns],
                [$patterns, self::OTHER_PATTERNS]
            ), Context::createDefaultContext());

            static::assertEqualsCanonicalizing(array_values($expected), array_map(static fn (array $row): string => implode(':', $row), $rows), $column);
        }
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function patternProvider(): iterable
    {
        yield 'umlaut' => [['über%', 'ü_erzug']];
        yield 'accent' => [['éc%', 'é_harpe']];
        yield 'plain character matches umlauts' => [['ub%', 'u_erzug']];
        yield 'plain character matches accents' => [['ec%', 'e_harpe']];
        yield 'uppercase' => [['UM%', 'U_ZUG']];
        yield 'sharp s' => [['stra%', 's_raße']];
        yield 'reversed' => [['guz%', 'g_z']];
        yield 'escaped wildcards' => [['\\%o%', '\\_f%']];
        yield 'escaped wildcard after the first character' => [['100\\%', '1_0\\%']];
        yield 'wildcards' => [['_foo', '%foo']];
        yield 'different first characters' => [['foo%', 'zug%']];
        yield 'single pattern' => [['1%']];
    }
}
