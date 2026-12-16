<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\Label\LayoutLabelManager;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * What a label of the Layout overview has: a name and one of the colours of {@see LayoutLabelManager::COLORS}. It is the
 * body of the create and of the update action, and the new label of {@see ContentLayoutLabelAssignRequest}.
 *
 * @internal
 */
#[Package('framework')]
final readonly class ContentLayoutLabelRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255, normalizer: 'trim')]
        public string $name,
        #[Assert\Choice(choices: LayoutLabelManager::COLORS)]
        public string $color,
    ) {
    }
}
