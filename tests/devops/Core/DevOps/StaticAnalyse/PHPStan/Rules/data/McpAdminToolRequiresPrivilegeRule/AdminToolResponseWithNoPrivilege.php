<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpAdminToolRequiresPrivilegeRule;

use Mcp\Capability\Attribute\McpTool;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequiresNoPrivilege;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;

#[McpTool(name: 'swag-shop-status', description: 'Return the shop status')]
#[McpToolRequiresNoPrivilege(reason: 'Reads no shop data.')]
class AdminToolResponseWithNoPrivilege extends McpToolResponse
{
    public function __invoke(): string
    {
        return $this->success([]);
    }
}
