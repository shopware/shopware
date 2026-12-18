<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationList;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Envelope DTO for the persisted update-root-associations mutation action. The layout id is a path parameter.
 *
 * @internal
 */
#[Package('framework')]
#[Assert\Callback([UpdateRootAssociationsRequest::class, 'rejectEmptyEdit'])]
final readonly class ContentLayoutUpdateRootAssociationsRequest
{
    use TargetsMutation;

    /**
     * @param list<string> $add
     * @param list<string> $remove
     */
    public function __construct(
        #[RootAssociationList]
        public array $add = [],
        #[RootAssociationList]
        public array $remove = [],
        public ?string $draftId = null,
        public ?string $expectedHeadRevisionId = null,
    ) {
    }
}
