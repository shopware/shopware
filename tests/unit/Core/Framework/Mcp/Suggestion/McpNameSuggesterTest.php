<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Suggestion;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Suggestion\McpNameSuggester;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpNameSuggester::class)]
class McpNameSuggesterTest extends TestCase
{
    /**
     * @param list<string> $names
     * @param list<string> $typoOnly
     */
    #[DataProvider('needleProvider')]
    public function testSuggestsTheNameTheCallerMeant(string $needle, array $names, array $typoOnly, ?string $expected): void
    {
        static::assertSame($expected, McpNameSuggester::suggest($needle, $names, $typoOnly));
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>, string|null}>
     */
    public static function needleProvider(): iterable
    {
        yield 'the same name regardless of case' => ['Name', ['position', 'name'], [], 'name'];
        yield 'the same name in snake case for camel case' => ['tax_rate', ['name', 'taxRate'], [], 'taxRate'];
        yield 'the same name in camel case for snake case' => ['productManufacturer', ['product', 'product_manufacturer'], [], 'product_manufacturer'];
        yield 'the singular of a plural with -ies' => ['categories', ['category'], [], 'category'];
        yield 'the singular of a plural with -es' => ['taxes', ['tax'], [], 'tax'];
        yield 'the singular of a plural with -s' => ['products', ['product'], [], 'product'];
        yield 'the last snake case segments' => ['manufacturer', ['product', 'product_manufacturer'], [], 'product_manufacturer'];
        yield 'the last camel case segments' => ['rate', ['taxRate'], [], 'taxRate'];
        yield 'the last segments before a name a typo away' => ['rate', ['name', 'taxRate'], [], 'taxRate'];
        yield 'the shortest of the names that end with the segments' => ['rate', ['shippingTaxRate', 'taxRate'], [], 'taxRate'];
        yield 'the last segments of the singular' => ['manufacturers', ['product_manufacturer'], [], 'product_manufacturer'];
        yield 'only whole segments' => ['ate', ['taxRate'], [], null];
        yield 'a typo' => ['prodcut', ['category', 'product'], [], 'product'];
        yield 'one edit for a name of three letters or less' => ['nme', ['name'], [], 'name'];
        yield 'no more than two edits for a short name' => ['type', ['name'], [], null];
        yield 'a third of the length of a long name' => ['manufacturerIdd', ['manufacturerId'], [], 'manufacturerId'];
        yield 'the first of two names equally close' => ['nam', ['name', 'nap'], [], 'name'];
        yield 'a typo-only name for the same name' => ['product_categories', ['category'], ['product_category'], 'product_category'];
        yield 'a typo-only name for a typo' => ['prodcut_category', ['category'], ['product_category'], 'product_category'];
        yield 'no typo-only name for the last segments' => ['category', ['product'], ['product_category'], null];
        yield 'no typo-only name on a tie' => ['prodct', ['product'], ['prodact'], 'product'];
        yield 'nothing close' => ['carrier_label', ['product', 'category'], [], null];
        yield 'empty' => ['  ', ['product'], [], null];
    }

    /**
     * @param list<string> $names
     * @param list<string> $typoOnly
     */
    #[DataProvider('qualifiedNeedleProvider')]
    public function testSuggestsTheNameFollowedByOneOfItsQualifiers(string $needle, array $names, array $typoOnly, ?string $expected): void
    {
        $qualifiers = [
            'tax' => ['id', 'taxRate', 'name'],
            'product' => ['id', 'name', 'price', 'manufacturerId'],
            'product_manufacturer' => ['id', 'name'],
            'product_price' => ['id', 'price'],
            'product_tag' => ['tagId'],
        ];

        static::assertSame(
            $expected,
            McpNameSuggester::suggest($needle, $names, $typoOnly, static fn (string $name): array => $qualifiers[$name] ?? []),
        );
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>, string|null}>
     */
    public static function qualifiedNeedleProvider(): iterable
    {
        yield 'a qualifier named by its last segments before a name a typo away' => ['tax_rate', ['tax', 'tax_rule'], [], 'tax'];
        yield 'a qualifier named in full' => ['product_name', ['product', 'tax'], [], 'product'];
        yield 'the plural of a qualifier' => ['tax_rates', ['tax'], [], 'tax'];
        yield 'the longest name followed by a qualifier' => ['product_manufacturer_id', ['product', 'product_manufacturer'], [], 'product_manufacturer'];
        yield 'the same name before a name followed by a qualifier' => ['product_price', ['product', 'product_price'], [], 'product_price'];
        yield 'the last segments before a name followed by a qualifier' => ['product_name', ['main_product_name', 'product'], [], 'main_product_name'];
        yield 'no qualifier of a typo-only name' => ['product_tag_tag_id', ['tax'], ['product_tag'], null];
        yield 'no name for a rest that is no qualifier' => ['tax_label', ['tax'], [], null];
    }

    #[DataProvider('keyProvider')]
    public function testTheKeyOfANameIsItsLowercaseSegments(string $name, string $expected): void
    {
        static::assertSame($expected, McpNameSuggester::key($name));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function keyProvider(): iterable
    {
        yield 'snake case stays' => ['product_manufacturer', 'product_manufacturer'];
        yield 'camel case is split' => ['taxRate', 'tax_rate'];
        yield 'an upper case abbreviation stays one segment' => ['productID', 'product_id'];
        yield 'hyphens, spaces and surrounding blanks' => [' Customer-Address group ', 'customer_address_group'];
        yield 'a digit ends a segment before an upper case letter' => ['s3Bucket', 's3_bucket'];
    }
}
