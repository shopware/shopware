<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Rendering;

use Shopware\Core\Framework\Log\Package;

/**
 * What one element received for one item of the repeated slot it sits in: the values its item-scoped mappings
 * resolved against that item, and the destinations whose source was missing or empty for it.
 *
 * The two fields read like the matching fields of {@see ContextDelivery}: a key present in `$context` holding
 * `null` is a mapping that resolved an explicit null, and a destination in `$mappingFallbackKeys` may use its
 * authored or loader-resolved value for this item. A rejected mapping appears in neither.
 *
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('framework')]
final readonly class ItemDelivery
{
    /**
     * @param array<string, mixed> $context destination property => value resolved for this item
     * @param list<string> $mappingFallbackKeys item-mapped destinations whose source was missing or empty for this item
     */
    public function __construct(
        public array $context = [],
        public array $mappingFallbackKeys = [],
    ) {
    }
}
