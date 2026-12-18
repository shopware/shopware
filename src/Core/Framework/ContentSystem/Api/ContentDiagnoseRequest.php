<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationList;
use Shopware\Core\Framework\Log\Package;

/**
 * Envelope DTO for the resolve-and-diagnose action; the raw layout tree stays undecoded so DraftLayoutDecoder
 * remains the single decode path. The optional rootSource enables the resolvability branch; absent it, only
 * well-formedness is checked. The required rootAssociations is the draft's list: its shape is checked, and, only
 * when a rootSource is given, the diagnosis compares the associations its mappings need against it without
 * resolving any path.
 *
 * @internal
 */
#[Package('framework')]
final class ContentDiagnoseRequest
{
    /**
     * @param list<string> $rootAssociations
     * @param array<int|string, mixed> $layout
     */
    public function __construct(
        #[RootAssociationList]
        public readonly array $rootAssociations,
        public readonly array $layout = [],
        public readonly ?string $rootSource = null,
    ) {
    }
}
