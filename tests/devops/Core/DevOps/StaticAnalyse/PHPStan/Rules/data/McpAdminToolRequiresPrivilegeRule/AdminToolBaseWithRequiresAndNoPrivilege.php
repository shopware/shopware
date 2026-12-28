<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpAdminToolRequiresPrivilegeRule;

use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequiresNoPrivilege;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;

#[McpToolRequires('order:read')]
#[McpToolRequiresNoPrivilege(reason: 'Contradicts the privilege above.')]
abstract class AdminToolBaseWithRequiresAndNoPrivilege extends McpToolResponse
{
}
