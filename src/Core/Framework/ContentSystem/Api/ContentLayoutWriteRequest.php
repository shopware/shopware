<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationList;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of the layout write action. Each row names the live revision it replaces in `expectedHeadRevisionId`, or
 * `null` to create the layout from `fields`. A layout appears in one row only: a second row would read the state the
 * first one wrote. A row's `rootAssociations` replaces the layout's list as it is; nothing is derived from `layout`.
 *
 * `fields` admits only the layout's own scalar columns: an association would let the write scope reach the `layout`
 * column of another layout past its row lock and token.
 *
 * @internal
 */
#[Package('framework')]
final readonly class ContentLayoutWriteRequest
{
    /**
     * @param list<array{id: string, expectedHeadRevisionId: string|null, layout: list<mixed>, rootAssociations: list<string>, fields?: array{name?: string, version?: string, rootSource?: string}}> $rows
     */
    public function __construct(
        #[Assert\Count(min: 1)]
        #[Assert\Unique(fields: ['id'], errorPath: 'id')]
        #[Assert\All([
            new Assert\Collection(
                fields: [
                    'id' => [new Assert\NotNull(), new Assert\Type('string'), new Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')],
                    'expectedHeadRevisionId' => new Assert\Required([new Assert\Type('string'), new Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')]),
                    'layout' => [new Assert\NotNull(), new Assert\Type('array')],
                    'rootAssociations' => [new Assert\NotNull(), new RootAssociationList()],
                    'fields' => new Assert\Optional([
                        new Assert\Type('array'),
                        new Assert\Collection(
                            fields: [
                                'name' => new Assert\Optional([new Assert\Type('string')]),
                                'version' => new Assert\Optional([new Assert\Type('string')]),
                                'rootSource' => new Assert\Optional([new Assert\Type('string')]),
                            ],
                            allowExtraFields: false,
                        ),
                    ]),
                ],
                allowExtraFields: false,
            ),
        ])]
        public array $rows,
    ) {
    }
}
