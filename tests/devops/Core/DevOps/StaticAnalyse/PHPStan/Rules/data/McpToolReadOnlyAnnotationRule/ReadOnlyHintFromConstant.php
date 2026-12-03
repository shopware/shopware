<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpToolReadOnlyAnnotationRule;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequiresNoPrivilege;

#[McpTool(name: 'swag-tool', description: 'A tool', annotations: new ToolAnnotations(readOnlyHint: self::READ_ONLY))]
#[McpToolRequires('product:update')]
class ReadOnlyHintFromConstant
{
    public function __invoke(): string
    {
        return '';
    }

    private const READ_ONLY = true;
}
