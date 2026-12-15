<?php declare(strict_types=1);

namespace Shopware\Tests\DevOps\Core\DevOps\StaticAnalyse\PHPStan\Rules\data\McpToolReadOnlyAnnotationRule;

use Mcp\Capability\Attribute\McpTool;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;

#[McpTool(name: 'swag-tool', description: 'A tool', annotations: self::ANNOTATIONS)]
#[McpToolRequires('product:read')]
class AnnotationsFromConstant
{
    private const ANNOTATIONS = null;

    public function __invoke(): string
    {
        return '';
    }
}
