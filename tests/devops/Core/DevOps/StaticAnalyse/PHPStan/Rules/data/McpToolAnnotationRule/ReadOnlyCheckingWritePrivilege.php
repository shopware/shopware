<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpToolAnnotationRule;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;

#[McpTool(name: 'swag-tool', description: 'A tool', annotations: new ToolAnnotations(readOnlyHint: true))]
#[McpToolRequires('product:read')]
class ReadOnlyCheckingWritePrivilege extends McpToolResponse
{
    public function __invoke(): string
    {
        return $this->requirePrivilegeResult(Context::createDefaultContext(), 'product:read', 'product:update') === null ? 'ok' : 'denied';
    }
}
