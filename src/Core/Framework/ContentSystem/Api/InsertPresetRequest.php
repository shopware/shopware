<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationList;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('framework')]
final class InsertPresetRequest
{
    /**
     * @param array<int|string, mixed> $layout
     * @param list<string> $rootAssociations
     */
    public function __construct(
        public readonly string $presetId,
        #[RootAssociationList]
        public readonly array $rootAssociations,
        public readonly array $layout = [],
        public readonly ?string $parentElementId = null,
        public readonly ?string $slot = null,
        public readonly ?string $rootSource = null,
    ) {
    }
}
