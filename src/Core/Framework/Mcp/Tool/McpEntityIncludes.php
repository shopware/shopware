<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Extension;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;

/**
 * @experimental stableVersion:v6.8.0
 *
 * Builds smart default `includes` for entity tool responses.
 *
 * When the caller hasn't specified `includes` in the criteria, this trait introspects
 * the EntityDefinition and the criteria's requested associations to build a focused
 * includes map. All scalar fields are kept, but only explicitly requested associations
 * are included -- stripping auto-loaded noise like thumbnails, extensions, and translated duplicates.
 *
 * The `translated` pseudo-field is always injected for entities with translated fields,
 * ensuring inherited/resolved values (e.g. variant product names) are never lost.
 *
 * `translated` is a plain array on the entity, so the encoder keeps or drops it as a whole. When the caller
 * narrows an entity with `includes`, `narrowTranslated()` cuts the injected block down to the translated fields
 * the caller asked for, after encoding.
 */
#[Package('framework')]
trait McpEntityIncludes
{
    /**
     * Single entry point for tools. Applies smart default includes when none are
     * provided, and ensures `translated` is present for entities with translated fields.
     *
     * @return list<string> names of the entities whose `translated` block was injected on top of caller includes;
     *                      pass it to `narrowTranslated()` after encoding. Empty when the defaults were built,
     *                      and for entities where the caller listed `translated` themselves.
     */
    private function applyDefaultIncludes(EntityDefinition $definition, Criteria $criteria): array
    {
        if ($criteria->getIncludes() === null) {
            $criteria->setIncludes($this->buildDefaultIncludes($definition, $criteria));

            return [];
        }

        return $this->ensureTranslatedIncludes($definition, $criteria);
    }

    /**
     * Cuts the injected `translated` block of an encoded entity (and of its encoded associations) down to the
     * fields the caller listed in `includes`. A `translated` block that ends up empty is dropped.
     * Associations with the `Extension` flag are looked up under `extensions`, where the encoder puts them.
     *
     * @param array<string, mixed> $encoded one encoded entity
     * @param list<string> $narrowedEntities the result of `applyDefaultIncludes()`
     *
     * @return array<string, mixed>
     */
    private function narrowTranslated(array $encoded, EntityDefinition $definition, Criteria $criteria, array $narrowedEntities): array
    {
        $includes = $criteria->getIncludes();

        if ($narrowedEntities === [] || $includes === null) {
            return $encoded;
        }

        return $this->narrowTranslatedRecursive($encoded, $definition, $criteria, $includes, $narrowedEntities);
    }

    /**
     * @param array<string, mixed> $encoded
     * @param array<string, list<string>> $includes
     * @param list<string> $narrowedEntities
     *
     * @return array<string, mixed>
     */
    private function narrowTranslatedRecursive(array $encoded, EntityDefinition $definition, Criteria $criteria, array $includes, array $narrowedEntities): array
    {
        $entityName = $definition->getEntityName();

        if (\in_array($entityName, $narrowedEntities, true) && isset($includes[$entityName], $encoded['translated']) && \is_array($encoded['translated'])) {
            $translated = array_intersect_key($encoded['translated'], array_flip($includes[$entityName]));

            if ($translated === []) {
                unset($encoded['translated']);
            } else {
                $encoded['translated'] = $translated;
            }
        }

        foreach ($criteria->getAssociations() as $name => $assocCriteria) {
            $field = $definition->getField($name);
            if (!$field instanceof AssociationField) {
                continue;
            }

            // the encoder nests associations with the `Extension` flag under `extensions`
            if ($field->is(Extension::class)) {
                if (isset($encoded['extensions']) && \is_array($encoded['extensions']) && isset($encoded['extensions'][$name]) && \is_array($encoded['extensions'][$name])) {
                    $encoded['extensions'][$name] = $this->narrowTranslatedAssociation($encoded['extensions'][$name], $field, $assocCriteria, $includes, $narrowedEntities);
                }

                continue;
            }

            if (isset($encoded[$name]) && \is_array($encoded[$name])) {
                $encoded[$name] = $this->narrowTranslatedAssociation($encoded[$name], $field, $assocCriteria, $includes, $narrowedEntities);
            }
        }

        return $encoded;
    }

    /**
     * @param array<mixed> $encoded one encoded entity for a to-one association, a list of them for a to-many one
     * @param array<string, list<string>> $includes
     * @param list<string> $narrowedEntities
     *
     * @return array<mixed>
     */
    private function narrowTranslatedAssociation(array $encoded, AssociationField $field, Criteria $criteria, array $includes, array $narrowedEntities): array
    {
        $refDef = $field instanceof ManyToManyAssociationField
            ? $field->getToManyReferenceDefinition()
            : $field->getReferenceDefinition();

        if (!$field instanceof OneToManyAssociationField && !$field instanceof ManyToManyAssociationField) {
            /** @var array<string, mixed> $encoded */
            return $this->narrowTranslatedRecursive($encoded, $refDef, $criteria, $includes, $narrowedEntities);
        }

        foreach ($encoded as $index => $row) {
            if (\is_array($row)) {
                $encoded[$index] = $this->narrowTranslatedRecursive($row, $refDef, $criteria, $includes, $narrowedEntities);
            }
        }

        return $encoded;
    }

    /**
     * @return array<string, list<string>>
     */
    private function buildDefaultIncludes(EntityDefinition $definition, Criteria $criteria): array
    {
        $includes = [];
        $this->collectIncludes($includes, $definition, $criteria);

        return $includes;
    }

    /**
     * Injects `translated` into user-provided includes for entities with translated fields.
     *
     * @return list<string> names of the entities `translated` was injected for
     */
    private function ensureTranslatedIncludes(EntityDefinition $definition, Criteria $criteria): array
    {
        $includes = $criteria->getIncludes();
        \assert($includes !== null, 'ensureTranslatedIncludes is only called when includes are set');

        $injected = [];
        $this->addTranslatedToIncludes($includes, $definition, $criteria, $injected);
        $criteria->setIncludes($includes);

        return $injected;
    }

    /**
     * @param array<string, list<string>> $includes
     */
    private function collectIncludes(array &$includes, EntityDefinition $definition, Criteria $criteria): void
    {
        $entityName = $definition->getEntityName();

        if (isset($includes[$entityName])) {
            return;
        }

        $fields = [];
        $hasTranslatedFields = false;

        foreach ($definition->getFields() as $field) {
            if ($field instanceof AssociationField) {
                if ($criteria->hasAssociation($field->getPropertyName())) {
                    $fields[] = $field->getPropertyName();

                    $refDef = $field instanceof ManyToManyAssociationField
                        ? $field->getToManyReferenceDefinition()
                        : $field->getReferenceDefinition();

                    $this->collectIncludes(
                        $includes,
                        $refDef,
                        $criteria->getAssociation($field->getPropertyName()),
                    );
                }

                continue;
            }

            if ($field instanceof TranslatedField) {
                $hasTranslatedFields = true;
            }

            $fields[] = $field->getPropertyName();
        }

        if ($hasTranslatedFields) {
            $fields[] = 'translated';
        }

        $includes[$entityName] = $fields;
    }

    /**
     * @param array<string, list<string>> $includes
     * @param list<string> $injected
     */
    private function addTranslatedToIncludes(array &$includes, EntityDefinition $definition, Criteria $criteria, array &$injected): void
    {
        $entityName = $definition->getEntityName();

        if (!isset($includes[$entityName])) {
            return;
        }

        if ($this->hasTranslatedFields($definition) && !\in_array('translated', $includes[$entityName], true)) {
            $includes[$entityName][] = 'translated';
            $injected[] = $entityName;
        }

        foreach ($criteria->getAssociations() as $name => $assocCriteria) {
            $field = $definition->getField($name);
            if (!$field instanceof AssociationField) {
                continue;
            }

            $refDef = $field instanceof ManyToManyAssociationField
                ? $field->getToManyReferenceDefinition()
                : $field->getReferenceDefinition();

            $this->addTranslatedToIncludes($includes, $refDef, $assocCriteria, $injected);
        }
    }

    private function hasTranslatedFields(EntityDefinition $definition): bool
    {
        foreach ($definition->getFields() as $field) {
            if ($field instanceof TranslatedField) {
                return true;
            }
        }

        return false;
    }
}
