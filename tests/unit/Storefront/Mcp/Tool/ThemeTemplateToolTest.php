<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Mcp\Tool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Storefront\Mcp\Tool\ThemeTemplateTool;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ThemeTemplateTool::class)]
class ThemeTemplateToolTest extends TestCase
{
    public function testTemplateLookupReturnsTheInstalledStorefrontSource(): void
    {
        $tool = new ThemeTemplateTool();
        $path = 'storefront/layout/header/header.html.twig';

        $matches = $tool('layout/header/header')->data;
        static::assertIsArray($matches['paths']);
        static::assertContains($path, $matches['paths']);
        static::assertSame(\count($matches['paths']), $matches['total']);

        $template = $tool($path)->data;
        static::assertSame($path, $template['path']);
        static::assertStringContainsString('block layout_header_navigation', $template['source']);

        static::assertSame(['paths' => [], 'total' => 0], $tool('../composer.json')->data);
    }

    public function testLimitsTheListedPathsButReportsTheTotal(): void
    {
        $result = (new ThemeTemplateTool())('storefront/')->data;

        static::assertCount(50, $result['paths']);
        static::assertGreaterThan(50, $result['total']);
        $sorted = $result['paths'];
        sort($sorted);
        static::assertSame($sorted, $result['paths']);
    }

    public function testRejectsAnEmptyQuery(): void
    {
        static::assertSame(McpToolError::INVALID_ARGUMENTS, (new ThemeTemplateTool())(' ')->error?->code);
    }
}
