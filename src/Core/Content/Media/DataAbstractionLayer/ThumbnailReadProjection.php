<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\DataAbstractionLayer;

use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Projection;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\QueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Computed;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Runtime;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('discovery')]
class ThumbnailReadProjection implements Projection
{
    public function __construct(
        private readonly MediaThumbnailDefinition $thumbnailDefinition,
        private readonly bool $remoteThumbnailsEnabled = false,
    ) {
    }

    public function project(?Criteria $criteria, EntityDefinition $definition, Field $field, string $root, QueryBuilder $query): void
    {
        if ($this->remoteThumbnailsEnabled || $criteria?->hasAssociation('thumbnails')) {
            return;
        }

        $parent = EntityDefinitionQueryHelper::escape($root);
        $alias = EntityDefinitionQueryHelper::escape($root . '.' . $field->getPropertyName());

        $columns = [];
        foreach ($this->thumbnailDefinition->getFields() as $thumbnailField) {
            if (!$thumbnailField instanceof StorageAware || $thumbnailField->is(Runtime::class) || $thumbnailField->is(Computed::class)) {
                continue;
            }

            $column = 't.' . EntityDefinitionQueryHelper::escape($thumbnailField->getStorageName());
            if ($thumbnailField instanceof IdField || $thumbnailField instanceof FkField) {
                $column = 'LOWER(HEX(' . $column . '))';
            } elseif ($thumbnailField instanceof JsonField) {
                $column = 'CAST(' . $column . ' AS CHAR CHARACTER SET utf8mb4)';
            }

            $columns[] = $query->createNamedParameter($thumbnailField->getPropertyName()) . ', ' . $column;
        }
        $projection = implode(', ', $columns);

        $query->addSelect(<<<SQL
            COALESCE((SELECT JSON_ARRAYAGG(JSON_OBJECT({$projection}))
                FROM media_thumbnail t WHERE t.media_id = {$parent}.id), JSON_ARRAY()) AS {$alias}
            SQL);
    }

    public function hydrate(Entity $entity, EntityDefinition $definition, Field $field, string $root, array $row): void
    {
        /** @var list<array<string, mixed>>|null $rows */
        $rows = $definition->decode($field->getPropertyName(), $row[$root . '.' . $field->getPropertyName()]);
        $decodedRows = [];
        foreach ($rows ?? [] as $values) {
            $decoded = [];
            foreach ($values as $property => $value) {
                $thumbnailField = $this->thumbnailDefinition->getField($property);
                \assert($thumbnailField !== null);
                if ($value !== null && ($thumbnailField instanceof IdField || $thumbnailField instanceof FkField)) {
                    $value = Uuid::fromHexToBytes($value);
                }
                $decoded[$property] = $thumbnailField->getSerializer()->decode($thumbnailField, $value);
            }

            $decodedRows[] = $decoded;
        }

        $entity->assign([$field->getPropertyName() => $decodedRows]);
    }
}
