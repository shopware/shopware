<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Feedback;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Feedback\McpFeedbackIssueLink;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpFeedbackIssueLink::class)]
class McpFeedbackIssueLinkTest extends TestCase
{
    public function testBuildsAPrefilledLinkToTheIssueFormOfTheFeedbackRepository(): void
    {
        $result = (new McpFeedbackIssueLink())->build('MCP feedback (error): Update a product', [
            'category' => 'error',
            'goal' => 'Update a product & its "price"',
        ]);

        static::assertFalse($result['truncated']);
        static::assertStringStartsWith('https://github.com/shopware/shopware-mcp-feedback/issues/new?', $result['url']);

        $query = self::query($result['url']);
        static::assertSame([
            'template' => 'mcp-feedback.yml',
            'title' => 'MCP feedback (error): Update a product',
            'category' => 'error',
            'goal' => 'Update a product & its "price"',
        ], $query);
    }

    public function testEncodesFieldsSoTheyCannotAddOrOverrideQueryParameters(): void
    {
        $result = (new McpFeedbackIssueLink())->build('t', ['goal' => 'a&template=evil.yml&labels=x#frag']);

        $query = self::query($result['url']);

        static::assertSame('mcp-feedback.yml', $query['template']);
        static::assertArrayNotHasKey('labels', $query);
        static::assertSame('a&template=evil.yml&labels=x#frag', $query['goal']);
        static::assertNull(parse_url($result['url'], \PHP_URL_FRAGMENT));
    }

    public function testShortensTheLongestFieldsUntilTheLinkFits(): void
    {
        $result = (new McpFeedbackIssueLink())->build('t', [
            'goal' => 'Short goal',
            'steps' => str_repeat('1. `shopware-entity-search`: empty result ä' . "\n", 400),
            'errors' => str_repeat('- `invalid_arguments`: bad. ', 150),
        ]);

        static::assertTrue($result['truncated']);
        static::assertLessThanOrEqual(McpFeedbackIssueLink::MAX_URL_LENGTH, \strlen($result['url']));

        $query = self::query($result['url']);
        static::assertSame('Short goal', $query['goal']);
        static::assertStringEndsWith('…', $query['steps']);
        static::assertStringStartsWith('1. `shopware-entity-search`', $query['steps']);
    }

    public function testKeepsTheLinkWhenItFitsWithoutShortening(): void
    {
        $steps = str_repeat('1. a' . "\n", 20);
        $result = (new McpFeedbackIssueLink())->build('t', ['steps' => $steps]);

        $query = self::query($result['url']);
        static::assertFalse($result['truncated']);
        static::assertSame($steps, $query['steps']);
    }

    public function testFallsBackToALinkWithoutFieldsWhenTheTitleAloneIsTooLong(): void
    {
        $result = (new McpFeedbackIssueLink())->build(str_repeat('t', 7000), ['goal' => 'x']);

        static::assertTrue($result['truncated']);
        static::assertStringContainsString('/issues/new?', $result['url']);
    }

    /**
     * @return array<array-key, string>
     */
    private static function query(string $url): array
    {
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

        return array_map(static fn (mixed $value): string => \is_string($value) ? $value : '', $query);
    }
}
