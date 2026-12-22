<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpAdminToolRequiresPrivilegeRule;

use Mcp\Capability\Attribute\McpTool;

#[McpTool(name: 'swag-shop-status-extended', description: 'Return the shop status, extended')]
class AdminToolInheritingNoPrivilege extends AdminToolResponseWithNoPrivilege
{
}
