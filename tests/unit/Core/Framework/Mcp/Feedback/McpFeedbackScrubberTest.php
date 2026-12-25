<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Feedback;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Feedback\McpFeedbackScrubber;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpFeedbackScrubber::class)]
class McpFeedbackScrubberTest extends TestCase
{
    private McpFeedbackScrubber $scrubber;

    protected function setUp(): void
    {
        $this->scrubber = new McpFeedbackScrubber();
    }

    #[DataProvider('identifiersProvider')]
    public function testReplacesIdentifiers(string $input, string $expected): void
    {
        static::assertSame($expected, $this->scrubber->scrub($input, 500));
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function identifiersProvider(): \Generator
    {
        yield 'shopware id without dashes' => [
            'Product 0190a1b2c3d44e5f8a9b0c1d2e3f4a5b was not found',
            'Product [id] was not found',
        ];
        yield 'uuid with dashes in upper case' => [
            'Order 0190A1B2-C3D4-4E5F-8A9B-0C1D2E3F4A5B failed',
            'Order [id] failed',
        ];
        yield 'long hex string such as a hash' => [
            'etag deadbeefdeadbeefdeadbeef rejected',
            'etag [id] rejected',
        ];
        yield 'several ids in one sentence' => [
            'Moved 0190a1b2c3d44e5f8a9b0c1d2e3f4a5b to 0190a1b2c3d44e5f8a9b0c1d2e3f4a5c',
            'Moved [id] to [id]',
        ];
        yield 'plain email' => [
            'Customer jane.doe+shop@example.com asked',
            'Customer [email] asked',
        ];
        yield 'email with unicode local part' => [
            'Contact jörg@müller.de please',
            'Contact [email] please',
        ];
        yield 'https url with path and query' => [
            'Fetched https://shop.example.com/admin/api/product?limit=1&token=abc and failed',
            'Fetched [url] and failed',
        ];
        yield 'url with credentials' => [
            'See ftp://user:secret@files.internal:2121/a.csv now',
            'See [url] now',
        ];
        yield 'www url without scheme' => [
            'Look at www.my-shop.de/impressum for it',
            'Look at [url] for it',
        ];
        yield 'mailto link' => [
            'Write to mailto:team@example.org today',
            'Write to [url] today',
        ];
        yield 'javascript link' => [
            'Click javascript:alert(1) there',
            'Click [url] there',
        ];
        yield 'bare host name' => [
            'Connection to shop.example.com refused',
            'Connection to [host] refused',
        ];
        yield 'host with port' => [
            'Connection to my-shop.de:8443 refused',
            'Connection to [host] refused',
        ];
        yield 'localhost with port' => [
            'APP_URL localhost:8000 unreachable',
            'APP_URL [host] unreachable',
        ];
        yield 'subdomain on a country domain' => [
            'api.staging.kunde.fr answered 500',
            '[host] answered 500',
        ];
        yield 'idn host in punycode' => [
            'Host xn--mller-kva.example failed',
            'Host [host] failed',
        ];
        yield 'ipv4 address' => [
            'Request from 203.0.113.42 blocked',
            'Request from [ip] blocked',
        ];
        yield 'ipv4 address with port' => [
            'Database 10.0.0.12:3306 down',
            'Database [ip] down',
        ];
        yield 'ipv6 address' => [
            'Peer 2001:db8:85a3::8a2e:370:7334 reset',
            'Peer [ip] reset',
        ];
        yield 'ipv6 loopback' => [
            'Bound to ::1 only',
            'Bound to [ip] only',
        ];
        yield 'ipv4 mapped ipv6' => [
            'Peer ::ffff:192.0.2.128 reset',
            'Peer [ip] reset',
        ];
        yield 'link local ipv6 with zone' => [
            'Peer fe80::1%eth0 reset',
            'Peer [ip] reset',
        ];
        yield 'order number with many digits' => [
            'Order 10000234567 not found',
            'Order [number] not found',
        ];
        yield 'order and customer number of the default number ranges' => [
            'order 10023 of customer 10511 failed',
            'order [number] of customer [number] failed',
        ];
        yield 'order number with a prefix' => [
            'Order SW10023, #10024 and order-10025.',
            'Order SW[number], #[number] and order-[number].',
        ];
        yield 'five digits that only resemble a version or an error code' => [
            'Paid 10023.50 for order 1-32602',
            'Paid [number].50 for order 1-[number]',
        ];
        yield 'phone number written in groups' => [
            'Call +49 170 1234567 for it',
            'Call [number] for it',
        ];
        yield 'iban written in groups' => [
            'Pay DE89 3704 0044 0532 0130 00 now',
            'Pay [number] now',
        ];
        yield 'full width digits are folded before matching' => [
            'Order １２３４５６７８９ not found',
            'Order [number] not found',
        ];
        yield 'shopware access key without digits' => [
            'Used key SWIAQWERTYUIOPASDFGHJKLZXC and failed',
            'Used key [token] and failed',
        ];
        yield 'shopware sales channel access key' => [
            'Header sw-access-key SWSC1A2B3C4D5E6F7G8H9I0J was refused',
            'Header sw-access-key [token] was refused',
        ];
        yield 'bearer token' => [
            'Sent Authorization: Bearer abc.def-ghi_123 and failed',
            'Sent Authorization: [token] and failed',
        ];
        yield 'jwt' => [
            'Token eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.c2lnbmF0dXJl rejected',
            'Token [token] rejected',
        ];
        yield 'access key like string of letters and digits' => [
            'Key SWIAUZEXMEHKOEPYDHRVTUDQZ5 rejected',
            'Key [token] rejected',
        ];
        yield 'four part version number is taken for an ipv4 address, the report carries the real version itself' => [
            'On Shopware 6.7.11.1 it failed',
            'On Shopware [ip] it failed',
        ];
        yield 'github style mention' => [
            'Ask @octocat about it',
            'Ask [mention] about it',
        ];
        yield 'mention with letters outside ascii' => [
            'Ask @jörg and @Łukasz about it',
            'Ask [mention] and [mention] about it',
        ];
        yield 'host with an internationalised label' => [
            'Shop müller-shop.de and bäckerei-köln.de failed',
            'Shop [host] and [host] failed',
        ];
        yield 'host with an internationalised label and top-level domain' => [
            'Shops 例え.jp and пример.рф are down',
            'Shops [host] and [host] are down',
        ];
        yield 'phone number in arabic-indic digits' => [
            'Call +49 ١٥١ ٢٣٤٥٦٧٨٩ now',
            'Call [number] now',
        ];
        yield 'number in devanagari digits' => [
            'Order ०१२३४५६७८९ missing',
            'Order [number] missing',
        ];
        yield 'ipv4 address in arabic-indic digits' => [
            'IP ١٩٢.١٦٨.١.١ blocked',
            'IP [ip] blocked',
        ];
    }

    #[DataProvider('credentialValuesProvider')]
    public function testReplacesTheValuesOfKeysThatNameASecret(string $input, string $expected): void
    {
        static::assertSame($expected, $this->scrubber->scrub($input, 500));
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function credentialValuesProvider(): \Generator
    {
        yield 'key=value pairs' => [
            'Login failed: password=hunter2, client_secret=abc123 & passwd=x rejected',
            'Login failed: password=[redacted], client_secret=[redacted] & passwd=[redacted] rejected',
        ];
        yield 'quoted value with spaces' => [
            'App said api_key: "my key, part two" is invalid',
            'App said api_key: "[redacted]" is invalid',
        ];
        yield 'json object' => [
            'Body {"x-api-key": "abc def", "private_key":\'k1\', "count": 3}',
            'Body {"x-api-key": "[redacted]", "private_key":\'[redacted]\', "count": 3}',
        ];
        yield 'quote that is never closed takes the rest' => [
            'Got access_key="abc def ghi',
            'Got access_key="[redacted]"',
        ];
        yield 'header with a scheme no other rule knows takes the rest' => [
            'Sent Authorization: Digest username=jane, nonce=abc and failed',
            'Sent Authorization: [redacted]',
        ];
        yield 'cookie header' => [
            'Sent Cookie: sid=abc; theme=dark',
            'Sent Cookie: [redacted]',
        ];
        yield 'value another rule already replaced stays readable' => [
            'Sent token=Bearer abc.def-ghi_123 and Authorization: Bearer abc and failed',
            'Sent token=[token] and Authorization: [token] and failed',
        ];
        yield 'exported array with quoted keys' => [
            'Payload [\'password\' => \'hunter2\', \'user\' => \'jane\']',
            'Payload [\'password\' => \'[redacted]\', \'user\' => \'jane\']',
        ];
        yield 'printed array' => [
            'Payload Array ( [password] => hunter2 [user] => jane )',
            'Payload Array ( [password] => [redacted] [user] => jane )',
        ];
        yield 'escaped json' => [
            'Body {\\"password\\":\\"hunter2\\",\\"user\\":\\"jane\\"}',
            'Body {\\"password\\":\\"[redacted]\\",\\"user\\":\\"jane\\"}',
        ];
        yield 'unclosed quote followed by many backslashes' => [
            'Got password="' . str_repeat('\\', 400) . 'x',
            'Got password="[redacted]"',
        ];
    }

    #[DataProvider('technicalContextProvider')]
    public function testKeepsTechnicalContext(string $input): void
    {
        static::assertSame($input, $this->scrubber->scrub($input, 500));
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function technicalContextProvider(): \Generator
    {
        yield 'tool name' => ['Called shopware-entity-search with limit 25 and got an empty result'];
        yield 'error code' => ['Error invalid_arguments on filters[0].field'];
        yield 'dotted field path' => ['Sorting by product.manufacturer.name failed'];
        yield 'dotted path ending in a short top-level domain' => ['Association product.id is not readable'];
        yield 'file name' => ['Opened index.php and config.json'];
        yield 'short numbers and status codes' => ['HTTP 404 after 3 retries, page 12 of 40'];
        yield 'line numbers' => ['Exception in ProductController.php:4321, called on line 1234'];
        yield 'versions with a five-digit part' => ['Client 1.0.28790 replaced v2.1.10345.'];
        yield 'json-rpc error code' => ['MCP error -32602: Invalid params'];
        yield 'sqlstate' => ['SQLSTATE[23000]: Integrity constraint violation: 1452'];
        yield 'date' => ['Created on 2026-12-03'];
        yield 'time' => ['Failed at 12:30:45 sharp'];
        yield 'long tool name without digits' => ['Used shopware-entity-upsert-and-delete-everything first'];
        yield 'field named like a secret without a value' => ['Field customer.password is required, passwordRecoveryEnabled=true'];
    }

    public function testReplacesTheShopHostGivenAsLiteralEvenWhenNoRuleMatchesIt(): void
    {
        $text = 'Shop customer-shop failed, ask CUSTOMER-SHOP again';

        static::assertSame('Shop [redacted] failed, ask [redacted] again', $this->scrubber->scrub($text, 500, ['customer-shop']));
    }

    public function testReplacesTheShopHostInsideAUrlAsAWhole(): void
    {
        static::assertSame('Opened [url] and [url] failed', $this->scrubber->scrub('Opened https://customer-shop.example/admin/x?y=1 and https://customer-shop.example failed', 500, ['customer-shop.example']));
    }

    public function testReplacesLongerLiteralsBeforeShorterOnes(): void
    {
        static::assertSame('Value [redacted] set', $this->scrubber->scrub('Value summer-sale set', 500, ['summer', 'summer-sale']));
    }

    /**
     * @param list<string> $literals
     */
    #[DataProvider('transformedLiteralsProvider')]
    public function testReplacesLiteralsInEveryFormTheTextTakesWhileItIsScrubbed(string $input, array $literals, string $expected): void
    {
        static::assertSame($expected, $this->scrubber->scrub($input, 500, $literals));
    }

    public static function transformedLiteralsProvider(): \Generator
    {
        yield 'literal with a line break' => ["Customer Jane\nDoe not found", ["Jane\nDoe"], 'Customer [redacted] not found'];
        yield 'literal with other whitespace than the text' => ["Customer Jane \t Doe not found", ['Jane Doe'], 'Customer [redacted] not found'];
        yield 'literal with compatibility characters' => ['Customer Ｊａｎｅ Ｄｏｅ not found', ['Ｊａｎｅ Ｄｏｅ'], 'Customer [redacted] not found'];
        yield 'literal in another case outside ascii' => ['Customer JÖRG MÜLLER and élodie complained', ['Jörg Müller', 'ÉLODIE'], 'Customer [redacted] and [redacted] complained'];
        yield 'literal whose case folding is longer than the text' => ['Customer STRASSE and STRAẞE complained', ['Straße'], 'Customer [redacted] and [redacted] complained'];
        yield 'text whose case folding is longer than the literal' => ['Customer Straße complained', ['STRASSE'], 'Customer [redacted] complained'];
        yield 'match that starts inside the case folding of one character takes the whole character' => ['Customer Maßstab complained', ['SSTAB'], 'Customer Ma[redacted] complained'];
        yield 'literal with an invisible character' => ['Customer Jane Doe not found', ["Ja\u{200B}ne Doe"], 'Customer [redacted] not found'];
        yield 'literal that contains text a rule matches' => ['Customer Alice alice@example.com not found', ['Alice alice@example.com'], 'Customer [redacted] not found'];
        yield 'literal that a rule only matches together with the text around it' => ['Call Jane 0151 2345678 now', ['Jane 0151'], 'Call [redacted] [number] now'];
        yield 'literal inside a URL' => ['Opened https://shop.example/jane-doe/orders failed', ['jane-doe'], 'Opened [url] failed'];
        yield 'literal inside a long token' => ['Key ab12cd34janedoe56ef78gh90 rejected', ['janedoe'], 'Key [token] rejected'];
        yield 'literal that is only a placeholder once scrubbed leaves other matches of that rule alone' => ['Mail alice@example.com and bob@example.com', ['alice@example.com'], 'Mail [redacted] and [email]'];
        yield 'shop host whose last label a rule matches on its own' => ['Price set on acme-store.localhost failed', ['acme-store.localhost'], 'Price set on [redacted] failed'];
        yield 'subdomain of a shop host whose last label a rule matches on its own' => ['Opened music.acme-store.localhost failed', ['acme-store.localhost'], 'Opened music.[redacted] failed'];
    }

    public function testIgnoresLiteralsShorterThanThreeCharacters(): void
    {
        static::assertSame('Value 1 set to id', $this->scrubber->scrub('Value 1 set to id', 500, ['1', 'id', '']));
    }

    public function testCollapsesWhitespaceAndControlCharacters(): void
    {
        static::assertSame('a b c d', $this->scrubber->scrub("  a\n\n b\t c \x00 d  ", 500));
    }

    public function testRemovesInvisibleCharactersThatSplitATokenAndEscapeTheRules(): void
    {
        static::assertSame('Customer [email] asked', $this->scrubber->scrub("Customer jane\u{200B}.doe@exa\u{2060}mple.com asked", 500));
    }

    public function testRepairsInvalidUtf8(): void
    {
        static::assertSame('abc?def', $this->scrubber->scrub("abc\xFFdef", 500));
    }

    public function testCapsTheResultAndMarksTheCut(): void
    {
        $result = $this->scrubber->scrub('word ' . str_repeat('x', 100), 20);

        static::assertSame(20, mb_strlen($result));
        static::assertStringEndsWith('…', $result);
    }

    public function testDoesNotCutWhenTheTextFitsExactly(): void
    {
        static::assertSame('abcdefghij', $this->scrubber->scrub('abcdefghij', 10));
    }

    public function testCapsAfterScrubbingSoPlaceholdersCountAsTheirOwnLength(): void
    {
        $id = '0190a1b2c3d44e5f8a9b0c1d2e3f4a5b';

        static::assertSame('Moved [id] to [id]', $this->scrubber->scrub('Moved ' . $id . ' to ' . $id, 18));
    }

    public function testNeverLeavesHalfAnIdBehindWhenTheInputIsCutBeforeScrubbing(): void
    {
        // The input is far longer than the cap allows, so it is cut before the rules run. The id sits across
        // the cut: without cutting back to a token boundary, its first half would match no rule.
        $filler = str_repeat('a ', 120);
        $text = $filler . '0190a1b2c3d44e5f8a9b0c1d2e3f4a5b';

        $result = $this->scrubber->scrub($text, 60);

        static::assertStringNotContainsString('0190', $result);
        static::assertStringNotContainsString('0190a1b2', $result);
    }

    public function testDropsOverlongTextWithoutAnyWhitespaceBecauseItHasNoSafeCut(): void
    {
        static::assertSame('', $this->scrubber->scrub(str_repeat('0190a1b2c3d44e5f', 100), 20));
    }

    public function testIsIdempotent(): void
    {
        $text = 'Customer jane@example.com on https://shop.example.com saw 0190a1b2c3d44e5f8a9b0c1d2e3f4a5b from 203.0.113.42, call +49 170 1234567';

        $once = $this->scrubber->scrub($text, 500);

        static::assertSame($once, $this->scrubber->scrub($once, 500));
    }

    public function testRemovesEverythingAtOnceFromARealisticReport(): void
    {
        $text = 'Updating product 0190a1b2c3d44e5f8a9b0c1d2e3f4a5b for jane@example.com via https://shop.example.com/api failed on 203.0.113.42 (order 10000234567), ask @octocat';

        static::assertSame(
            'Updating product [id] for [email] via [url] failed on [ip] (order [number]), ask [mention]',
            $this->scrubber->scrub($text, 500),
        );
    }

    public function testParameterNamesKeepNamesAndDropValues(): void
    {
        $names = $this->scrubber->parameterNames([
            'productId' => '0190a1b2c3d44e5f8a9b0c1d2e3f4a5b',
            'email' => 'jane@example.com',
            'limit' => 25,
        ], 10, 64);

        static::assertSame(['productId', 'email', 'limit'], $names);
    }

    public function testParameterNamesSkipEntriesWithoutAName(): void
    {
        static::assertSame(['productId'], $this->scrubber->parameterNames(['Jörg Müller', 'productId' => 'x'], 10, 64));
    }

    public function testParameterNamesAreScrubbedCappedAndLimited(): void
    {
        $names = $this->scrubber->parameterNames([
            '0190a1b2c3d44e5f8a9b0c1d2e3f4a5b' => 'x',
            'averyveryverylongparametername' => 'x',
            'third' => 'x',
        ], 2, 10);

        static::assertSame(['[id]', 'averyvery…'], $names);
    }

    public function testParameterValuesAreTheScalarsOfTheParameters(): void
    {
        static::assertSame(
            ['abc', '5', '1.5', 'nested', 'Alice Smith', '7'],
            $this->scrubber->parameterValues(['a' => 'abc', 'b' => 5, 'c' => 1.5, 'd' => ['nested'], 'e' => null, 'f' => true, 'g' => ['payload' => ['name' => 'Alice Smith', 'qty' => 7]]]),
        );
    }

    public function testParameterValuesIncludeEntriesWithoutAName(): void
    {
        static::assertSame(['Jörg Müller'], $this->scrubber->parameterValues(['Jörg Müller']));
    }
}
