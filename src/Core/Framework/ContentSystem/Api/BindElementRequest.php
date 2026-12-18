<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationList;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
final class BindElementRequest
{
    /**
     * @param array<int|string, mixed> $layout
     * @param list<string> $rootAssociations
     */
    public function __construct(
        public readonly string $elementId,
        public readonly string $bindingSpecificationId,
        #[RootAssociationList]
        public readonly array $rootAssociations,
        public readonly array $layout = [],
        public readonly ?string $rootSource = null,
    ) {
    }
}
