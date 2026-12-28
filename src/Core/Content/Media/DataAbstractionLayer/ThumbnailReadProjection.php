<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\DataAbstractionLayer;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Projection;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\QueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
class ThumbnailReadProjection implements Projection
{
    public function __construct(
        private readonly bool $remoteThumbnailsEnabled = false,
    ) {
    }

    public function project(?Criteria $criteria, EntityDefinition $definition, Field $field, string $root, QueryBuilder $query, Context $context): void
    {
        if ($this->remoteThumbnailsEnabled || $criteria?->hasAssociation('thumbnails')) {
            return;
        }

        $parent = EntityDefinitionQueryHelper::escape($root);
        $alias = EntityDefinitionQueryHelper::escape($root . '.' . $field->getPropertyName());

        $query->addSelect(<<<SQL
            COALESCE((SELECT JSON_ARRAYAGG(JSON_OBJECT(
                'id', LOWER(HEX(t.id)),
                'mediaId', LOWER(HEX(t.media_id)),
                'mediaThumbnailSizeId', LOWER(HEX(t.media_thumbnail_size_id)),
                'width', t.width,
                'height', t.height,
                'path', t.path,
                'customFields', CAST(t.custom_fields AS CHAR CHARACTER SET utf8mb4),
                'createdAt', t.created_at,
                'updatedAt', t.updated_at
            ))
                FROM media_thumbnail t WHERE t.media_id = {$parent}.id), JSON_ARRAY()) AS {$alias}
            SQL);
    }
}
