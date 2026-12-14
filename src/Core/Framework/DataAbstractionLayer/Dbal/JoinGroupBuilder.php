<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Dbal;

use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Inherited;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ReverseInherited;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\SingleFieldFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class JoinGroupBuilder
{
    private const NOT_RELEVANT = 'not-relevant';

    /**
     * For the sql implementation of the DAL, we have to detect how often we have to join an association.
     * This function groups the provided filters. For each generated `JoinGroup`, the sql implementation will
     * create an additional join to the association with the contained filters of the `JoinGroup`.
     *
     * This function follows the following logic
     * - Filters will be analyzed recursive
     * - Filters inside a `multi-filter` will be grouped together
     * - A `JoinGroup` is generated when a to-many association is filtered with a `not-filter`
     * - A `JoinGroup` is generated when a to-many association is filtered by more than one `multi-filter`
     * - With `$useExists`, filter-only associations also use a join group, including absence checks
     * - Nullable values and associations needed outside the filters retain their existing join behavior
     *
     * @param list<Filter> $filters
     * @param list<string> $additionalFields
     * @param list<string> $keepJoined
     *
     * @return list<Filter>
     */
    public function group(array $filters, EntityDefinition $definition, array $additionalFields = [], bool $useExists = false, array $keepJoined = []): array
    {
        if ($useExists) {
            $keepJoined = array_merge($keepJoined, $this->getRequiredJoins($filters, $definition));
        }

        $mapped = $this->recursion($filters, $definition, MultiFilter::CONNECTION_AND, false);

        $new = [];
        if (\array_key_exists(self::NOT_RELEVANT, $mapped)) {
            $new = $mapped[self::NOT_RELEVANT];
            unset($mapped[self::NOT_RELEVANT]);
        }

        if ($useExists) {
            foreach ($new as $key => $filter) {
                if (!$filter instanceof SingleFieldFilter || !$this->isEmptyFilter($filter)) {
                    continue;
                }

                $path = $this->findToManyPath($filter, $definition);
                if ($path === null || \in_array($path, $keepJoined, true)) {
                    continue;
                }

                $new[$key] = new JoinGroup([$filter], $path, '_empty_' . $key, MultiFilter::CONNECTION_AND, empty: true);
            }
        }

        $duplicates = $this->getDuplicates($mapped, $additionalFields);

        $level = 1;
        foreach ($mapped as $groups) {
            $operator = $groups['operator'];
            $negated = $groups['negated'];

            unset($groups['operator'], $groups['negated']);

            foreach ($groups as $path => $groupFilters) {
                $relevant = \in_array($path, $duplicates, true) || $negated
                    || ($useExists && !\in_array($path, $keepJoined, true));

                if (!$relevant) {
                    $new = array_merge($new, $groupFilters);

                    continue;
                }

                if (!\is_string($operator)) {
                    continue;
                }

                $new[] = new JoinGroup($groupFilters, $path, '_' . $level, $operator);
                ++$level;
            }
        }

        return $new;
    }

    /**
     * Returns the path to the first to-many association of an accessor.
     */
    public static function findAssociationPath(EntityDefinition $definition, string $accessor): ?string
    {
        $fields = EntityDefinitionQueryHelper::getFieldsOfAccessor($definition, $accessor, false);
        $path = [$definition->getEntityName()];
        foreach ($fields as $field) {
            if (!$field instanceof AssociationField) {
                break;
            }
            $path[] = $field->getPropertyName();
            if ($field instanceof ManyToManyAssociationField || $field instanceof OneToManyAssociationField) {
                return implode('.', $path);
            }
        }

        return null;
    }

    /**
     * XOR, nullable values and null checks below another association need the original joined rows.
     * Only the primary key of the first to-many association represents absence of that association.
     *
     * @param array<Filter> $filters
     *
     * @return list<string>
     */
    private function getRequiredJoins(array $filters, EntityDefinition $definition): array
    {
        $paths = [];
        foreach ($filters as $filter) {
            if ($filter instanceof MultiFilter) {
                if ($filter->getOperator() === MultiFilter::CONNECTION_XOR) {
                    foreach ($filter->getFields() as $accessor) {
                        $path = self::findAssociationPath($definition, $accessor);
                        if ($path !== null) {
                            $paths[] = $path;
                        }
                    }
                }

                $paths = array_merge($paths, $this->getRequiredJoins($filter->getQueries(), $definition));

                continue;
            }

            if (!$filter instanceof SingleFieldFilter) {
                continue;
            }

            $path = $this->findToManyPath($filter, $definition);
            if ($path === null) {
                continue;
            }

            $fields = EntityDefinitionQueryHelper::getFieldsOfAccessor($definition, $filter->getField(), false);
            // Inherited to-one ancestors need the regular resolver's source and reference expressions.
            foreach ($fields as $ancestor) {
                if ($ancestor instanceof OneToManyAssociationField || $ancestor instanceof ManyToManyAssociationField) {
                    break;
                }
                if ($ancestor instanceof AssociationField && ($ancestor->is(Inherited::class) || $ancestor->is(ReverseInherited::class))) {
                    $paths[] = $path;
                }
            }

            if ($filter instanceof EqualsAnyFilter && \in_array(null, $filter->getValue(), true)) {
                $paths[] = $path;

                continue;
            }

            if (!$filter instanceof EqualsFilter || $filter->getValue() !== null) {
                continue;
            }

            $field = array_pop($fields);
            \assert($field !== null);
            $association = array_pop($fields);
            if (!$field->is(PrimaryKey::class) || (!$association instanceof OneToManyAssociationField && !$association instanceof ManyToManyAssociationField)) {
                $paths[] = $path;

                continue;
            }

            foreach ($fields as $ancestor) {
                if ($ancestor instanceof OneToManyAssociationField || $ancestor instanceof ManyToManyAssociationField) {
                    $paths[] = $path;
                }
            }
        }

        return $paths;
    }

    /**
     * @param array<Filter> $filters
     *
     * @return array{self::NOT_RELEVANT?: list<Filter>, ...<string, array{operator: MultiFilter::CONNECTION_*, negated: bool, ...<string, list<SingleFieldFilter>>}>}
     */
    private function recursion(array $filters, EntityDefinition $definition, string $operator, bool $negated): array
    {
        $mapped = [];

        // for each nesting level we need an own group to keep the mathematical logic
        $prefix = Uuid::randomHex();

        foreach ($filters as $filter) {
            if ($filter instanceof MultiFilter) {
                $nested = $this->recursion($filter->getQueries(), $definition, $filter->getOperator(), $filter instanceof NotFilter || $negated);
                $mapped = array_merge_recursive($mapped, $nested);

                continue;
            }

            if (!$filter instanceof SingleFieldFilter) {
                // this case should never happen, because all core filters are an instead of SingleFieldFilter or MultiFilter
                $mapped[self::NOT_RELEVANT][] = $filter;

                continue;
            }

            // A previous build may have cached an EXISTS predicate, even if this build now needs a join.
            $filter->resetResolved();

            // find the first to many association path
            $association = $this->findToManyPath($filter, $definition);
            if ($association === null) {
                // filters which not point to a to-many association are not relevant
                $mapped[self::NOT_RELEVANT][] = $filter;

                continue;
            }

            // checks if the current filter should check if the records has entries for the to many association
            if ($this->isEmptyFilter($filter)) {
                $mapped[self::NOT_RELEVANT][] = $filter;

                continue;
            }

            $mapped[$prefix][$association][] = $filter;
        }

        if (isset($mapped[$prefix])) {
            $mapped[$prefix]['operator'] = $operator;
            $mapped[$prefix]['negated'] = $negated;
        }

        return $mapped;
    }

    private function findToManyPath(SingleFieldFilter $filter, EntityDefinition $definition): ?string
    {
        $fields = EntityDefinitionQueryHelper::getFieldsOfAccessor($definition, $filter->getField(), false);

        if ($fields === []) {
            return null;
        }

        $field = array_pop($fields);

        $filter->setIsPrimary($field->is(PrimaryKey::class));

        return self::findAssociationPath($definition, $filter->getField());
    }

    private function isEmptyFilter(SingleFieldFilter $filter): bool
    {
        if (!$filter instanceof EqualsFilter) {
            return false;
        }

        if (!$filter->isPrimary()) {
            return false;
        }

        return $filter->getValue() === null;
    }

    /**
     * @param array<string, array<string, mixed>> $mapped
     * @param list<string> $fields
     *
     * @return list<string>
     */
    private function getDuplicates(array $mapped, array $fields): array
    {
        $paths = $fields;
        foreach ($mapped as $groups) {
            unset($groups['operator'], $groups['negated']);

            $paths = [...$paths, ...array_keys($groups)];
        }
        $duplicates = array_count_values($paths);

        $duplicates = array_filter($duplicates, static fn (int $count): bool => $count > 1);

        return array_keys($duplicates);
    }
}
