<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpAdminToolRequiresPrivilegeRule;

use Mcp\Capability\Attribute\McpTool;

#[McpTool(name: 'swag-order-note-extended', description: 'Add a note to an order, extended')]
class AdminToolInheritingRequires extends AdminToolWithRequires
{
}
