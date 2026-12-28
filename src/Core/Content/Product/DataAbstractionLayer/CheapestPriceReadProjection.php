<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\DataAbstractionLayer;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Projection;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\QueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Inherited;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;

/**
 * Temporary read fallback until the legacy cheapest-price column is removed in 6.9.
 *
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Content\Product\DataAbstractionLayer\CheapestPrice\CheapestPriceStorageTest
 */
#[Package('framework')]
class CheapestPriceReadProjection implements Projection
{
    public function project(?Criteria $criteria, EntityDefinition $definition, Field $field, string $root, QueryBuilder $query, Context $context): void
    {
        $accessor = $this->buildStorageAccessor($root);
        $parent = $definition->getFields()->get('parent');
        if ($parent !== null && $definition->isInheritanceAware() && $field->is(Inherited::class) && $context->considerInheritance()) {
            $accessor = \sprintf('COALESCE(%s, %s)', $accessor, $this->buildStorageAccessor($root . '.' . $parent->getPropertyName()));
        }

        $alias = EntityDefinitionQueryHelper::escape($root . '.' . $field->getPropertyName());
        $query->addSelect($accessor . ' AS ' . $alias);
    }

    private function buildStorageAccessor(string $root): string
    {
        $root = EntityDefinitionQueryHelper::escape($root);

        // Keep serialized bytes intact even when the connection converts text results.
        return \sprintf('COALESCE(CAST(%1$s.cheapest_price AS BINARY), %1$s.cheapest_price_blob)', $root);
    }
}
