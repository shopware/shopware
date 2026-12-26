<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool\Search;

use Shopware\Core\Framework\Log\Package;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 *
 * The entities a tool search recognises in a query, and the tools that take any entity as a parameter.
 * "count products" names the entity `product`, which no tool name or description of a generic entity tool
 * contains, so these tools match the entity through their entity parameter instead, without ranking higher for it.
 * The same holds for a field of that entity: "price" in "average price of a product".
 */
#[Package('framework')]
final readonly class ToolSearchEntities
{
    /**
     * @param \Closure(string): bool $exists whether an entity of the name exists, such as `product` or `tax_rule`
     * @param array<string, list<string>> $toolOperations tool name => the operations it needs on the entity it is passed, such as `read`
     * @param \Closure(string): bool $isAllowed whether the caller holds a privilege, such as `product:read`
     * @param \Closure(string): list<string> $fields the field names of an existing entity, such as `price` or `productNumber`
     * @param list<string> $toolsWithoutPrivilege the tools that take any entity as a parameter but need no privilege on it,
     *                                            such as `shopware-entity-schema`, which reads only the entity definition.
     *                                            They declare it with #[McpToolRequiresNoPrivilege(entityParam: ...)], or declare
     *                                            their entity privilege with `whenArgument` only
     */
    public function __construct(
        private \Closure $exists,
        private array $toolOperations,
        private \Closure $isAllowed,
        private \Closure $fields,
        private array $toolsWithoutPrivilege = [],
    ) {
    }

    public function exists(string $entity): bool
    {
        return ($this->exists)($entity);
    }

    /**
     * @return list<string>
     */
    public function fields(string $entity): array
    {
        return ($this->fields)($entity);
    }

    /**
     * Whether the tool takes the entity as a parameter and the caller may run it on that entity.
     */
    public function allows(string $tool, string $entity): bool
    {
        if (\in_array($tool, $this->toolsWithoutPrivilege, true)) {
            return true;
        }

        foreach ($this->toolOperations[$tool] ?? [] as $operation) {
            if (($this->isAllowed)($entity . ':' . $operation)) {
                return true;
            }
        }

        return false;
    }
}
