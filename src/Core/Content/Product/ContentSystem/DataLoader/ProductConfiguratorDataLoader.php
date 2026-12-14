<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\ContentSystem\DataLoader;

use Shopware\Core\Content\Product\DataAbstractionLayer\VariantListingConfig;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\Detail\PartialProductConfiguratorLoader;
use Shopware\Core\Content\Product\SalesChannel\Detail\ProductConfiguratorProductData;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductCollection;
use Shopware\Core\Content\Property\PropertyGroupCollection;
use Shopware\Core\Framework\ContentSystem\Cache\EntityCacheTagResolver;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\AbstractContentDataLoader;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ConfigKeyKind;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ConfigKeySpecification;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\ContentDataLoaderResult;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\LoaderConfigSpecification;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\LoaderInputs;
use Shopware\Core\Framework\ContentSystem\Layout\Element\DataRequirement\DataRequirement;
use Shopware\Core\Framework\DataAbstractionLayer\Cache\EntityCacheKeyGenerator;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

use function Symfony\Component\String\u;

/**
 * @internal
 *
 * @final
 *
 * @extends AbstractContentDataLoader<PropertyGroupCollection>
 */
#[Package('discovery')]
class ProductConfiguratorDataLoader extends AbstractContentDataLoader
{
    public const SOURCE = 'product_configurator';

    /**
     * @param SalesChannelRepository<SalesChannelProductCollection> $productRepository
     */
    public function __construct(
        private readonly PartialProductConfiguratorLoader $configuratorLoader,
        private readonly SalesChannelRepository $productRepository,
        private readonly EntityCacheTagResolver $cacheTagResolver,
    ) {
    }

    public static function getRequirementType(): string
    {
        return self::SOURCE;
    }

    public function configSpecification(): LoaderConfigSpecification
    {
        return new LoaderConfigSpecification([
            new ConfigKeySpecification(
                'productId',
                ConfigKeyKind::PropertyReference,
                'string',
                required: false,
                hasDefault: true,
                default: 'productId',
            ),
        ]);
    }

    /**
     * Data provided through the page context is not available to data loaders; this
     * loader receives the resolved product ID instead of the product entity. It loads the
     * required product fields by ID and adapts the PartialEntity for ProductConfiguratorLoader
     * to avoid a full product load and its regular loaded events.
     */
    public function load(
        LoaderInputs $inputs,
        DataRequirement $requirement,
        SalesChannelContext $context,
        Request $request
    ): ContentDataLoaderResult {
        $productId = $inputs->stringOrNull('productId');
        if ($productId === null) {
            return ContentDataLoaderResult::noLookup();
        }

        $productId = u($productId)->lower()->toString();

        // An unsubstituted placeholder or a `productId` query parameter that is no id passes
        // LoaderInputResolver::dereference() untouched; guard after the lowercase (Uuid::VALID_PATTERN is
        // lowercase-only) instead of reaching Uuid::fromHexToBytes() in the product search.
        if (!Uuid::isValid($productId)) {
            return ContentDataLoaderResult::noLookup();
        }

        $criteria = (new Criteria([$productId]))->addFields([
            'id',
            'parentId',
            'optionIds',
            'variantListingConfig',
        ]);

        // Any ShopwareHttpException degrades the element to foundNothing() with the product tag, so a later
        // change of the product invalidates the empty result; everything else propagates, matching the
        // degradation boundary in Framework/ContentSystem/Hydration/DataLoader/README.md.
        try {
            /** @var PartialEntity|null $entity */
            $entity = $this->productRepository->search($criteria, $context)->getEntities()->first();
        } catch (ShopwareHttpException) {
            return $this->foundNothing($productId);
        }

        if (!$entity instanceof PartialEntity) {
            return $this->foundNothing($productId);
        }

        /** @var ?string $parentId */
        $parentId = $entity->get('parentId');
        /** @var ?array<string> $optionIds */
        $optionIds = $entity->get('optionIds');
        /** @var ?VariantListingConfig $variantListingConfig */
        $variantListingConfig = $entity->get('variantListingConfig');

        $parentId ??= $entity->getId();
        $productData = new ProductConfiguratorProductData(
            $entity->getId(),
            $parentId,
            $optionIds,
            $variantListingConfig,
        );

        // The product was found, so the empty result carries the same tag as the success path below.
        try {
            $groups = $this->configuratorLoader->load($productData, $context);
        } catch (ShopwareHttpException) {
            return ContentDataLoaderResult::foundNothing(EntityCacheKeyGenerator::buildProductTag($parentId));
        }

        return ContentDataLoaderResult::cached(
            $groups,
            EntityCacheKeyGenerator::buildProductTag($parentId)
        );
    }

    /**
     * The tag of the requested product, plus its parent's product tag when it is a variant, covers the empty
     * result: the platform invalidates a variant write only through the parent's tag.
     */
    private function foundNothing(string $productId): ContentDataLoaderResult
    {
        return ContentDataLoaderResult::foundNothing(
            EntityCacheKeyGenerator::buildProductTag($productId),
            ...$this->cacheTagResolver->resolveParentTags(ProductDefinition::ENTITY_NAME, [$productId]),
        );
    }
}
