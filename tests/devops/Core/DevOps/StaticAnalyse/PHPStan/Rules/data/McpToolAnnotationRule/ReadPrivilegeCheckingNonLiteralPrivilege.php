<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpToolAnnotationRule;

use Mcp\Capability\Attribute\McpTool;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;

#[McpTool(name: 'swag-tool', description: 'A tool')]
#[McpToolRequires('product:read')]
class ReadPrivilegeCheckingNonLiteralPrivilege extends McpToolResponse
{
    public function __invoke(string $privilege): string
    {
        return $this->requirePrivilegeResult(Context::createDefaultContext(), $privilege) === null ? 'ok' : 'denied';
    }
}
