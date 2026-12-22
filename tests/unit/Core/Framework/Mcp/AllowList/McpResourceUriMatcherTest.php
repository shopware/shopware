<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\AllowList;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\AllowList\McpResourceUriMatcher;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpResourceUriMatcher::class)]
class McpResourceUriMatcherTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>, bool}>
     */
    public static function allowedProvider(): iterable
    {
        yield 'no entry denies' => ['shopware://currencies', [], false];
        yield 'concrete entry allows its URI' => ['shopware://currencies', ['shopware://currencies'], true];
        yield 'concrete entry does not allow another URI' => ['shopware://entities', ['shopware://currencies'], false];
        yield 'template allows a concrete URI' => ['shopware://openapi/admin/entity/category', ['shopware://openapi/admin/entity/{entity}'], true];
        yield 'template allows the template URI itself' => ['shopware://openapi/admin/entity/{entity}', ['shopware://openapi/admin/entity/{entity}'], true];
        yield 'template of another scope does not allow' => ['shopware://openapi/store/entity/category', ['shopware://openapi/admin/entity/{entity}'], false];
        yield 'placeholder does not cross a slash' => ['shopware://openapi/admin/entity/a/b', ['shopware://openapi/admin/entity/{entity}'], false];
        yield 'placeholder needs a segment' => ['shopware://openapi/admin/entity/', ['shopware://openapi/admin/entity/{entity}'], false];
        yield 'literal parts are matched literally' => ['shopware://openapiXadmin/entity/category', ['shopware://openapi.admin/entity/{entity}'], false];
        yield 'several placeholders match a segment each' => ['shopware://a/1/b/2', ['shopware://a/{x}/b/{y}'], true];
        yield 'prefix without placeholder is no template' => ['shopware://openapi/admin/entity/category', ['shopware://openapi/admin/entity/'], false];
    }

    /**
     * @param list<string> $allowlist
     */
    #[DataProvider('allowedProvider')]
    public function testIsAllowed(string $uri, array $allowlist, bool $expected): void
    {
        static::assertSame($expected, McpResourceUriMatcher::isAllowed($uri, $allowlist));
    }

    /**
     * @return iterable<string, array{string, list<string>, bool}>
     */
    public static function templateReadableProvider(): iterable
    {
        $template = 'shopware://openapi/admin/entity/{entity}';

        yield 'no entry' => [$template, [], false];
        yield 'the template itself' => [$template, [$template], true];
        yield 'the template with another placeholder name' => [$template, ['shopware://openapi/admin/entity/{name}'], true];
        yield 'a concrete URI of the template' => [$template, ['shopware://openapi/admin/entity/product'], true];
        yield 'a nested path is no URI of the template' => [$template, ['shopware://openapi/admin/entity/product/x'], false];
        yield 'another scope' => [$template, ['shopware://openapi/store/entity/{entity}', 'shopware://openapi/store/entity/product'], false];
        yield 'a broader template' => [$template, ['shopware://openapi/{api}/entity/{entity}'], true];
        yield 'a narrower template' => [$template, ['shopware://openapi/admin/entity/p{entity}'], true];
        yield 'a template of a deeper path' => [$template, ['shopware://openapi/admin/entity/{entity}/{field}'], false];
    }

    /**
     * @param list<string> $allowlist
     */
    #[DataProvider('templateCoveredProvider')]
    public function testIsTemplateCovered(string $template, array $allowlist, bool $expected): void
    {
        static::assertSame($expected, McpResourceUriMatcher::isTemplateCovered($template, $allowlist));
    }

    /**
     * @return iterable<string, array{string, list<string>, bool}>
     */
    public static function templateCoveredProvider(): iterable
    {
        $template = 'shopware://openapi/admin/entity/{entity}';

        yield 'no entry' => [$template, [], false];
        yield 'the template itself' => [$template, [$template], true];
        yield 'the template with another placeholder name' => [$template, ['shopware://openapi/admin/entity/{name}'], true];
        yield 'a broader template' => [$template, ['shopware://openapi/{api}/entity/{entity}'], true];
        yield 'a concrete URI covers no template' => [$template, ['shopware://openapi/admin/entity/product'], false];
        yield 'a narrower template' => [$template, ['shopware://openapi/admin/entity/p{entity}'], false];
        yield 'a placeholder spanning a slash is one segment' => ['shopware://x/{p/q}', ['shopware://x/{a}/{b}'], false];
        yield 'a placeholder spanning a slash is covered by a one-segment template' => ['shopware://x/{p/q}', ['shopware://x/{a}'], true];
        yield 'a literal brace does not take a placeholder' => ['shopware://x/{p}', ['shopware://x/{a}}'], false];
    }

    /**
     * @param list<string> $allowlist
     */
    #[DataProvider('templateReadableProvider')]
    public function testIsTemplateReadable(string $template, array $allowlist, bool $expected): void
    {
        static::assertSame($expected, McpResourceUriMatcher::isTemplateReadable($template, $allowlist));
    }
}
