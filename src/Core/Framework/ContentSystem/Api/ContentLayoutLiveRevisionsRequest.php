<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of the live revisions action: the layouts whose live revision a client reads before it loads them.
 *
 * @internal
 */
#[Package('framework')]
final readonly class ContentLayoutLiveRevisionsRequest
{
    /**
     * @param list<string> $ids
     */
    public function __construct(
        #[Assert\Count(min: 1)]
        #[Assert\All([new Assert\NotNull(), new Assert\Type('string'), new Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')])]
        public array $ids,
    ) {
    }
}
