<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\AllowList;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistFilter;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpAllowlistFilter::class)]
class McpAllowlistFilterTest extends TestCase
{
    private McpAllowlistFilter $filter;

    protected function setUp(): void
    {
        $this->filter = new McpAllowlistFilter();
    }

    // ── Tools ────────────────────────────────────────────────────────────────

    /**
     * @return iterable<string, array{string, list<string>, bool}>
     */
    public static function toolCallDeniedProvider(): iterable
    {
        yield 'tool in allowlist is not denied' => ['shopware-entity-search', ['shopware-entity-search', 'shopware-entity-read'], false];
        yield 'tool not in allowlist is denied' => ['shopware-entity-delete', ['shopware-entity-search'], true];
        yield 'empty allowlist denies everything' => ['any-tool', [], true];
        yield 'exact name match required' => ['shopware-entity', ['shopware-entity-search'], true];
    }

    /**
     * @param list<string> $allowlist
     */
    #[DataProvider('toolCallDeniedProvider')]
    public function testIsToolCallDenied(string $toolName, array $allowlist, bool $expectedDenied): void
    {
        static::assertSame($expectedDenied, $this->filter->isToolCallDenied($toolName, $allowlist));
    }

    // ── Resources ────────────────────────────────────────────────────────────

    /**
     * @return iterable<string, array{string, list<string>, bool}>
     */
    public static function resourceReadDeniedProvider(): iterable
    {
        yield 'resource in allowlist is not denied' => ['shopware://entities', ['shopware://entities', 'shopware://currencies'], false];
        yield 'resource not in allowlist is denied' => ['shopware://state-machines', ['shopware://entities'], true];
        yield 'empty allowlist denies everything' => ['shopware://entities', [], true];
        yield 'template entry allows a concrete URI of the template' => ['shopware://openapi/admin/entity/category', ['shopware://openapi/admin/entity/{entity}'], false];
        yield 'template entry does not allow a URI of another template' => ['shopware://openapi/store/entity/category', ['shopware://openapi/admin/entity/{entity}'], true];
        yield 'template placeholder does not cross a slash' => ['shopware://openapi/admin/entity/category/extra', ['shopware://openapi/admin/entity/{entity}'], true];
        yield 'template placeholder needs a non-empty segment' => ['shopware://openapi/admin/entity/', ['shopware://openapi/admin/entity/{entity}'], true];
        yield 'concrete entry still works next to a template' => ['shopware://currencies', ['shopware://openapi/admin/entity/{entity}', 'shopware://currencies'], false];
        yield 'concrete entry for one entity allows only that entity' => ['shopware://openapi/admin/entity/product', ['shopware://openapi/admin/entity/category'], true];
        yield 'prefix without a placeholder is no template' => ['shopware://openapi/admin/entity/category', ['shopware://openapi/admin/entity/'], true];
        yield 'tool-result URI is never denied even with empty allowlist' => ['shopware://tool-result/abc123', [], false];
        yield 'tool-result URI is never denied when not in allowlist' => ['shopware://tool-result/xyz', ['shopware://entities'], false];
    }

    /**
     * @param list<string> $allowlist
     */
    #[DataProvider('resourceReadDeniedProvider')]
    public function testIsResourceReadDenied(string $uri, array $allowlist, bool $expectedDenied): void
    {
        static::assertSame($expectedDenied, $this->filter->isResourceReadDenied($uri, $allowlist));
    }

    // ── Prompts ──────────────────────────────────────────────────────────────

    /**
     * @return iterable<string, array{string, list<string>, bool}>
     */
    public static function promptGetDeniedProvider(): iterable
    {
        yield 'prompt in allowlist is not denied' => ['shopware-context', ['shopware-context'], false];
        yield 'prompt not in allowlist is denied' => ['other-prompt', ['shopware-context'], true];
        yield 'empty allowlist denies everything' => ['shopware-context', [], true];
    }

    /**
     * @param list<string> $allowlist
     */
    #[DataProvider('promptGetDeniedProvider')]
    public function testIsPromptGetDenied(string $promptName, array $allowlist, bool $expectedDenied): void
    {
        static::assertSame($expectedDenied, $this->filter->isPromptGetDenied($promptName, $allowlist));
    }
}
