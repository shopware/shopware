<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Product;

use Shopware\Core\Content\Product\DataAbstractionLayer\SearchKeywordUpdater;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;

/**
 * @deprecated tag:v6.8.0 - The decorated updater already respects `shopware.product.search_keyword.indexing`.
 */
#[Package('framework')]
class SearchKeywordReplacement extends SearchKeywordUpdater
{
    /**
     * @internal
     */
    public function __construct(
        private readonly SearchKeywordUpdater $decorated
    ) {
    }

    /**
     * @param array<string> $ids
     */
    // @phpstan-ignore shopware.deprecatedClass (The updater delegates for both feature states.)
    public function update(array $ids, Context $context): void
    {
        $this->decorated->update($ids, $context);
    }

    public function reset(): void
    {
        $this->decorated->reset();
    }
}
