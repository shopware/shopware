<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of the layout write action. Each row names the live revision it replaces in `expectedHeadRevisionId`, or
 * `null` to create the layout from `fields`.
 *
 * @internal
 */
#[Package('framework')]
final readonly class ContentLayoutWriteRequest
{
    /**
     * @param list<array{id: string, expectedHeadRevisionId: string|null, layout: list<mixed>, fields?: array<string, mixed>}> $rows
     */
    public function __construct(
        #[Assert\Count(min: 1)]
        #[Assert\All([
            new Assert\Collection(
                fields: [
                    'id' => [new Assert\NotNull(), new Assert\Type('string'), new Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')],
                    'expectedHeadRevisionId' => new Assert\Required([new Assert\Type('string'), new Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')]),
                    'layout' => [new Assert\NotNull(), new Assert\Type('array')],
                    'fields' => new Assert\Optional([new Assert\Type('array')]),
                ],
                allowExtraFields: false,
            ),
        ])]
        public array $rows,
    ) {
    }
}
