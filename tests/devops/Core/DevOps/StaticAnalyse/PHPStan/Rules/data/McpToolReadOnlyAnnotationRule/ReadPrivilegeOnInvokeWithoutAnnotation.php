<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpToolReadOnlyAnnotationRule;

use Mcp\Capability\Attribute\McpTool;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;

#[McpToolRequires('product:read')]
class ReadPrivilegeOnInvokeWithoutAnnotation
{
    #[McpTool(name: 'swag-tool', description: 'A tool')]
    public function __invoke(): string
    {
        return '';
    }
}
