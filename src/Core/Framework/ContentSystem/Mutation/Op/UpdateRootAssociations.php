<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mutation\Op;

use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Mutation\AbstractLayoutMutation;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationPipeline;
use Shopware\Core\Framework\Log\Package;

/**
 * Edits the layout's root associations and no element: {@see MutationPipeline} removes the `remove` paths first and
 * appends the missing `add` paths second, so a path in both lists ends up listed.
 *
 * @internal
 */
#[Package('framework')]
final class UpdateRootAssociations extends AbstractLayoutMutation
{
    /**
     * @param list<string> $add
     * @param list<string> $remove
     */
    public function __construct(
        private readonly array $add,
        private readonly array $remove,
    ) {
    }

    public function apply(StoredTree $tree): StoredTree
    {
        return $tree;
    }

    /**
     * @return list<string>
     */
    public function requestedRootAssociations(): array
    {
        return $this->add;
    }

    /**
     * @return list<string>
     */
    public function removedRootAssociations(): array
    {
        return $this->remove;
    }
}
