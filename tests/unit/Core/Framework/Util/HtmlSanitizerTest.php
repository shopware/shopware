<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Util;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\HtmlPurifierConfigProvider;
use Shopware\Core\Framework\Util\HtmlSanitizer;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\Framework\Util\NullRawDefinitionHtmlPurifierConfig;
use Shopware\Core\Test\Stub\Framework\Util\StaticHtmlPurifierConfigProvider;

/**
 * @internal
 *
 * @phpstan-import-type SetsArray from HtmlSanitizer
 */
#[Package('framework')]
#[CoversClass(HtmlSanitizer::class)]
class HtmlSanitizerTest extends TestCase
{
    private const URI_OPTIONS = ['img' => ['src', 'alt']];

    /**
     * @var SetsArray
     */
    private array $sets;

    /**
     * @var array<string, array{sets?: list<string>|null}>
     */
    private array $fieldSets;

    protected function setUp(): void
    {
        $this->sets = $this->getDefaultSets();
        $this->fieldSets = $this->getDefaultFieldsSets();
    }

    #[TestDox('Honors the enabled flag: disabled returns input untouched, enabled strips invalid tags')]
    #[DataProvider('enabledFlagProvider')]
    public function testHonorsEnabledFlag(bool $enabled, string $expected): void
    {
        $sanitizer = new HtmlSanitizer(cacheEnabled: false, sets: $this->sets, fieldSets: $this->fieldSets, enabled: $enabled);

        static::assertSame($expected, $sanitizer->sanitize('<invalid-tag>Lorem Ipsum dolor sit amet</invalid-tag>', null));
    }

    /**
     * @param list<array{tag: string, type: string, contents: string, attr_collections: list<string>, attributes: list<string>}>|null $customTags
     */
    #[TestDox('Registered custom tags and attributes survive purification; unregistered ones are stripped')]
    #[DataProvider('customTagsProvider')]
    public function testRegisteredCustomElementsSurvivePurification(string $input, ?array $customTags, string $expected): void
    {
        $sets = $this->sets;

        if ($customTags !== null) {
            $sets['basic']['custom_tags'] = $customTags;
        }

        $sanitizer = new HtmlSanitizer(cacheEnabled: false, sets: $sets, fieldSets: $this->fieldSets);

        static::assertSame($expected, $sanitizer->sanitize($input, null));
    }

    #[TestDox('Applies the configured cache dir as Cache.SerializerPath on the purifier config')]
    public function testAppliesCacheSerializerPathWhenCacheDirIsProvided(): void
    {
        $cacheDir = '/virtual/html-sanitizer-cache';
        $config = \HTMLPurifier_Config::createDefault();

        $sanitizer = new HtmlSanitizer(
            cacheDir: $cacheDir,
            cacheEnabled: false,
            sets: $this->sets,
            fieldSets: $this->fieldSets,
            configProvider: new StaticHtmlPurifierConfigProvider($config),
        );

        $sanitizer->sanitize('<b>bold</b>');

        static::assertSame($cacheDir, $config->get('Cache.SerializerPath'));
    }

    #[TestDox('Leaves Cache.SerializerPath at its HTMLPurifier default when no cache dir is configured')]
    public function testDoesNotApplyCacheSerializerPathWhenCacheDirIsEmpty(): void
    {
        $config = \HTMLPurifier_Config::createDefault();

        $sanitizer = new HtmlSanitizer(
            cacheEnabled: false,
            sets: $this->sets,
            fieldSets: $this->fieldSets,
            configProvider: new StaticHtmlPurifierConfigProvider($config),
        );

        $sanitizer->sanitize('<b>bold</b>');

        static::assertNull($config->get('Cache.SerializerPath'));
    }

    #[TestDox('Returns the base config (input untouched) when HTMLPurifier raw HTML definition is unavailable')]
    public function testReturnsBaseConfigWhenRawHtmlDefinitionIsUnavailable(): void
    {
        $stubConfig = new NullRawDefinitionHtmlPurifierConfig();

        $sanitizer = new HtmlSanitizer(
            cacheEnabled: false,
            sets: $this->sets,
            fieldSets: $this->fieldSets,
            configProvider: new StaticHtmlPurifierConfigProvider($stubConfig),
        );

        $result = $sanitizer->sanitize('<b>bold</b>', null);

        static::assertSame(1, $stubConfig->rawDefinitionCalls);
        static::assertSame('<b>bold</b>', $result);
    }

    #[TestDox('Field-set-specific config limits allowed attributes to those declared in the combined sets')]
    #[DataProvider('fieldSetConfigProvider')]
    public function testFieldSetConfigLimitsAllowedAttributes(string $input, string $expected): void
    {
        $sanitizer = new HtmlSanitizer(cacheEnabled: false, sets: $this->sets, fieldSets: $this->fieldSets);

        static::assertSame($expected, $sanitizer->sanitize($input, null, false, 'test.bootstrap'));
    }

    #[TestDox('Adds noreferrer and noopener only to links that open a new browsing context')]
    #[DataProvider('linkTargetRelProvider')]
    public function testAddsNewBrowsingContextRelsOnlyToNewWindowLinks(string $input, ?string $field, string $expected): void
    {
        $sanitizer = new HtmlSanitizer(cacheEnabled: false, sets: $this->sets, fieldSets: $this->fieldSets);

        static::assertSame($expected, $sanitizer->sanitize($input, null, false, $field));
    }

    /**
     * @param list<string> $disabledOptions
     */
    #[TestDox('A set can turn off the noreferrer or noopener rel of new-window links')]
    #[DataProvider('linkTargetRelOptionProvider')]
    public function testHonorsDisabledLinkTargetRelOptionsOfASet(array $disabledOptions, string $expected): void
    {
        $sets = $this->sets;

        foreach ($disabledOptions as $option) {
            $sets['basic']['options'][$option] = false;
        }

        $sanitizer = new HtmlSanitizer(cacheEnabled: false, sets: $sets, fieldSets: $this->fieldSets);

        static::assertSame(
            $expected,
            $sanitizer->sanitize('<a target="_blank" href="https://example.com">New</a> <a target="_self" href="/detail">Same</a>', null)
        );
    }

    #[TestDox('Decodes single-encoded entities but never turns escaped text into markup')]
    #[DataProvider('entityProvider')]
    public function testHandlesHtmlEntities(string $input, string $expected): void
    {
        $sanitizer = new HtmlSanitizer(cacheEnabled: false, sets: $this->sets, fieldSets: $this->fieldSets);

        static::assertSame($expected, $sanitizer->sanitize($input));
        static::assertSame($expected, $sanitizer->sanitize($expected), 'Sanitizing the output again, e.g. on render, must not change it');
    }

    #[TestDox('Keeps double-encoded entities as text, the sender has to send single-encoded HTML')]
    #[DataProvider('doubleEncodedEntityProvider')]
    public function testKeepsDoubleEncodedEntitiesAsText(string $input, string $repairedBefore68, string $expected): void
    {
        $sanitizer = new HtmlSanitizer(cacheEnabled: false, sets: $this->sets, fieldSets: $this->fieldSets);

        static::assertSame($expected, $sanitizer->sanitize($input));
        static::assertSame($expected, $sanitizer->sanitize($expected), 'Sanitizing the output again, e.g. on render, must not change it');
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed together with the repair of double-encoded entities
     */
    #[TestDox('Without 6.8 behaviour, entity handling is the same')]
    #[DataProvider('entityProvider')]
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testHandlesHtmlEntitiesWithoutMajor(string $input, string $expected): void
    {
        $sanitizer = new HtmlSanitizer(cacheEnabled: false, sets: $this->sets, fieldSets: $this->fieldSets);

        static::assertSame($expected, $sanitizer->sanitize($input));
        static::assertSame($expected, $sanitizer->sanitize($expected), 'Sanitizing the output again, e.g. on render, must not change it');
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed together with the repair of double-encoded entities
     */
    #[TestDox('Without 6.8 behaviour, repairs double-encoded entities but never into markup')]
    #[DataProvider('doubleEncodedEntityProvider')]
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testRepairsDoubleEncodedEntities(string $input, string $expected, string $keptAsTextSince68): void
    {
        $sanitizer = new HtmlSanitizer(cacheEnabled: false, sets: $this->sets, fieldSets: $this->fieldSets);

        static::assertSame($expected, $sanitizer->sanitize($input));
        static::assertSame($expected, $sanitizer->sanitize($expected), 'Sanitizing the output again, e.g. on render, must not change it');
    }

    #[TestDox('Keeps double-encoded entities in URI attributes as text, so they never complete a javascript: URI')]
    #[DataProvider('doubleEncodedUriProvider')]
    public function testKeepsDoubleEncodedEntitiesInUriAttributesAsText(string $input, string $repairedBefore68, string $expected): void
    {
        $sanitizer = new HtmlSanitizer(cacheEnabled: false, sets: $this->sets, fieldSets: $this->fieldSets);

        $this->assertSanitizesRepeatedlyTo($sanitizer, $input, $expected, self::URI_OPTIONS);
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed together with the repair of double-encoded entities
     */
    #[TestDox('Without 6.8 behaviour, repairing double-encoded entities in URI attributes never completes a javascript: URI')]
    #[DataProvider('doubleEncodedUriProvider')]
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testRepairsDoubleEncodedEntitiesInUriAttributesWithoutJavascriptUri(string $input, string $expected, string $keptAsTextSince68): void
    {
        $sanitizer = new HtmlSanitizer(cacheEnabled: false, sets: $this->sets, fieldSets: $this->fieldSets);

        $this->assertSanitizesRepeatedlyTo($sanitizer, $input, $expected, self::URI_OPTIONS);
    }

    /**
     * `&#38;` is not matched by the repair, so HTMLPurifier re-escapes it to `&amp;`, which the next pass collapses again.
     *
     * @deprecated tag:v6.8.0 - Will be removed together with the repair of double-encoded entities
     */
    #[TestDox('Without 6.8 behaviour, each pass peels one encoding layer of "&#38;lt;" but the result stays escaped')]
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testRepeatedRepairPeelsOneLayerButStaysEscaped(): void
    {
        $sanitizer = new HtmlSanitizer(cacheEnabled: false, sets: $this->sets, fieldSets: $this->fieldSets);

        $first = $sanitizer->sanitize('&#38;lt;script&#38;gt;alert(1)&#38;lt;/script&#38;gt;');
        static::assertSame('&amp;lt;script&amp;gt;alert(1)&amp;lt;/script&amp;gt;', $first);

        $second = $sanitizer->sanitize($first);
        static::assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', $second);

        static::assertSame($second, $sanitizer->sanitize($second));
    }

    #[TestDox('Sanitizing "&#38;lt;" repeatedly keeps it as the same escaped text')]
    public function testRepeatedSanitizingKeepsNumericallyEncodedAmpersandAsText(): void
    {
        $sanitizer = new HtmlSanitizer(cacheEnabled: false, sets: $this->sets, fieldSets: $this->fieldSets);

        $expected = '&amp;lt;script&amp;gt;alert(1)&amp;lt;/script&amp;gt;';

        $this->assertSanitizesRepeatedlyTo($sanitizer, '&#38;lt;script&#38;gt;alert(1)&#38;lt;/script&#38;gt;', $expected);
    }

    #[TestDox('Strips markup while keeping a lone "<", entities and line endings verbatim')]
    #[DataProvider('stripTagsProvider')]
    public function testStripTags(string $input, string $expected): void
    {
        $sanitizer = new HtmlSanitizer(cacheEnabled: false, sets: $this->sets, fieldSets: $this->fieldSets);

        static::assertSame($expected, $sanitizer->stripTags($input));
    }

    #[TestDox('Strips tags even when sanitizing is disabled, because plain text fields must never carry markup')]
    public function testStripTagsIgnoresTheEnabledFlag(): void
    {
        $sanitizer = new HtmlSanitizer(cacheEnabled: false, sets: $this->sets, fieldSets: $this->fieldSets, enabled: false);

        static::assertSame('x', $sanitizer->stripTags('<b>x</b>'));
    }

    #[TestDox('Bypasses HTMLPurifier for safe plain text under default sets without changing output')]
    #[DataProvider('safePlainTextProvider')]
    public function testSafePlainTextBypassesHtmlPurifier(string $input): void
    {
        $configProvider = $this->createMock(HtmlPurifierConfigProvider::class);
        $configProvider->method('allowsPlainTextBypass')->willReturn(true);
        $configProvider->expects($this->never())->method('getConfig');

        $sanitizer = new HtmlSanitizer(
            cacheEnabled: false,
            sets: $this->sets,
            fieldSets: $this->fieldSets,
            configProvider: $configProvider,
        );

        static::assertSame($input, $sanitizer->sanitize($input));
        static::assertSame($input, $sanitizer->sanitize($input, ['b' => []], override: true));
        static::assertSame($input, $sanitizer->sanitize($input, field: 'test.bootstrap'));
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function safePlainTextProvider(): \Generator
    {
        yield 'empty string' => [''];
        yield 'plain ASCII' => ['Details'];
        yield 'ASCII punctuation and quotes' => ['Please fill in "this" field (100% required).'];
        yield 'UTF-8 umlauts and currency' => ['Luxuriöser Herrenmantel in Grau — 99,99 €'];
        yield 'emoji and non-breaking space' => ["5\u{00A0}stars 🎉"];
        yield 'tabs and spaces' => ["  col1\tcol2  "];
    }

    #[TestDox('Runs HTMLPurifier whenever input contains markup, entities, CR, control characters, or invalid UTF-8')]
    #[DataProvider('unsafePlainTextProvider')]
    public function testUnsafeOrTransformableTextRunsThroughHtmlPurifier(string $input, string $expected): void
    {
        $sanitizer = new HtmlSanitizer(cacheEnabled: false, sets: $this->sets, fieldSets: $this->fieldSets);

        static::assertSame($expected, $sanitizer->sanitize($input));
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function unsafePlainTextProvider(): \Generator
    {
        yield 'HTML with disallowed script tag' => ['<script>alert(1)</script><b>bold</b>', '<b>bold</b>'];
        yield 'lone less-than' => ['a < b', 'a &lt; b'];
        yield 'lone greater-than' => ['5 > 3', '5 &gt; 3'];
        yield 'lone ampersand' => ['Tom & Jerry', 'Tom &amp; Jerry'];
        yield 'CRLF newline normalization' => ["line1\r\nline2", "line1\nline2"];
        yield 'bare CR normalization' => ["line1\rline2", "line1\nline2"];
        yield 'NUL control char stripped' => ["a\x00b", 'ab'];
        yield 'DEL control char stripped' => ["a\x7fb", 'ab'];
        yield 'C1 control char stripped' => ["a\u{0085}b", 'ab'];
        yield 'Unicode non-character U+FFFE stripped' => ["a\u{FFFE}b", 'ab'];
        yield 'Unicode non-character U+FFFF stripped' => ["a\u{FFFF}b", 'ab'];
        yield 'invalid UTF-8 byte stripped' => ["a\xFFb", 'ab'];
    }

    #[TestDox('Does not bypass HTMLPurifier when an active set configures text-transforming options')]
    public function testDoesNotBypassWhenSetHasTextTransformingOptions(): void
    {
        $sets = $this->sets;
        $sets['autop'] = ['options' => ['AutoFormat.AutoParagraph' => true]];

        $sanitizer = new HtmlSanitizer(
            cacheEnabled: false,
            sets: $sets,
            fieldSets: ['test.autop' => ['sets' => ['basic', 'autop']]],
        );

        static::assertSame('<p>hello</p>', $sanitizer->sanitize('hello', field: 'test.autop'));
    }

    #[TestDox('Does not bypass HTMLPurifier when a custom HtmlPurifierConfigProvider is injected')]
    public function testDoesNotBypassWhenCustomConfigProviderIsInjected(): void
    {
        $config = \HTMLPurifier_Config::createDefault();
        $config->set('AutoFormat.AutoParagraph', true);

        $sanitizer = new HtmlSanitizer(
            cacheEnabled: false,
            sets: $this->sets,
            fieldSets: $this->fieldSets,
            configProvider: new StaticHtmlPurifierConfigProvider($config),
        );

        static::assertSame('<p>plain text</p>', $sanitizer->sanitize('plain text'));
    }

    public static function stripTagsProvider(): \Generator
    {
        yield 'a "<" followed by a digit is text, not a tag' => [
            'I <3 Kisses',
            'I <3 Kisses',
        ];

        yield 'a "<" surrounded by spaces stays a comparison operator' => [
            'a < b > c',
            'a < b > c',
        ];

        yield 'a stray ">" is kept' => [
            '5 > 3',
            '5 > 3',
        ];

        yield 'known tags are removed but their text content is kept' => [
            'John <b>Doe</b>',
            'John Doe',
        ];

        yield 'script content is dropped instead of leaking as text' => [
            '<script>alert(1)</script>x',
            'x',
        ];

        yield 'an unknown tag is removed entirely' => [
            '<test>',
            '',
        ];

        yield 'an encoded "<" is kept verbatim instead of being decoded' => [
            '&lt;3',
            '&lt;3',
        ];

        yield 'an encoded ampersand is kept verbatim instead of being decoded' => [
            'Tom &amp; Jerry',
            'Tom &amp; Jerry',
        ];

        yield 'a literal ampersand is not encoded' => [
            'Tom & Jerry',
            'Tom & Jerry',
        ];

        yield 'an unclosed tag at the start swallows the rest of the text' => [
            '<John',
            '',
        ];

        yield 'an unclosed tag mid-text swallows everything after it' => [
            'Mc<Donald',
            'Mc',
        ];

        yield 'comments are removed' => [
            '<!-- c -->x',
            'x',
        ];

        yield 'a "<" followed by a letter starts a tag and is removed' => [
            'x <y',
            'x ',
        ];

        yield 'nested unclosed tags are removed together' => [
            'a<b<c',
            'a',
        ];

        yield 'a processing instruction is kept as text because "<?" cannot open a tag' => [
            '<?php x ?>y',
            '<?php x ?>y',
        ];

        yield 'CRLF line endings are not normalized' => [
            "a\r\n<3",
            "a\r\n<3",
        ];

        yield 'text without any "<" is returned unchanged' => [
            'plain text',
            'plain text',
        ];
    }

    public static function enabledFlagProvider(): \Generator
    {
        yield 'disabled keeps invalid tag' => [
            false,
            '<invalid-tag>Lorem Ipsum dolor sit amet</invalid-tag>',
        ];

        yield 'enabled strips invalid tag' => [
            true,
            'Lorem Ipsum dolor sit amet',
        ];
    }

    public static function customTagsProvider(): \Generator
    {
        $tagWithoutAttributes = [
            [
                'tag' => 'custom-element',
                'type' => 'Block',
                'contents' => 'Flow',
                'attr_collections' => ['Common'],
                'attributes' => [],
            ],
        ];

        $tagWithAttribute = [
            [
                'tag' => 'custom-element',
                'type' => 'Block',
                'contents' => 'Flow',
                'attr_collections' => ['Common'],
                'attributes' => [
                    'testtribute',
                ],
            ],
        ];

        yield 'unregistered custom tag is stripped' => [
            '<custom-element>Lorem Ipsum dolor sit amet</custom-element>',
            null,
            'Lorem Ipsum dolor sit amet',
        ];

        yield 'registered custom tag is preserved' => [
            '<custom-element>Lorem Ipsum dolor sit amet</custom-element>',
            $tagWithoutAttributes,
            '<custom-element>Lorem Ipsum dolor sit amet</custom-element>',
        ];

        yield 'unregistered custom attribute is stripped' => [
            '<custom-element testtribute="test1234">Lorem Ipsum dolor sit amet</custom-element>',
            $tagWithoutAttributes,
            '<custom-element>Lorem Ipsum dolor sit amet</custom-element>',
        ];

        yield 'registered custom attribute is preserved' => [
            '<custom-element testtribute="test1234">Lorem Ipsum dolor sit amet</custom-element>',
            $tagWithAttribute,
            '<custom-element testtribute="test1234">Lorem Ipsum dolor sit amet</custom-element>',
        ];
    }

    public static function fieldSetConfigProvider(): \Generator
    {
        yield 'bootstrap set drops non-bs data attributes' => [
            '<a href=\"%target%\" data-toggle=\"modal\" data-bs-toggle=\"modal\" data-target=\"%target%\" data-bs-target=\"%target%\">Klicken Sie hier</a> um alle Ihre persönlichen Daten zu löschen"',
            '<a href="\&quot;%target%\&quot;" data-bs-toggle="\&quot;modal\&quot;" data-bs-target="\&quot;%target%\&quot;">Klicken Sie hier</a> um alle Ihre persönlichen Daten zu löschen"',
        ];

        yield 'bootstrap set drops unknown data-bs attribute' => [
            '<a href=\"%target%\" data-bs-toggle=\"modal\" data-bs-non-exist="foo">Klicken Sie hier</a> um alle Ihre persönlichen Daten zu löschen"',
            '<a href="\&quot;%target%\&quot;" data-bs-toggle="\&quot;modal\&quot;">Klicken Sie hier</a> um alle Ihre persönlichen Daten zu löschen"',
        ];
    }

    public static function entityProvider(): \Generator
    {
        yield 'single encoded umlaut' => [
            'Luxuri&ouml;ser Herrenmantel in Grau.',
            'Luxuriöser Herrenmantel in Grau.',
        ];

        yield 'plain text' => [
            'Luxuriöser Herrenmantel in Grau.',
            'Luxuriöser Herrenmantel in Grau.',
        ];

        yield 'quotes' => [
            'String with &quot;quotes&quot;',
            'String with "quotes"',
        ];

        yield 'escaped tag stays text' => [
            '&lt;b&gt;Bold&lt;/b&gt;',
            '&lt;b&gt;Bold&lt;/b&gt;',
        ];

        yield 'escaped "<" in front of a word keeps the following text' => [
            '<p>Price &lt;abc def</p>',
            '<p>Price &lt;abc def</p>',
        ];

        yield 'escaped script stays text' => [
            '&lt;script&gt;alert(1)&lt;/script&gt;',
            '&lt;script&gt;alert(1)&lt;/script&gt;',
        ];

        yield 'numeric escaped event handler stays text' => [
            '&#60;img src=x onerror=alert(1)&#62;',
            '&lt;img src=x onerror=alert(1)&gt;',
        ];

        yield 'hex escaped tag stays text' => [
            '&#x3c;svg onload=alert(1)&#x3e;',
            '&lt;svg onload=alert(1)&gt;',
        ];

        yield 'plain ampersand is kept' => [
            'Tom &amp; Jerry',
            'Tom &amp; Jerry',
        ];

        yield 'unknown entity name is kept as text' => [
            'AT&amp;T; and &amp;notanentity;',
            'AT&amp;T; and &amp;notanentity;',
        ];
    }

    /**
     * Input, output before 6.8 (repaired), output since 6.8 (kept as text)
     */
    public static function doubleEncodedEntityProvider(): \Generator
    {
        yield 'double encoded umlaut' => [
            'Luxuri&amp;ouml;ser Herrenmantel in Grau.',
            'Luxuriöser Herrenmantel in Grau.',
            'Luxuri&amp;ouml;ser Herrenmantel in Grau.',
        ];

        yield 'triple encoded umlaut' => [
            'Luxuri&amp;amp;ouml;ser Herrenmantel in Grau.',
            'Luxuriöser Herrenmantel in Grau.',
            'Luxuri&amp;amp;ouml;ser Herrenmantel in Grau.',
        ];

        yield 'double encoded quotes' => [
            'String with &amp;quot;quotes&amp;quot;',
            'String with "quotes"',
            'String with &amp;quot;quotes&amp;quot;',
        ];

        yield 'double encoded numeric entities' => [
            'Luxuri&amp;#246;ser &amp;#x20AC; 5',
            'Luxuriöser € 5',
            'Luxuri&amp;#246;ser &amp;#x20AC; 5',
        ];

        yield 'double encoded "<" never becomes a tag' => [
            '&amp;lt;script&amp;gt;alert(1)&amp;lt;/script&amp;gt;',
            '&lt;script&gt;alert(1)&lt;/script&gt;',
            '&amp;lt;script&amp;gt;alert(1)&amp;lt;/script&amp;gt;',
        ];

        yield 'double encoded numeric "<" never becomes a tag' => [
            '&amp;#60;img src=x onerror=alert(1)&amp;#x3E;',
            '&lt;img src=x onerror=alert(1)&gt;',
            '&amp;#60;img src=x onerror=alert(1)&amp;#x3E;',
        ];

        yield 'double encoded quote in an attribute stays inside the attribute' => [
            '<a href="#" title="&amp;quot; onclick=&amp;quot;alert(1)">Link</a>',
            '<a href="#" title="&quot; onclick=&quot;alert(1)">Link</a>',
            '<a href="#" title="&amp;quot; onclick=&amp;quot;alert(1)">Link</a>',
        ];

        yield 'double encoded HTML5-only entity is not decoded by HTMLPurifier and stays text' => [
            'Ratio 1&amp;colon;2',
            'Ratio 1&amp;colon;2',
            'Ratio 1&amp;colon;2',
        ];
    }

    /**
     * Input, output before 6.8 (repaired), output since 6.8 (kept as text)
     */
    public static function doubleEncodedUriProvider(): \Generator
    {
        yield 'double encoded colon in a link' => [
            '<a href="javascript&amp;colon;alert(1)">Link</a>',
            '<a href="javascript&amp;colon;alert(1)">Link</a>',
            '<a href="javascript&amp;colon;alert(1)">Link</a>',
        ];

        yield 'double encoded numeric colon in a link' => [
            '<a href="javascript&amp;#58;alert(1)">Link</a>',
            '<a>Link</a>',
            '<a href="javascript&amp;#58;alert(1)">Link</a>',
        ];

        yield 'double encoded tab in a link' => [
            '<a href="java&amp;Tab;script:alert(1)">Link</a>',
            '<a href="java&amp;Tab;script%3Aalert(1)">Link</a>',
            '<a href="java&amp;Tab;script%3Aalert(1)">Link</a>',
        ];

        yield 'double encoded newline in a link' => [
            '<a href="java&amp;NewLine;script:alert(1)">Link</a>',
            '<a href="java&amp;NewLine;script%3Aalert(1)">Link</a>',
            '<a href="java&amp;NewLine;script%3Aalert(1)">Link</a>',
        ];

        yield 'double encoded tab in an image source' => [
            '<img src="java&amp;Tab;script:alert(1)" alt="x">',
            '<img src="java&amp;Tab;script%3Aalert(1)" alt="x" />',
            '<img src="java&amp;Tab;script%3Aalert(1)" alt="x" />',
        ];

        yield 'double encoded numeric tab in an image source' => [
            '<img src="java&amp;#9;script:alert(1)" alt="x">',
            '<img src="java%20script%3Aalert(1)" alt="x" />',
            '<img src="java&amp;#9;script:alert(1)" alt="x" />',
        ];

        yield 'double encoded numeric newline in an image source' => [
            '<img src="java&amp;#10;script&amp;#58;alert(1)" alt="x">',
            '<img src="java%20script%3Aalert(1)" alt="x" />',
            '<img src="java&amp;#10;script&amp;%2358;alert(1)" alt="x" />',
        ];
    }

    public static function linkTargetRelProvider(): \Generator
    {
        yield 'a link without target gets no rel' => [
            '<a href="/detail">Link</a>',
            null,
            '<a href="/detail">Link</a>',
        ];

        yield 'a same-window link keeps the referrer' => [
            '<a target="_self" href="/detail">Link</a>',
            null,
            '<a target="_self" href="/detail">Link</a>',
        ];

        yield 'a link to the parent frame keeps the referrer' => [
            '<a target="_parent" href="/detail">Link</a>',
            null,
            '<a target="_parent" href="/detail">Link</a>',
        ];

        yield 'a link to the top frame keeps the referrer' => [
            '<a target="_top" href="/detail">Link</a>',
            null,
            '<a target="_top" href="/detail">Link</a>',
        ];

        yield 'a new-tab link gets noreferrer and noopener' => [
            '<a target="_blank" href="https://example.com">Link</a>',
            null,
            '<a target="_blank" href="https://example.com" rel="noreferrer noopener">Link</a>',
        ];

        yield 'an allowed rel on a new-tab link is extended' => [
            '<a target="_blank" href="https://example.com" rel="nofollow">Link</a>',
            null,
            '<a target="_blank" href="https://example.com" rel="nofollow noreferrer noopener">Link</a>',
        ];

        yield 'rels stored by an earlier sanitizer run are removed from a same-window link' => [
            '<a target="_self" href="/detail" rel="noreferrer noopener">Link</a>',
            null,
            '<a target="_self" href="/detail">Link</a>',
        ];

        yield 'a same-window link keeps the referrer when a set adds custom link attributes' => [
            '<a target="_self" href="/detail" data-bs-toggle="modal">Link</a>',
            'test.bootstrap',
            '<a target="_self" href="/detail" data-bs-toggle="modal">Link</a>',
        ];

        yield 'a new-tab link gets noreferrer and noopener when a set adds custom link attributes' => [
            '<a target="_blank" href="https://example.com" data-bs-toggle="modal">Link</a>',
            'test.bootstrap',
            '<a target="_blank" href="https://example.com" data-bs-toggle="modal" rel="noreferrer noopener">Link</a>',
        ];
    }

    public static function linkTargetRelOptionProvider(): \Generator
    {
        yield 'without noreferrer a new-tab link only gets noopener' => [
            ['HTML.TargetNoreferrer'],
            '<a target="_blank" href="https://example.com" rel="noopener">New</a> <a target="_self" href="/detail">Same</a>',
        ];

        yield 'without noopener a new-tab link only gets noreferrer' => [
            ['HTML.TargetNoopener'],
            '<a target="_blank" href="https://example.com" rel="noreferrer">New</a> <a target="_self" href="/detail">Same</a>',
        ];

        yield 'without both a new-tab link gets no rel' => [
            ['HTML.TargetNoreferrer', 'HTML.TargetNoopener'],
            '<a target="_blank" href="https://example.com">New</a> <a target="_self" href="/detail">Same</a>',
        ];
    }

    /**
     * @param array<string, array<string>> $options
     */
    private function assertSanitizesRepeatedlyTo(HtmlSanitizer $sanitizer, string $input, string $expected, array $options = []): void
    {
        $output = $sanitizer->sanitize($input, $options);
        static::assertSame($expected, $output);

        for ($pass = 2; $pass <= 3; ++$pass) {
            $output = $sanitizer->sanitize($output, $options);
            static::assertSame($expected, $output, \sprintf('Sanitizing pass %d must not change the output', $pass));
        }

        $decoded = html_entity_decode($output, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        static::assertStringNotContainsStringIgnoringCase('javascript:', (string) preg_replace('/[\x00-\x20]+/', '', $decoded));
    }

    /**
     * @return array<string, array{sets?: list<string>|null}>
     */
    private function getDefaultFieldsSets(): array
    {
        return [
            'test.bootstrap' => [
                'sets' => [
                    'basic',
                    'bootstrap',
                ],
            ],
        ];
    }

    /**
     * @return SetsArray
     */
    private function getDefaultSets(): array
    {
        return [
            'basic' => [
                'tags' => [
                    'a',
                    'abbr',
                    'acronym',
                    'address',
                    'b',
                    'bdo',
                    'big',
                    'blockquote',
                    'br',
                    'caption',
                    'center',
                    'cite',
                    'code',
                    'col',
                    'colgroup',
                    'dd',
                    'del',
                    'dfn',
                    'dir',
                    'div',
                    'dl',
                    'dt',
                    'em',
                    'font',
                    'h1',
                    'h2',
                    'h3',
                    'h4',
                    'h5',
                    'h6',
                    'hr',
                    'i',
                    'ins',
                    'kbd',
                    'li',
                    'menu',
                    'ol',
                    'p',
                    'pre',
                    'q',
                    's',
                    'samp',
                    'small',
                    'span',
                    'strike',
                    'strong',
                    'sub',
                    'sup',
                    'table',
                    'tbody',
                    'td',
                    'tfoot',
                    'th',
                    'thead',
                    'tr',
                    'tt',
                    'u',
                    'ul',
                    'var',
                ],
                'attributes' => [
                    'align',
                    'bgcolor',
                    'border',
                    'cellpadding',
                    'cellspacing',
                    'cite',
                    'class',
                    'clear',
                    'color',
                    'colspan',
                    'dir',
                    'face',
                    'frame',
                    'height',
                    'href',
                    'id',
                    'lang',
                    'name',
                    'noshade',
                    'nowrap',
                    'rel',
                    'rev',
                    'rowspan',
                    'scope',
                    'size',
                    'span',
                    'start',
                    'style',
                    'summary',
                    'title',
                    'type',
                    'valign',
                    'value',
                    'width',
                    'target',
                ],
                'options' => [
                    'Attr.AllowedFrameTargets' => [
                        'values' => [
                            '_blank',
                            '_self',
                            '_parent',
                            '_top',
                        ],
                    ],
                    'Attr.AllowedRel' => [
                        'values' => [
                            'nofollow',
                            'print',
                        ],
                    ],
                ],
                'custom_attributes' => [
                ],
            ],
            'bootstrap' => [
                'attributes' => [
                    'role',
                    'aria-label',
                    'aria-labelledly',
                    'aria-current',
                    'aria-expanded',
                    'aria-controls',
                    'aria-hidden',
                    'aria-describedby',
                    'tabindex',
                    'aria-modal',
                    'data-bs-toggle',
                    'data-bs-target',
                    'data-bs-dismiss',
                    'data-bs-slide',
                    'data-bs-slide-to',
                    'data-bs-parent',
                    'data-bs-config',
                    'data-bs-content',
                    'data-bs-spy',
                ],
                'custom_attributes' => [
                    [
                        'tags' => [
                            'a',
                            'span',
                        ],
                        'attributes' => [
                            'role',
                            'href',
                            'aria-label',
                            'aria-labelledly',
                            'aria-current',
                            'aria-expanded',
                            'aria-controls',
                            'aria-hidden',
                            'aria-describedby',
                            'tabindex',
                            'aria-modal',
                            'data-bs-toggle',
                            'data-bs-target',
                            'data-bs-dismiss',
                            'data-bs-slide',
                            'data-bs-slide-to',
                            'data-bs-parent',
                            'data-bs-config',
                            'data-bs-content',
                            'data-bs-spy',
                        ],
                    ],
                ],
            ],
        ];
    }
}
