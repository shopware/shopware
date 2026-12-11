<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Content\Category\Aggregate\CategoryContentLayout\CategoryContentLayoutDefinition;
use Shopware\Core\Content\LandingPage\Aggregate\LandingPageContentLayout\LandingPageContentLayoutDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductContentLayout\ProductContentLayoutDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of the create action. `kind` is the root source of the new layout: a product template, a category template or
 * a page. Only a page takes `url` and `salesChannelIds`, which its landing page gets; a template that carries one of
 * them is rejected rather than created without it.
 *
 * @internal
 */
#[Package('framework')]
final readonly class ContentLayoutCreateRequest
{
    public const KIND_PAGE = LandingPageContentLayoutDefinition::CONTENT_LAYOUT_ENTITY_TYPE;

    public const KINDS = [
        ProductContentLayoutDefinition::CONTENT_LAYOUT_ENTITY_TYPE,
        CategoryContentLayoutDefinition::CONTENT_LAYOUT_ENTITY_TYPE,
        self::KIND_PAGE,
    ];

    /**
     * @param list<string>|null $salesChannelIds
     */
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255, normalizer: 'trim')]
        public string $name,
        #[Assert\Choice(choices: self::KINDS)]
        public string $kind,
        #[Assert\Length(max: 255)]
        public ?string $url = null,
        #[Assert\All([new Assert\Type('string'), new Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')])]
        #[Assert\Unique]
        public ?array $salesChannelIds = null,
    ) {
    }

    #[Assert\Callback]
    public function validatePageFields(ExecutionContextInterface $context): void
    {
        $validator = $context->getValidator()->inContext($context);

        if ($this->kind === self::KIND_PAGE) {
            $validator->atPath('url')->validate($this->url, new Assert\NotBlank(normalizer: 'trim'));
            $validator->atPath('salesChannelIds')->validate($this->salesChannelIds, new Assert\NotBlank());

            return;
        }

        $validator->atPath('url')->validate($this->url, new Assert\IsNull());
        $validator->atPath('salesChannelIds')->validate($this->salesChannelIds, new Assert\IsNull());
    }
}
