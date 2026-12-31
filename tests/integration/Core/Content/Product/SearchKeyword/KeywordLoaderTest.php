<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\SearchKeyword;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\SearchKeyword\KeywordLoader;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\BasicTestDataBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('inventory')]
class KeywordLoaderTest extends TestCase
{
    use BasicTestDataBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private const OTHER_KEYWORDS = ['apple', 'banana', 'cherry', 'date', 'elderberry', 'fig', 'grape', 'honeydew', 'kiwi', 'lemon', 'mango'];

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->connection->executeStatement('DELETE FROM product_keyword_dictionary');
    }

    /**
     * @param array<array{normal: list<string>, reversed: list<string>}> $tokenSlops
     * @param list<list<string>> $expected
     */
    #[DataProvider('tokenProvider')]
    public function testFetchReturnsTheMatchesOfEachTokenInKeywordOrder(array $tokenSlops, array $expected): void
    {
        $this->insertKeywords(['zinc steel', 'steel', 'Ökosteel', 'oak lamp', 'lamp', 'lamp 100', 'steel 100', 'sw-100.2', 'x_steel', 'steel_x', 'other']);

        $rows = static::getContainer()->get(KeywordLoader::class)->fetch($tokenSlops, Context::createDefaultContext());

        static::assertSame($expected, $rows);
    }

    public static function tokenProvider(): \Generator
    {
        $steel = ['normal' => ['steel%', 'st_el%'], 'reversed' => ['leets%', 'le_ts%']];
        $lamp = ['normal' => ['lamp%'], 'reversed' => ['pmal%']];

        yield 'a word matches the start and the end of keywords' => [
            ['steel' => $steel],
            [['Ökosteel', '1'], ['steel', '1'], ['steel 100', '1'], ['steel_x', '1'], ['x_steel', '1'], ['zinc steel', '1']],
        ];

        yield 'every word has its own flag' => [
            ['steel' => $steel, 'lamp' => $lamp],
            [
                ['lamp', '0', '1'],
                ['lamp 100', '0', '1'],
                ['oak lamp', '0', '1'],
                ['Ökosteel', '1', '0'],
                ['steel', '1', '0'],
                ['steel 100', '1', '0'],
                ['steel_x', '1', '0'],
                ['x_steel', '1', '0'],
                ['zinc steel', '1', '0'],
            ],
        ];

        yield 'numbers match anywhere and share the row with a word' => [
            ['steel' => $steel, 100 => ['normal' => ['%100%'], 'reversed' => []], '00.2' => ['normal' => ['%00.2%'], 'reversed' => []]],
            [
                ['lamp 100', '0', '1', '0'],
                ['Ökosteel', '1', '0', '0'],
                ['steel', '1', '0', '0'],
                ['steel 100', '1', '1', '0'],
                ['steel_x', '1', '0', '0'],
                ['sw-100.2', '0', '1', '1'],
                ['x_steel', '1', '0', '0'],
                ['zinc steel', '1', '0', '0'],
            ],
        ];

        yield 'a number before a word' => [
            [100 => ['normal' => ['%100%'], 'reversed' => []], 'lamp' => $lamp],
            [
                ['lamp', '0', '1'],
                ['lamp 100', '1', '1'],
                ['oak lamp', '0', '1'],
                ['steel 100', '1', '0'],
                ['sw-100.2', '1', '0'],
            ],
        ];

        yield 'words with the same start' => [
            ['st' => ['normal' => ['st%'], 'reversed' => []], 'steel' => $steel, 'steel 1' => ['normal' => ['steel_1%'], 'reversed' => ['1_leets%']]],
            [
                ['Ökosteel', '0', '1', '0'],
                ['steel', '1', '1', '0'],
                ['steel 100', '1', '1', '1'],
                ['steel_x', '1', '1', '0'],
                ['x_steel', '0', '1', '0'],
                ['zinc steel', '0', '1', '0'],
            ],
        ];

        yield 'only numbers' => [
            [100 => ['normal' => ['%100%'], 'reversed' => []], '00.2' => ['normal' => ['%00.2%'], 'reversed' => []]],
            [['lamp 100', '1', '0'], ['steel 100', '1', '0'], ['sw-100.2', '1', '1']],
        ];

        yield 'an underscore at the start of a word matches any character' => [
            ['_steel' => ['normal' => ['_steel%'], 'reversed' => ['leets_%']], 'lamp' => $lamp],
            [
                ['lamp', '0', '1'],
                ['lamp 100', '0', '1'],
                ['oak lamp', '0', '1'],
                ['Ökosteel', '1', '0'],
                ['x_steel', '1', '0'],
                ['zinc steel', '1', '0'],
            ],
        ];

        yield 'an underscore at the end of a word matches any character' => [
            ['steel_' => ['normal' => ['steel_%'], 'reversed' => ['_leets%']]],
            [['steel 100', '1'], ['steel_x', '1']],
        ];

        yield 'a pattern list without entries' => [
            ['steel' => ['normal' => [], 'reversed' => ['leets_%']], 'lamp' => $lamp],
            [
                ['lamp', '0', '1'],
                ['lamp 100', '0', '1'],
                ['oak lamp', '0', '1'],
                ['Ökosteel', '1', '0'],
                ['x_steel', '1', '0'],
                ['zinc steel', '1', '0'],
            ],
        ];

        yield 'no match' => [
            ['wood' => ['normal' => ['wood%'], 'reversed' => ['doow%']]],
            [],
        ];
    }

    /**
     * @param array<array{normal: list<string>, reversed: list<string>}> $tokenSlops
     * @param list<list<string>> $expected
     */
    #[DataProvider('typoToleranceProvider')]
    public function testFetchAppliesTypoToleranceOnlyToWords(array $tokenSlops, array $expected): void
    {
        $this->insertKeywords(['steel', 'steel 66 guide', 'steel10', 'usb3-steel', 'stel10', 'usb3-stel']);

        $rows = static::getContainer()->get(KeywordLoader::class)->fetch($tokenSlops, Context::createDefaultContext());

        static::assertSame($expected, $rows);
    }

    public static function typoToleranceProvider(): \Generator
    {
        $stel = ['normal' => ['stel%', 'st_el%'], 'reversed' => ['lets%', 'le_ts%']];

        yield 'a typo matches words and names, but a single word with a digit only by its exact start or end' => [
            ['stel' => $stel],
            [['steel', '1'], ['steel 66 guide', '1'], ['stel10', '1'], ['usb3-stel', '1']],
        ];

        yield 'a correct word matches the start and the end of a single word with a digit' => [
            ['steel' => ['normal' => ['steel%', 'st_el%'], 'reversed' => ['leets%', 'le_ts%']]],
            [['steel', '1'], ['steel 66 guide', '1'], ['steel10', '1'], ['usb3-steel', '1']],
        ];

        yield 'a short word and a word with a digit match all keywords next to a word with a typo' => [
            [
                'stel' => $stel,
                'us' => ['normal' => ['us%'], 'reversed' => []],
                'el10' => ['normal' => ['%el10%'], 'reversed' => []],
            ],
            [
                ['steel', '1', '0', '0'],
                ['steel 66 guide', '1', '0', '0'],
                ['steel10', '0', '0', '1'],
                ['stel10', '1', '0', '1'],
                ['usb3-steel', '0', '1', '0'],
                ['usb3-stel', '1', '1', '0'],
            ],
        ];
    }

    public function testFetchFindsCharactersOutsideTheBasicMultilingualPlane(): void
    {
        $this->insertKeywords(['土𠮷屋', '𠮷野', '野𠮷', 'st😀', '😀st', 'steel']);
        $loader = static::getContainer()->get(KeywordLoader::class);

        static::assertSame([['土𠮷屋', '1']], $loader->fetch(
            ['土𠮷屋' => ['normal' => ['土屋%', '土_屋%'], 'reversed' => ['屋土%', '屋_土%']]],
            Context::createDefaultContext()
        ));
        static::assertSame([['steel', '1'], ['st😀', '1'], ['😀st', '1']], $loader->fetch(
            ['st' => ['normal' => ['st%'], 'reversed' => ['ts%']]],
            Context::createDefaultContext()
        ));
        static::assertSame([['野𠮷', '1'], ['𠮷野', '1']], $loader->fetch(
            ['𠮷' => ['normal' => ['𠮷%'], 'reversed' => ['𠮷%']]],
            Context::createDefaultContext()
        ));
    }

    public function testFetchFindsCharactersOutsideTheBasicMultilingualPlaneWithEscapedPatterns(): void
    {
        $this->insertKeywords(['st😀', '😀st', 'steel', ...self::OTHER_KEYWORDS]);
        $loader = static::getContainer()->get(KeywordLoader::class);

        $expected = [['steel', '1'], ['st😀', '1'], ['😀st', '1']];

        static::assertSame($expected, $loader->fetch(
            ['\st' => ['normal' => ['\st%'], 'reversed' => ['ts%']]],
            Context::createDefaultContext()
        ));
        static::assertSame($expected, $loader->fetch(
            ['\st' => ['normal' => ['\st%'], 'reversed' => ['\ts%']]],
            Context::createDefaultContext()
        ));
    }

    public function testFetchSortsControlCharactersBeforeTheEndOfAKeyword(): void
    {
        $this->insertKeywords(['lamp', "lamp\tred", "lamp\t\tred", 'lamp red']);

        $rows = static::getContainer()->get(KeywordLoader::class)->fetch(
            ['lamp' => ['normal' => ['lamp%'], 'reversed' => ['pmal%']]],
            Context::createDefaultContext()
        );

        static::assertSame([["lamp\t\tred", '1'], ["lamp\tred", '1'], ['lamp', '1'], ['lamp red', '1']], $rows);
    }

    public function testFetchReadsEachIndexOnceForAllWords(): void
    {
        $this->insertKeywords(['steel', 'zinc steel', 'stone', ...self::OTHER_KEYWORDS]);

        $plan = [];
        $rows = (new KeywordLoader($this->createExplainingConnection($plan)))->fetch(
            [
                'steel' => ['normal' => ['steel%', 'st_el%'], 'reversed' => ['leets%', 'le_ts%']],
                'stone' => ['normal' => ['stone%'], 'reversed' => ['enots%']],
            ],
            Context::createDefaultContext()
        );

        static::assertSame([['steel', '1', '0'], ['stone', '0', '1'], ['zinc steel', '1', '0']], $rows);
        static::assertSame(
            [
                'idx.product_keyword_dictionary.typo_tolerant_keyword',
                'idx.product_keyword_dictionary.typo_tolerant_reversed',
            ],
            array_column($plan, 'key')
        );
        static::assertSame(['range', 'range'], array_column($plan, 'type'));
    }

    public function testFetchReadsOnlyTheKeywordIndexForShortWords(): void
    {
        $this->insertKeywords(['steel', 'zinc steel', 'stone', ...self::OTHER_KEYWORDS]);

        $plan = [];
        $rows = (new KeywordLoader($this->createExplainingConnection($plan)))->fetch(
            ['st' => ['normal' => ['st%'], 'reversed' => []]],
            Context::createDefaultContext()
        );

        static::assertSame([['steel', '1'], ['stone', '1']], $rows);
        static::assertSame(['uniq.language_id_keyword'], array_column($plan, 'possible_keys'), 'The hint leaves only the keyword index');
        static::assertSame(['range'], array_column($plan, 'type'));
    }

    public function testFetchIgnoresKeywordsOfOtherLanguages(): void
    {
        $this->insertKeywords(['steel'], $this->getDeDeLanguageId());

        $rows = static::getContainer()->get(KeywordLoader::class)->fetch(
            ['steel' => ['normal' => ['steel%'], 'reversed' => ['leets%']]],
            Context::createDefaultContext()
        );

        static::assertSame([], $rows);
    }

    /**
     * @param list<array<string, mixed>> $plan
     */
    private function createExplainingConnection(array &$plan): Connection&Stub
    {
        $connection = static::createStub(Connection::class);
        $connection->method('iterateNumeric')->willReturnCallback(function (string $sql, array $params) use (&$plan): \Traversable {
            $plan = $this->connection->fetchAllAssociative('EXPLAIN ' . $sql, $params);

            return $this->connection->iterateNumeric($sql, $params);
        });
        $connection->method('fetchAllNumeric')->willReturnCallback(function (string $sql, array $params) use (&$plan): array {
            $plan = $this->connection->fetchAllAssociative('EXPLAIN ' . $sql, $params);

            return $this->connection->fetchAllNumeric($sql, $params);
        });

        return $connection;
    }

    /**
     * @param list<string> $keywords
     */
    private function insertKeywords(array $keywords, string $languageId = Defaults::LANGUAGE_SYSTEM): void
    {
        foreach ($keywords as $keyword) {
            $this->connection->insert('product_keyword_dictionary', [
                'id' => Uuid::randomBytes(),
                'language_id' => Uuid::fromHexToBytes($languageId),
                'keyword' => $keyword,
            ]);
        }
    }
}
