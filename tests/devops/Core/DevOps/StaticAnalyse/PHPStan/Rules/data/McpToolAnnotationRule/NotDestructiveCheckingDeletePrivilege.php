<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpToolAnnotationRule;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;

#[McpTool(name: 'swag-tool', description: 'A tool', annotations: new ToolAnnotations(destructiveHint: false))]
#[McpToolRequires('product:read')]
class NotDestructiveCheckingDeletePrivilege extends McpToolResponse
{
    public function __invoke(): string
    {
        return $this->requirePrivilegeResult(Context::createDefaultContext(), 'product:delete') === null ? 'ok' : 'denied';
    }
}
