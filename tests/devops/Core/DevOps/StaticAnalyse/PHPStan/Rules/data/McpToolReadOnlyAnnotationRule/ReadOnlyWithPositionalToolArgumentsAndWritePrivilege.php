<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpToolReadOnlyAnnotationRule;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;

#[McpTool('swag-tool', null, 'A tool', new ToolAnnotations(readOnlyHint: true))]
#[McpToolRequires('product:update')]
class ReadOnlyWithPositionalToolArgumentsAndWritePrivilege
{
    public function __invoke(): string
    {
        return '';
    }
}
