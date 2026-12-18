<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Api\Validation\UpdateElementPropertiesNotEmpty;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationList;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Envelope DTO for the update-element-properties mutation action.
 *
 * @internal
 */
#[Package('framework')]
#[UpdateElementPropertiesNotEmpty]
final class UpdateElementPropertiesRequest
{
    /**
     * @param array<int|string, mixed> $layout
     * @param list<string> $rootAssociations
     * @param array<array-key, mixed> $values
     * @param list<string> $removeKeys
     */
    public function __construct(
        public readonly string $elementId,
        #[RootAssociationList]
        public readonly array $rootAssociations,
        public readonly array $layout = [],
        public readonly array $values = [],
        #[Assert\All([new Assert\Type('string'), new Assert\NotBlank()])]
        #[Assert\Unique]
        public readonly array $removeKeys = [],
        public readonly ?string $rootSource = null,
    ) {
    }
}
