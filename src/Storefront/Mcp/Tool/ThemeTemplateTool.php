<?php declare(strict_types=1);

namespace Shopware\Storefront\Mcp\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Symfony\Component\Finder\Finder;

/**
 * @internal
 */
#[Package('discovery')]
#[McpTool(name: 'shopware-theme-template', description: 'Find core Storefront Twig templates by path fragment, or read an exact template to design theme layouts against the installed Shopware version.', annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false))]
#[McpToolGroup('theme')]
#[McpToolRequires('theme:read')]
final class ThemeTemplateTool extends McpToolResponse
{
    public function __construct(private readonly McpContextProvider $contextProvider)
    {
    }

    public function __invoke(
        #[Schema(description: 'Case-sensitive path fragment (for example layout/header) or exact path starting with storefront/.')]
        string $query,
    ): McpToolResult {
        if ($error = $this->requirePrivilegeResult($this->contextProvider->getContext(), 'theme:read')) {
            return $error;
        }

        if (trim($query) === '') {
            return $this->errorResult('Enter a template name or a path fragment such as layout/header.', McpToolError::INVALID_ARGUMENTS);
        }

        $files = (new Finder())->files()->in(__DIR__ . '/../../Resources/views/storefront')->name('*.html.twig');
        $matches = [];
        foreach ($files as $file) {
            $path = 'storefront/' . $file->getRelativePathname();
            if ($path === $query) {
                return $this->successResult(['path' => $path, 'source' => $file->getContents()]);
            }
            if (str_contains($path, $query)) {
                $matches[] = $path;
            }
        }
        sort($matches);

        return $this->successResult(['paths' => \array_slice($matches, 0, 50), 'total' => \count($matches)]);
    }
}
