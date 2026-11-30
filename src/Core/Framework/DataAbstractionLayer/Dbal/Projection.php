<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Dbal;

use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;

/**
 * Supplies a computed field from SQL expressions instead of a physical column.
 * Attach Projected with the projector's service ID to the field, alongside Computed.
 * Register the projector with the shopware.dal.projection service tag for lazy resolution.
 * The reader calls project() when selecting the field; the hydrator calls hydrate() when its alias is present.
 * A projector can omit the select when another read path, such as an explicit association, takes precedence.
 *
 * @internal
 */
#[Package('framework')]
interface Projection
{
    /**
     * Add the select under the usual root.property alias, or omit it for this read.
     */
    public function project(?Criteria $criteria, EntityDefinition $definition, Field $field, string $root, QueryBuilder $query): void;

    /**
     * Hydrate the selected value and any derived entity properties before loaded events run.
     * Called after ordinary fields have been assigned, including for generated hydrators and partial entities.
     *
     * @param array<string, mixed> $row The SQL row, keyed by root.property aliases
     */
    public function hydrate(Entity $entity, EntityDefinition $definition, Field $field, string $root, array $row): void;
}
