<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework\DataAbstractionLayer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchTokenizer;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ElasticsearchTokenizer::class)]
class ElasticsearchTokenizerTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('tokenizeCases')]
    public function testTokenize(string $term, ?int $minLength, array $expected): void
    {
        $tokenizer = new ElasticsearchTokenizer();

        static::assertSame($expected, $tokenizer->tokenize($term, $minLength));
    }

    #[DataProvider('punctuationAroundWordsCases')]
    public function testStripPunctuationAroundWords(string $term, string $expected): void
    {
        static::assertSame($expected, ElasticsearchTokenizer::stripPunctuationAroundWords($term));
    }

    public function testStripPunctuationAroundWordsScansLongPunctuationOnce(): void
    {
        $word = 'ab' . str_repeat('!', 1000) . 'cd';
        $backtrackLimit = (string) ini_set('pcre.backtrack_limit', '500');

        try {
            static::assertSame($word . ' ef', ElasticsearchTokenizer::stripPunctuationAroundWords($word . ' (ef)'));
        } finally {
            ini_set('pcre.backtrack_limit', $backtrackLimit);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function punctuationAroundWordsCases(): iterable
    {
        yield 'punctuation and brackets around words' => ['LG G6, (OLED) 83-inch!', 'LG G6 OLED 83-inch'];
        yield 'quotes and backslash around words' => ['"rot" \shirt', 'rot shirt'];
        yield 'symbols around words stay' => ['5€ C# 100% s9+', '5€ C# 100% s9+'];
        yield 'punctuation inside a word stays' => ['3,3mm g6/g7 ab(12)cd', '3,3mm g6/g7 ab(12)cd'];
        yield 'punctuation after a lone digit stays' => ['iPad Air 5. Generation, 64GB', 'iPad Air 5. Generation 64GB'];
        yield 'inch marks after a number stay' => ['LG G6", 24" Monitor, 15,6\'\' Laptop', 'LG G6 24" Monitor 15,6\'\' Laptop'];
        yield 'inch marks after a fraction stay' => ['Schlauch PrimoFlex® 3/4" - 25 m, 1 1/4", ½" "1/2"', 'Schlauch PrimoFlex® 3/4" - 25 m 1 1/4" ½" 1/2'];
        yield 'typographic and full-width punctuation around words' => ['„LG G6“ «OLED» g6… g6* g6，', 'LG G6 OLED g6 g6 g6'];
        yield 'typographic inch marks after a number stay' => ['„Monitor 24“ 27” 10’', 'Monitor 24“ 27” 10’'];
        yield 'dot or comma before a digit stays' => ['Kabel .5 mm ,75 (.5)', 'Kabel .5 mm ,75 .5'];
    }

    /**
     * @return iterable<string, array{string, ?int, list<string>}>
     */
    public static function tokenizeCases(): iterable
    {
        yield 'whitespace split, lowercased' => [
            'Bohrcraft DIN340',
            null,
            ['bohrcraft', 'din340'],
        ];

        yield 'comma is preserved (analyzer chain handles it)' => [
            'Bohrcraft 5,5',
            null,
            ['bohrcraft', '5,5'],
        ];

        yield 'slash and hyphen preserved on the search side' => [
            'M8x20 HSS-G size/M',
            null,
            ['m8x20', 'hss-g', 'size/m'],
        ];

        yield 'pure punctuation is rejected' => [
            '&%$',
            null,
            [],
        ];

        yield 'mixed punctuation and alphanumerics keeps the alnum-bearing token only' => [
            'foo --- bar',
            null,
            ['foo', 'bar'],
        ];

        yield 'tokens shorter than min length are dropped' => [
            'a bb ccc',
            2,
            ['bb', 'ccc'],
        ];

        yield 'duplicates are collapsed' => [
            'foo Foo FOO bar',
            null,
            ['foo', 'bar'],
        ];

        yield 'empty input yields empty list' => [
            '   ',
            null,
            [],
        ];

        yield 'unicode letters survive' => [
            'Größe 10',
            null,
            ['größe', '10'],
        ];

        yield 'brackets around a word are stripped' => [
            'tennis (cap [shoe] <sock \bag',
            null,
            ['tennis', 'cap', 'shoe', 'sock', 'bag'],
        ];

        yield 'brackets inside a word are preserved' => [
            'AB(12)CD',
            null,
            ['ab(12)cd'],
        ];

        yield 'brackets do not count towards the min length' => [
            'shirt (m',
            null,
            ['shirt'],
        ];

        yield 'default min length matches AbstractTokenFilter default (2)' => [
            'a 10',
            null,
            ['10'],
        ];
    }
}
