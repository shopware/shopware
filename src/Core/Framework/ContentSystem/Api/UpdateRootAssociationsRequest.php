<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationList;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Envelope DTO for the update-root-associations mutation action.
 *
 * @internal
 */
#[Package('framework')]
#[Assert\Callback([self::class, 'rejectEmptyEdit'])]
final class UpdateRootAssociationsRequest
{
    /**
     * @param list<string> $add
     * @param list<string> $remove
     * @param list<string> $rootAssociations
     * @param array<int|string, mixed> $layout
     */
    public function __construct(
        #[RootAssociationList]
        public readonly array $rootAssociations,
        #[RootAssociationList]
        public readonly array $add = [],
        #[RootAssociationList]
        public readonly array $remove = [],
        public readonly array $layout = [],
        public readonly ?string $rootSource = null,
    ) {
    }

    /**
     * The one statement of the "at least one path in `add` or `remove`" rule, attached to the draft and the
     * persisted update-root-associations request, so the two routes cannot drift apart in rule or wording.
     */
    public static function rejectEmptyEdit(UpdateRootAssociationsRequest|ContentLayoutUpdateRootAssociationsRequest $request, ExecutionContextInterface $context): void
    {
        if ($request->add !== [] || $request->remove !== []) {
            return;
        }

        $context->buildViolation('An update-root-associations request must carry at least one path in "add" or "remove".')
            ->atPath('add')
            ->addViolation();
    }
}
