<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Cache;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Cms\CmsPageDefinition;
use Shopware\Core\Content\LandingPage\LandingPageDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\ProductStream\ProductStreamDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Cache\EntityCacheKeyGenerator;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Resolves cache tags for entities based on the existing cache invalidation system.
 *
 * `resolve()` returns the tag of an entity, or null for an entity without a tag pattern.
 * `resolveRelated()` returns the parent and manufacturer tags that `ProductDetailRoute` records for a product, or [] for another entity.
 * `resolveParentTags()` returns the parent's product tag of each requested product id that has a parent row, or [] for another entity.
 *
 * @internal
 *
 * @final
 */
#[Package('framework')]
class EntityCacheTagResolver
{
    /**
     * @var array<string, string>
     */
    private const TAG_PATTERNS = [
        ProductDefinition::ENTITY_NAME => 'product-',
        CategoryDefinition::ENTITY_NAME => 'category-route-',
        LandingPageDefinition::ENTITY_NAME => 'landing-page-route-',
        CmsPageDefinition::ENTITY_NAME => 'cms-page-',
        ProductStreamDefinition::ENTITY_NAME => 'product-stream-',
    ];

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function resolve(EntityDefinition $definition, string $primaryKey): ?string
    {
        $entityName = $definition->getEntityName();

        $prefix = self::TAG_PATTERNS[$entityName] ?? null;

        if ($prefix === null) {
            return null;
        }

        return $prefix . $primaryKey;
    }

    /**
     * @return list<string>
     */
    public function resolveRelated(Entity $entity): array
    {
        if (!$entity instanceof ProductEntity) {
            return [];
        }

        $tags = [];

        $parentId = $entity->getParentId();
        if ($parentId !== null) {
            $tags[] = EntityCacheKeyGenerator::buildProductTag($parentId);
        }

        $manufacturerId = $entity->getManufacturerId();
        if ($manufacturerId !== null) {
            $tags[] = EntityCacheKeyGenerator::buildManufacturerTag($manufacturerId);
        }

        return $tags;
    }

    /**
     * The platform invalidates a variant write only through its parent's product tag, so a lookup that missed a
     * variant, for example an inactive one, records the parent's tag too. Reads the live-version `product` rows
     * directly, because the sales-channel lookup excludes the variant that missed. The query resolves the parent
     * like `getParentIds()` of the platform's `Shopware\Core\Framework\Adapter\Cache\CacheInvalidationSubscriber`,
     * from the live-version `parent_id`. Unlike that query, it returns no row for a product without a parent, whose
     * own tag the caller records already. A change to how that query resolves the parent needs the same change here.
     *
     * @param list<string> $ids
     *
     * @return list<string>
     */
    public function resolveParentTags(string $entityName, array $ids): array
    {
        if ($entityName !== ProductDefinition::ENTITY_NAME || $ids === []) {
            return [];
        }

        $parentIds = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT LOWER(HEX(parent_id)) FROM product WHERE id IN (:ids) AND version_id = :versionId AND parent_id IS NOT NULL',
            ['ids' => Uuid::fromHexToBytesList($ids), 'versionId' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            ['ids' => ArrayParameterType::BINARY]
        );

        $tags = [];
        foreach ($parentIds as $parentId) {
            $tags[] = EntityCacheKeyGenerator::buildProductTag((string) $parentId);
        }

        return $tags;
    }
}
