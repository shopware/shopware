<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Framework\Log\Package;

/**
 * What one element mapping is converted against: the old slot its expressions read from and the root source of
 * the migrated layout.
 *
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('discovery')]
final readonly class CmsConversionScope
{
    public function __construct(
        public CmsSlotSource $source,
        public string $rootSource,
    ) {
    }
}
