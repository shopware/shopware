<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutCreator;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewKind;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of the create action. `kind` is the root source of the new layout, one of {@see LayoutOverviewKind}: a product
 * template, a category template or a page. Only a page takes `url` and `salesChannelIds`, which its landing page gets; a template that carries one of
 * them is rejected rather than created without it.
 *
 * `name` and `url` are validated without the spaces around them, because {@see LayoutCreator} stores them without.
 *
 * @internal
 */
#[Package('framework')]
final readonly class ContentLayoutCreateRequest
{
    /**
     * @param list<string>|null $salesChannelIds
     */
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255, normalizer: 'trim')]
        public string $name,
        #[Assert\Choice(callback: [LayoutOverviewKind::class, 'values'])]
        public string $kind,
        #[Assert\Length(max: 255, normalizer: 'trim')]
        public ?string $url = null,
        #[Assert\Count(max: LayoutOverviewQuery::MAX_IDS_PER_LIST)]
        #[Assert\All([new Assert\Type('string'), new Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')])]
        #[Assert\Unique]
        public ?array $salesChannelIds = null,
    ) {
    }

    #[Assert\Callback]
    public function validatePageFields(ExecutionContextInterface $context): void
    {
        $validator = $context->getValidator()->inContext($context);

        if ($this->isPage()) {
            $validator->atPath('url')->validate($this->url, new Assert\NotBlank(normalizer: 'trim'));
            $validator->atPath('salesChannelIds')->validate($this->salesChannelIds, new Assert\NotBlank());

            return;
        }

        $validator->atPath('url')->validate($this->url, new Assert\IsNull());
        $validator->atPath('salesChannelIds')->validate($this->salesChannelIds, new Assert\IsNull());
    }

    public function isPage(): bool
    {
        return $this->kind === LayoutOverviewKind::Page->value;
    }
}
