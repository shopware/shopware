<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Feedback;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Feedback\McpFeedbackFormLink;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpFeedbackFormLink::class)]
class McpFeedbackFormLinkTest extends TestCase
{
    public function testBuildsAPrefilledLinkToTheFeedbackForm(): void
    {
        $result = (new McpFeedbackFormLink())->build([
            'category' => 'error',
            'goal' => 'Update a product & its "price"',
        ]);

        static::assertFalse($result['truncated']);
        static::assertStringStartsWith(McpFeedbackFormLink::FORM_URL . '?usp=pp_url&', $result['url']);

        static::assertSame([
            'usp' => 'pp_url',
            'entry.2005681824' => 'error',
            'entry.46660091' => 'Update a product & its "price"',
        ], self::query($result['url']));
    }

    #[DataProvider('provideFields')]
    public function testPutsEachFieldOnTheEntryIdOfItsQuestion(string $field, string $entryId): void
    {
        $result = (new McpFeedbackFormLink())->build([$field => 'value']);

        static::assertSame(['usp' => 'pp_url', $entryId => 'value'], self::query($result['url']));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideFields(): iterable
    {
        yield 'category' => ['category', 'entry.2005681824'];
        yield 'goal' => ['goal', 'entry.46660091'];
        yield 'steps' => ['steps', 'entry.1272657738'];
        yield 'errors' => ['errors', 'entry.709509630'];
        yield 'expected' => ['expected', 'entry.1010500441'];
        yield 'actual' => ['actual', 'entry.1132343310'];
        yield 'environment' => ['environment', 'entry.386570571'];
    }

    public function testIgnoresUnknownFields(): void
    {
        $result = (new McpFeedbackFormLink())->build(['goal' => 'x', 'title' => 'y', 'entry.1' => 'z']);

        static::assertSame(['usp' => 'pp_url', 'entry.46660091' => 'x'], self::query($result['url']));
    }

    public function testEncodesSpacesAndLineBreaksAsPercentEscapes(): void
    {
        $result = (new McpFeedbackFormLink())->build(['steps' => "1. a b\n2. c"]);

        static::assertStringEndsWith('&entry.1272657738=1.%20a%20b%0A2.%20c', $result['url']);
    }

    public function testEncodesFieldsSoTheyCannotAddOrOverrideQueryParameters(): void
    {
        $result = (new McpFeedbackFormLink())->build(['goal' => 'a&usp=x&entry.2005681824=other#frag']);

        static::assertSame([
            'usp' => 'pp_url',
            'entry.46660091' => 'a&usp=x&entry.2005681824=other#frag',
        ], self::query($result['url']));
        static::assertNull(parse_url($result['url'], \PHP_URL_FRAGMENT));
    }

    public function testShortensTheLongestFieldsUntilTheLinkFits(): void
    {
        $result = (new McpFeedbackFormLink())->build([
            'goal' => 'Short goal',
            'steps' => str_repeat('1. `shopware-entity-search`: empty result ä' . "\n", 400),
            'errors' => str_repeat('- `invalid_arguments`: bad. ', 150),
        ]);

        static::assertTrue($result['truncated']);
        static::assertLessThanOrEqual(McpFeedbackFormLink::MAX_URL_LENGTH, \strlen($result['url']));

        $query = self::query($result['url']);
        static::assertSame('Short goal', $query['entry.46660091']);
        static::assertStringEndsWith('…', $query['entry.1272657738']);
        static::assertStringStartsWith('1. `shopware-entity-search`', $query['entry.1272657738']);
    }

    public function testKeepsTheLinkWhenItFitsWithoutShortening(): void
    {
        $steps = str_repeat('1. a' . "\n", 20);
        $result = (new McpFeedbackFormLink())->build(['steps' => $steps]);

        static::assertFalse($result['truncated']);
        static::assertSame($steps, self::query($result['url'])['entry.1272657738']);
    }

    /**
     * parse_str() turns the dot of "entry.<id>" into an underscore, so the query is split by hand.
     *
     * @return array<string, string>
     */
    private static function query(string $url): array
    {
        $query = [];
        foreach (explode('&', (string) parse_url($url, \PHP_URL_QUERY)) as $pair) {
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $query[rawurldecode($name)] = rawurldecode($value);
        }

        return $query;
    }
}
