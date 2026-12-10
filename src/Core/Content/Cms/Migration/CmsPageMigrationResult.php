<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('discovery')]
final readonly class CmsPageMigrationResult
{
    /**
     * @param string $name a layout name no layout of the same version uses yet
     * @param list<array<string, mixed>> $layout the migrated tree in the wire shape of an unsaved layout
     */
    public function __construct(
        public string $name,
        public string $rootSource,
        public array $layout,
    ) {
    }
}
