<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Dbal;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;

/**
 * Supplies a field from SQL expressions instead of its usual column accessor.
 * Attach `Projected` flag with the projector's service ID and use `Computed` flag when the field should be read-only.
 * Register the projector with the shopware.dal.projection service tag for lazy resolution.
 * The reader calls project() when selecting the field; its ordinary field serializer decodes the result.
 * Fields with `ApiCriteriaAware` keep using their ordinary accessor builder for criteria.
 * A projector can omit the select when another read path, such as an explicit association, takes precedence.
 *
 * @internal
 */
#[Package('framework')]
interface Projection
{
    /**
     * Add the select under the usual root.property alias, or omit it for this read.
     * Honor the context's inheritance setting when projecting inherited values.
     */
    public function project(?Criteria $criteria, EntityDefinition $definition, Field $field, string $root, QueryBuilder $query, Context $context): void;
}
