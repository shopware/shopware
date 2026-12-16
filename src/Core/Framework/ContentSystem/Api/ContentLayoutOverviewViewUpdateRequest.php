<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of the update action of a saved view of the Layout overview. A field that is left out or `null` keeps its
 * value, so a rename sends only `name`. The fields have the rules of {@see ContentLayoutOverviewViewRequest}.
 *
 * @internal
 */
#[Package('framework')]
final readonly class ContentLayoutOverviewViewUpdateRequest
{
    /**
     * @param array<string, mixed>|null $state
     */
    public function __construct(
        #[Assert\NotBlank(allowNull: true, normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        public ?string $name = null,
        public ?array $state = null,
        public ?bool $shared = null,
    ) {
    }

    #[Assert\Callback]
    public function validateState(ExecutionContextInterface $context): void
    {
        if ($this->state === null) {
            return;
        }

        ContentLayoutOverviewViewRequest::validateStateValue($this->state, $context);
    }
}
