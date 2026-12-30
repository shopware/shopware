<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool\Stub;

use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Tool\McpEntityIncludes;

/**
 * Composes the trait the way a tool does and opens its private entry points to the test, so the test class
 * itself stays free of production traits.
 *
 * @internal
 */
#[Package('framework')]
final class McpEntityIncludesStub
{
    use McpEntityIncludes;

    /**
     * @return list<string>
     */
    public function launchApplyDefaultIncludes(EntityDefinition $definition, Criteria $criteria): array
    {
        return $this->applyDefaultIncludes($definition, $criteria);
    }

    /**
     * @param array<string, mixed> $encoded
     * @param list<string> $narrowedEntities
     *
     * @return array<string, mixed>
     */
    public function launchNarrowTranslated(array $encoded, EntityDefinition $definition, Criteria $criteria, array $narrowedEntities): array
    {
        return $this->narrowTranslated($encoded, $definition, $criteria, $narrowedEntities);
    }

    /**
     * @return array<string, list<string>>
     */
    public function launchBuildDefaultIncludes(EntityDefinition $definition, Criteria $criteria): array
    {
        return $this->buildDefaultIncludes($definition, $criteria);
    }
}
