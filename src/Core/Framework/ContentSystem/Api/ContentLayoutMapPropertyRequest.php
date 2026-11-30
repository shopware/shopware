<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @internal
 */
#[Package('framework')]
final readonly class ContentLayoutMapPropertyRequest
{
    use TargetsMutation;

    /**
     * @param array<string, mixed> $source
     */
    public function __construct(
        public string $elementId,
        public string $propertyKey,
        public array $source,
        public ?string $draftId = null,
        public ?string $expectedHeadRevisionId = null,
        #[Assert\Choice(choices: [ConsumerScope::Root->value, ConsumerScope::Item->value])]
        public string $scope = ConsumerScope::Root->value,
    ) {
    }
}
