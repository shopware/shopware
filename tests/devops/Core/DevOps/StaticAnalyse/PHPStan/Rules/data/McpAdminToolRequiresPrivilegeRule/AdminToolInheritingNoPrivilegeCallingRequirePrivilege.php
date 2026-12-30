<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpAdminToolRequiresPrivilegeRule;

use Mcp\Capability\Attribute\McpTool;
use Shopware\Core\Framework\Context;

#[McpTool(name: 'swag-shop-status-with-orders', description: 'Return the shop status with the order count')]
class AdminToolInheritingNoPrivilegeCallingRequirePrivilege extends AdminToolResponseWithNoPrivilege
{
    public function __invoke(): string
    {
        return $this->requirePrivilege(Context::createDefaultContext(), 'order:read') ?? $this->success([]);
    }
}
