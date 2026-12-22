<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
final readonly class DefaultTaxRatesRewrite
{
    /**
     * @param array<string, mixed> $dataset
     * @param list<string> $changes what differs from the dataset the rewrite started from, one line each
     */
    public function __construct(
        public array $dataset,
        public array $changes,
    ) {
    }
}
