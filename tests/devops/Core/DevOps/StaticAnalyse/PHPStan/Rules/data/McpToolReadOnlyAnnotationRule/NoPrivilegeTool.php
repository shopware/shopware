<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpToolReadOnlyAnnotationRule;

use Mcp\Capability\Attribute\McpTool;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequiresNoPrivilege;

#[McpTool(name: 'swag-tool', description: 'A tool')]
#[McpToolRequiresNoPrivilege(reason: 'Discovery only')]
class NoPrivilegeTool
{
    public function __invoke(): string
    {
        return '';
    }
}
