<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\Mapping;

use Shopware\Core\Framework\Log\Package;

/**
 * A node of a migration mapping that inserts a layout preset, such as `- preset: Sw:BuyBox`.
 *
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('discovery')]
final readonly class CmsMigrationPresetMappingNode extends AbstractCmsMigrationMappingNode
{
    public function __construct(private string $preset)
    {
    }

    public function getName(): string
    {
        return $this->preset;
    }
}
