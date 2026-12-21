<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\Mapping;

use Shopware\Core\Framework\Log\Package;

/**
 * A node of a migration mapping: an element of a component ({@see CmsMigrationElementMappingNode}) or a layout preset
 * to insert ({@see CmsMigrationPresetMappingNode}).
 *
 * @internal
 *
 * @phpstan-sealed CmsMigrationElementMappingNode|CmsMigrationPresetMappingNode
 */
#[Package('discovery')]
abstract readonly class AbstractCmsMigrationMappingNode
{
    /**
     * The component of an element node, the preset of a preset node.
     */
    abstract public function getName(): string;

    /**
     * A node is an element node unless it is a preset node, as these two are the only kinds of node.
     *
     * @phpstan-assert-if-true CmsMigrationPresetMappingNode $this
     *
     * @phpstan-assert-if-false CmsMigrationElementMappingNode $this
     */
    public function isPreset(): bool
    {
        return $this instanceof CmsMigrationPresetMappingNode;
    }
}
