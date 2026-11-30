<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Rendering;

use Shopware\Core\Framework\Log\Package;

/**
 * The items a repeated slot renders its content for, in the order the component template loops over them, and the
 * item source whose mapping catalogue resolves against each of them.
 *
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('framework')]
final readonly class RepeatedSlotItems
{
    /**
     * @param list<mixed> $items
     */
    public function __construct(
        public string $itemSource,
        public array $items,
    ) {
    }
}
