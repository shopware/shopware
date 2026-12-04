<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpToolReadOnlyAnnotationRule;

use Mcp\Capability\Attribute\McpTool;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;

#[McpTool(name: 'swag-tool', description: 'A tool')]
#[McpToolRequires(self::PRIVILEGE)]
class PrivilegeFromConstant
{
    private const PRIVILEGE = 'product:update';

    public function __invoke(): string
    {
        return '';
    }
}
