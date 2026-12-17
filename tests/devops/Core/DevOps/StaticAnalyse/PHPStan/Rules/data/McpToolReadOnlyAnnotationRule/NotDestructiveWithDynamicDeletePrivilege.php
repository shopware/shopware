<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpToolReadOnlyAnnotationRule;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;

#[McpTool(name: 'swag-tool', description: 'A tool', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false))]
#[McpToolRequires(entityParam: 'entity', operations: ['create', 'delete'], recordsArgument: 'payload')]
class NotDestructiveWithDynamicDeletePrivilege
{
    public function __invoke(): string
    {
        return '';
    }
}
