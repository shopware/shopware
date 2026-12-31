<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\SearchKeyword;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductSearchConfig\ProductSearchConfigCollection;
use Shopware\Core\Content\Product\SearchKeyword\ProductSearchTermInterpreter;
use Shopware\Core\Content\Product\SearchKeyword\ProductSearchTermInterpreterInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\SearchPattern;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\SearchTerm;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Util\ArrayNormalizer;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('inventory')]
class ProductSearchTermInterpreterTest extends TestCase
{
    use IntegrationTestBehaviour;

    private Connection $connection;

    private ProductSearchTermInterpreterInterface $interpreter;

    /**
     * @var EntityRepository<ProductSearchConfigCollection>
     */
    private EntityRepository $productSearchConfigRepository;

    private string $productSearchConfigId;

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->interpreter = static::getContainer()->get(ProductSearchTermInterpreter::class);

        $this->productSearchConfigRepository = static::getContainer()->get('product_search_config.repository');
        $this->productSearchConfigId = $this->getProductSearchConfigId();

        $this->setupKeywords();
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function testMatching(string $term, array $expected): void
    {
        $context = Context::createDefaultContext();

        $matches = $this->interpreter->interpret($term, $context);

        $keywords = array_map(static fn (SearchTerm $term): string => $term->getTerm(), $matches->getTerms());

        static::assertEqualsCanonicalizing(array_values($expected), array_values($keywords));
    }

    public function testNumericInputIsNotMatchingWithInfixPlaceholders(): void
    {
        $context = Context::createDefaultContext();

        $matches = $this->interpreter->interpret('1000', $context);

        $keywords = array_map(static fn (SearchTerm $term): string => $term->getTerm(), $matches->getTerms());

        static::assertNotContains('10100', $keywords);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('casesWithTokenFilter')]
    public function testMatchingWithTokenFilter(string $term, array $expected): void
    {
        $context = Context::createDefaultContext();

        $matches = $this->interpreter->interpret($term, $context);

        $keywords = array_map(static fn (SearchTerm $term): string => $term->getTerm(), $matches->getTerms());

        static::assertEqualsCanonicalizing(array_values($expected), array_values($keywords));
    }

    /**
     * @param list<list<string>> $expected
     */
    #[DataProvider('caseWithFetchingTokenTerms')]
    public function testMatchingTokenTerms(string $term, array $expected): void
    {
        $context = Context::createDefaultContext();

        $tokenTerms = $this->interpreter->interpret($term, $context)->getTokenTerms();

        static::assertCount(\count($expected), $tokenTerms);
        foreach ($tokenTerms as $index => $tokenTerm) {
            static::assertEqualsCanonicalizing(array_values($expected[$index]), array_values($tokenTerm));
        }
    }

    #[DataProvider('caseWithMatchingBooleanCause')]
    public function testMatchingBooleanClause(bool $andLogic, string $expected): void
    {
        $context = Context::createDefaultContext();

        $this->productSearchConfigRepository->update([
            ['id' => $this->productSearchConfigId, 'andLogic' => $andLogic],
        ], $context);

        $matches = $this->interpreter->interpret('Random terms', $context);

        $booleanClause = $matches->getBooleanClause();

        static::assertSame($expected, $booleanClause);
    }

    #[DataProvider('caseWithMatchingSearchPatternTermLength')]
    public function testMatchingSearchPatternTermLength(bool $andLogic, string $words, int $expectedCount): void
    {
        $context = Context::createDefaultContext();

        $this->productSearchConfigRepository->update([
            ['id' => $this->productSearchConfigId, 'andLogic' => $andLogic],
        ], $context);

        $matches = $this->interpreter->interpret($words, $context);
        $terms = array_map(static fn (SearchTerm $term): string => $term->getTerm(), $matches->getTerms());

        if (!$andLogic) {
            $flatterTerms = ArrayNormalizer::flatten($matches->getTokenTerms());

            static::assertLessThanOrEqual(\count($flatterTerms), \count($terms));
            static::assertCount($expectedCount, $terms);

            return;
        }

        static::assertCount($expectedCount, $terms);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('termScoring')]
    public function testTermScoring(string $term, array $expected): void
    {
        $context = Context::createDefaultContext();

        $matches = $this->interpreter->interpret($term, $context);
        $terms = array_map(static fn (SearchTerm $term): string => $term->getTerm(), $matches->getTerms());

        static::assertSame($expected, \array_slice($terms, 0, \count($expected)));
    }

    /**
     * @return array<array{0: string, 1: list<string>}>
     */
    public static function cases(): array
    {
        return [
            [
                'zeichn',
                ['zeichnet', 'zeichen', 'zweichnet'],
            ],
            [
                'zeichent',
                ['ausgezeichnet', 'gezeichnet', 'zeichnet'],
            ],
            [
                'Büronetz',
                ['büronetzwerk'],
            ],
            [
                '1000',
                ['10000', '10001', '10002', '10007'],
            ],
            [
                '9000',
                ['SW-9000'],
            ],
            'a word does not match product numbers through typo tolerance' => [
                'saw',
                [],
            ],
            'the start of a product number matches' => [
                'sw',
                ['SW-9000'],
            ],
            'a short word does not match keywords that end with it backwards' => [
                'ge',
                ['gezeichnet', 'Gelber Sessel', 'Gelber Camping Sessel'],
            ],
            'test it uses only first 8 keywords' => [
                '10',
                ['10', '100', '101', '102', '103', '10000', '10001', '10002'],
            ],
        ];
    }

    /**
     * @return array<array{0: string, 1: list<string>}>
     */
    public static function casesWithTokenFilter(): array
    {
        return [
            [
                'zeichn',
                ['zeichnet', 'zeichen', 'zweichnet'],
            ],
            [
                'zeichent',
                ['ausgezeichnet', 'gezeichnet', 'zeichnet'],
            ],
            [
                'Büronetz',
                ['büronetzwerk'],
            ],
            [
                '1000',
                ['10000', '10001', '10002', '10007'],
            ],
            [
                '1',
                [],
            ],
            [
                'between against in on',
                [],
            ],
            [
                'between against on in coffee bike',
                ['betweencoffee', 'betweenbike'],
            ],
        ];
    }

    /**
     * @return array<array{0: string, 1: list<list<string>>}>
     */
    public static function caseWithFetchingTokenTerms(): array
    {
        return [
            [
                'zeichn zeichent Büronetz',
                [
                    ['zeichnet', 'zeichen', 'zweichnet'],
                    ['ausgezeichnet', 'gezeichnet', 'zeichnet'],
                    ['büronetzwerk'],
                ],
            ],
            [
                'Büronetz 1000',
                [
                    ['büronetzwerk'],
                    ['10000', '10001', '10002', '10007'],
                ],
            ],
            [
                'Büronetz',
                [
                    ['büronetzwerk'],
                ],
            ],
            [
                'Büronetz 1',
                [
                    ['büronetzwerk'],
                ],
            ],
            [
                'against 1',
                [],
            ],
            [
                '2 1',
                [],
            ],
            [
                'zeichn zeichn',
                [
                    ['zeichnet', 'zeichen', 'zweichnet'],
                ],
            ],
            [
                '@##@$^zeichn$@#$#@ {}|=-!@#@!#zeichent[]-/\}{ ?"Büronetz?"',
                [
                    ['zeichnet', 'zeichen', 'zweichnet'],
                    ['ausgezeichnet', 'gezeichnet', 'zeichnet'],
                    ['büronetzwerk'],
                ],
            ],
            [
                '³²¼¼³¬½{¬]Büronetz³²¼¼³¬½{¬] ³²¼¼³¬½{¬]1000³²¼¼³¬½{¬]',
                [
                    ['büronetzwerk'],
                    ['10000', '10001', '10002', '10007'],
                ],
            ],
            [
                '¯\_(๑❛ᴗ❛๑)_/¯zeichn$¯\_(๑❛ᴗ❛๑)_/¯ ʚ(´◡`)zeichent(´◡`)ɞ ʚ(´◡`)Büronetz¯\_(๑❛ᴗ❛๑)_/¯',
                [
                    ['zeichnet', 'zeichen', 'zweichnet'],
                    ['ausgezeichnet', 'gezeichnet', 'zeichnet'],
                    ['büronetzwerk'],
                ],
            ],
            [
                '(๑★ .̫ ★๑)Büronet（★￣∀￣★） (̂ ˃̥̥̥ ˑ̫ ˂̥̥̥ )̂1000(*＾v＾*)',
                [
                    ['büronetzwerk'],
                    ['10000', '10001', '10002', '10007'],
                ],
            ],
            [
                '‰€€Büronet¥Æ ‡‡1000††',
                [
                    ['büronetzwerk'],
                    ['10000', '10001', '10002', '10007'],
                ],
            ],
        ];
    }

    /**
     * @return array<array{0: bool, 1: string}>
     */
    public static function caseWithMatchingBooleanCause(): array
    {
        return [
            [
                true,
                SearchPattern::BOOLEAN_CLAUSE_AND,
            ],
            [
                false,
                SearchPattern::BOOLEAN_CLAUSE_OR,
            ],
        ];
    }

    /**
     * @return array<array{bool, string, int}>
     */
    public static function caseWithMatchingSearchPatternTermLength(): array
    {
        return [
            [
                true,
                'zeichn zeichent Büronetz 1000',
                8,
            ],
            [
                true,
                'zeichn zeichent 1000',
                8,
            ],
            [
                true,
                'zeichn 1 2',
                3,
            ],
            [
                true,
                '1 2',
                0,
            ],
            [
                true,
                'again 2',
                0,
            ],
            [
                false,
                'zeichn zeichent Büronetz 1000',
                8,
            ],
            [
                false,
                'zeichn zeichent 1000',
                8,
            ],
            [
                false,
                'zeichn 1 2',
                3,
            ],
            [
                false,
                '1 2',
                0,
            ],
            [
                false,
                'again 2',
                0,
            ],
        ];
    }

    /**
     * @return array<array{0: string, 1: list<string>}>
     */
    public static function termScoring(): array
    {
        return [
            [
                'Sessel',
                [
                    'Sessel',
                ],
            ],
            [
                'Gelber Sessel',
                [
                    'Gelber Sessel',
                    'Gelber Camping Sessel',
                    'Klappbarer gelber Camping Sessel',
                    'Klappbarer gelber Sessel',
                ],
            ],
            [
                'Klappbarer Camping Sessel',
                [
                    'Klappbarer Camping Sessel',
                    'Klappbarer blauer Camping Sessel',
                    'Klappbarer gelber Camping Sessel',
                    'Klappbarer roter Camping Sessel',
                ],
            ],
        ];
    }

    private function setupKeywords(): void
    {
        $keywords = [
            'zeichnet',
            'zweichnet',
            'ausgezeichnet',
            'verkehrzeichennetzwerk',
            'gezeichnet',
            'zeichen',
            'zweideutige',
            'zweier',
            'zweite',
            'zweiteilig',
            'zweiten',
            'zweites',
            'zweiweg',
            'zweifellos',
            'büronetzwerk',
            'heimnetzwerk',
            'netzwerk',
            'netzwerkadapter',
            'netzwerkbuchse',
            'netzwerkcontroller',
            'netzwerkdrucker',
            'netzwerke',
            'netzwerken',
            'netzwerkinfrastruktur',
            'netzwerkkabel',
            'netzwerkkabels',
            'netzwerkkarte',
            'netzwerklösung',
            'netzwerkschnittstelle',
            'netzwerkschnittstellen',
            'netzwerkspeicher',
            'netzwerkspeicherlösung',
            'netzwerkspieler',
            'schwarzweiß',
            'netzwerkprotokolle',
            'SW-9000',
            '10100',
            '10000',
            '10001',
            '10002',
            '10007',
            '10',
            '100',
            '101',
            '102',
            '103',
            '2',
            '3',
            'between',
            'against',
            'betweencoffee',
            'betweenbike',
            'Sessel',
            'Roter Camping Sessel',
            'Klappbarer roter Sessel',
            'Roter Sessel',
            'Klappbarer roter Camping Sessel',
            'Gelber Camping Sessel',
            'Klappbarer gelber Sessel',
            'Gelber Sessel',
            'Klappbarer gelber Camping Sessel',
            'Blauer Camping Sessel',
            'Klappbarer blauer Sessel',
            'Blauer Sessel',
            'Klappbarer blauer Camping Sessel',
            'Camping Sessel',
            'Klappbarer Camping Sessel',
        ];

        $languageId = Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM);

        foreach ($keywords as $keyword) {
            $this->connection->insert('product_keyword_dictionary', [
                'id' => Uuid::randomBytes(),
                'keyword' => $keyword,
                'language_id' => $languageId,
            ]);
        }
    }

    private function getProductSearchConfigId(): string
    {
        $criteria = new Criteria();
        $criteria->addFilter(
            new EqualsFilter('languageId', Defaults::LANGUAGE_SYSTEM)
        );

        $id = $this->productSearchConfigRepository->searchIds($criteria, Context::createDefaultContext())->firstId();
        static::assertNotNull($id);

        return $id;
    }
}
