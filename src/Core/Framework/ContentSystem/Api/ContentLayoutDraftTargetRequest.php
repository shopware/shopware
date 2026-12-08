<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\Log\Package;

/**
 * Body of the publish-draft and discard-draft actions. `expectedHeadRevisionId` is the draft head revision id as last read; both ids are
 * checked through {@see MutationTarget}, so a missing or malformed one answers the same 400 as on the mutation routes.
 *
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Api\ContentLayoutDraftControllerTest
 */
#[Package('framework')]
final readonly class ContentLayoutDraftTargetRequest
{
    public function __construct(
        public ?string $draftId = null,
        public ?string $expectedHeadRevisionId = null,
    ) {
    }

    public function target(): MutationTarget
    {
        return MutationTarget::draftFromRequest($this->draftId, $this->expectedHeadRevisionId);
    }
}
