<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Mcp\Tool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Storefront\Mcp\Tool\ThemeTemplateTool;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ThemeTemplateTool::class)]
class ThemeTemplateToolTest extends TestCase
{
    public function testTemplateLookupReturnsTheInstalledStorefrontSource(): void
    {
        $tool = new ThemeTemplateTool(new McpContextProvider(new RequestStack()));
        $path = 'storefront/layout/header/header.html.twig';
        static::assertContains($path, $tool('layout/header/header')->data['paths']);
        static::assertStringContainsString('block layout_header_navigation', $tool($path)->data['source']);
        static::assertSame([], $tool('../composer.json')->data['paths']);
    }
}
