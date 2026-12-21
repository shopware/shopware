<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\Mapping;

use Shopware\Core\Framework\Log\Package;

/**
 * A node of a migration mapping that becomes one element of its component. A property holds a static value or an
 * expression reading the old element, such as `{ config: content }`, see README.md.
 *
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('discovery')]
final readonly class CmsMigrationElementMappingNode extends AbstractCmsMigrationMappingNode
{
    /**
     * @param array<array-key, mixed> $properties keyed as the mapping file holds them
     * @param array<array-key, list<AbstractCmsMigrationMappingNode>> $slots keyed by slot name, an int key for a slot named like a number
     * @param array<array-key, mixed> $style
     * @param array<array-key, mixed> $acceptsContext
     */
    public function __construct(
        private string $component,
        public array $properties = [],
        public array $slots = [],
        public array $style = [],
        public array $acceptsContext = [],
    ) {
    }

    public function getName(): string
    {
        return $this->component;
    }
}
