<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpAdminToolRequiresPrivilegeRule;

use Mcp\Capability\Attribute\McpTool;
use Shopware\Core\Framework\Context;

#[McpTool(name: 'swag-order-count', description: 'Return the order count')]
class AdminToolInheritingRequiresAndNoPrivilegeCallingRequirePrivilege extends AdminToolBaseWithRequiresAndNoPrivilege
{
    public function __invoke(): string
    {
        return $this->requirePrivilege(Context::createDefaultContext(), 'order:read') ?? $this->success([]);
    }
}
