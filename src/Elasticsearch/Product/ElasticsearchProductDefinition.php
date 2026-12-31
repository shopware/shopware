<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Product;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use OpenSearchDSL\BuilderInterface;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\SqlHelper;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageLoaderInterface;
use Shopware\Core\System\Language\SalesChannelLanguageLoader;
use Shopware\Elasticsearch\Framework\AbstractElasticsearchDefinition;
use Shopware\Elasticsearch\Framework\ElasticsearchFieldBuilder;
use Shopware\Elasticsearch\Framework\ElasticsearchFieldMapper;
use Shopware\Elasticsearch\Framework\ElasticsearchIndexingUtils;

/**
 * @internal
 */
#[Package('framework')]
class ElasticsearchProductDefinition extends AbstractElasticsearchDefinition
{
    /**
     * @internal
     */
    public function __construct(
        private readonly EntityDefinition $definition,
        private readonly Connection $connection,
        private readonly AbstractProductSearchQueryBuilder $searchQueryBuilder,
        private readonly ElasticsearchFieldBuilder $fieldBuilder,
        private readonly ElasticsearchFieldMapper $fieldMapper,
        private readonly SalesChannelLanguageLoader $salesChannelLanguageLoader,
        private readonly bool $excludeSource,
        private readonly string $environment,
        private readonly LanguageLoaderInterface $languageLoader
    ) {
    }

    public function getEntityDefinition(): EntityDefinition
    {
        return $this->definition;
    }

    /**
     * {@inheritdoc}
     */
    public function getMapping(Context $context): array
    {
        $languageFields = $this->fieldBuilder->translated(self::buildTextFieldConfig());
        $languageFieldsWithLengthNorm = $this->fieldBuilder->translated(self::buildTextFieldConfig(lengthNorm: true));
        $technicalLanguageFieldsWithExact = $this->fieldBuilder->translated(self::buildTextFieldConfig(withExact: true, technicalTerms: true));
        $salesChannelByLanguage = $this->salesChannelLanguageLoader->loadLanguages();
        $allSalesChannels = array_values(array_unique(array_merge(...array_values($salesChannelByLanguage))));

        $visibilityField = ['type' => 'integer'];
        $visibilities = [];

        foreach ($allSalesChannels as $salesChannelId) {
            $visibilities['visibility_' . $salesChannelId] = $visibilityField;
        }

        $debug = $this->environment === 'dev' || $this->environment === 'test';

        $properties = [
            'id' => self::KEYWORD_FIELD,
            'name' => $technicalLanguageFieldsWithExact,
            'parent' => ElasticsearchFieldBuilder::nested([
                'name' => $technicalLanguageFieldsWithExact,
            ]),
            'description' => $languageFieldsWithLengthNorm,
            'metaTitle' => $languageFields,
            'metaDescription' => $languageFieldsWithLengthNorm,
            'customSearchKeywords' => $this->fieldBuilder->translated(self::buildTextFieldConfig(withExact: true, technicalTerms: true, lengthNorm: true)),
            'categories' => ElasticsearchFieldBuilder::nested([
                'name' => $languageFields,
            ]),
            'manufacturer' => ElasticsearchFieldBuilder::nested([
                'name' => $languageFields,
            ]),
            'deliveryTime' => ElasticsearchFieldBuilder::nested([
                'name' => $languageFields,
            ]),
            'options' => ElasticsearchFieldBuilder::nested([
                'groupId' => self::KEYWORD_FIELD,
                'name' => $languageFields,
            ]),
            'properties' => ElasticsearchFieldBuilder::nested([
                'groupId' => self::KEYWORD_FIELD,
                'name' => $languageFields,
                'group' => ElasticsearchFieldBuilder::nested(),
            ]),
            'parentId' => self::KEYWORD_FIELD,
            'price' => ['type' => 'object', 'dynamic' => true],
            'purchasePricesByCurrency' => ['type' => 'object', 'dynamic' => true],
            'active' => self::BOOLEAN_FIELD,
            'available' => self::BOOLEAN_FIELD,
            'isCloseout' => self::BOOLEAN_FIELD,
            'categoriesRo' => ElasticsearchFieldBuilder::nested(),
            'childCount' => self::INT_FIELD,
            'categoryTree' => self::KEYWORD_FIELD,
            'categoryIds' => self::KEYWORD_FIELD,
            'propertyIds' => self::KEYWORD_FIELD,
            'optionIds' => self::KEYWORD_FIELD,
            'tagIds' => self::KEYWORD_FIELD,
            'streamIds' => self::KEYWORD_FIELD,
            'autoIncrement' => self::INT_FIELD,
            'manufacturerId' => self::KEYWORD_FIELD,
            'manufacturerNumber' => self::buildTextFieldConfig(withExact: true, technicalTerms: true),
            'deliveryTimeId' => self::KEYWORD_FIELD,
            'displayGroup' => self::KEYWORD_FIELD,
            'ean' => self::buildTextFieldConfig(withExact: true, technicalTerms: true),
            'height' => self::FLOAT_FIELD,
            'length' => self::FLOAT_FIELD,
            'markAsTopseller' => self::BOOLEAN_FIELD,
            'productNumber' => self::buildTextFieldConfig(withExact: true, technicalTerms: true),
            'ratingAverage' => self::FLOAT_FIELD,
            'releaseDate' => ElasticsearchFieldBuilder::datetime(),
            'createdAt' => ElasticsearchFieldBuilder::datetime(),
            'sales' => self::INT_FIELD,
            'stock' => self::INT_FIELD,
            'availableStock' => self::INT_FIELD,
            'shippingFree' => self::BOOLEAN_FIELD,
            'taxId' => self::KEYWORD_FIELD,
            'tags' => ElasticsearchFieldBuilder::nested(['name' => self::buildTextFieldConfig()]),
            'visibilities' => ElasticsearchFieldBuilder::nested([
                'id' => null,
                'salesChannelId' => self::KEYWORD_FIELD,
                'visibility' => self::INT_FIELD,
            ]),
            'coverId' => self::KEYWORD_FIELD,
            'documents' => ElasticsearchFieldBuilder::nested([
                'translations' => ElasticsearchFieldBuilder::nested(['languageId' => self::KEYWORD_FIELD]),
            ]),
            'weight' => self::FLOAT_FIELD,
            'width' => self::FLOAT_FIELD,
            'type' => self::KEYWORD_FIELD,
            'states' => self::KEYWORD_FIELD,
            'customFields' => $this->fieldBuilder->customFields($this->getEntityDefinition()->getEntityName(), $context),
            ...$visibilities,
        ];

        // @deprecated tag:v6.8.0 - `product.states` is removed in v6.8, so the field is dropped from the mapping
        if (Feature::isActive('v6.8.0.0')) {
            unset($properties['states']);
        }

        $mapping = [
            'dynamic_templates' => [
                [
                    'cheapest_price' => [
                        'match' => 'cheapest_price_rule*',
                        'mapping' => ['type' => 'double'],
                    ],
                ],
                [
                    'price_percentage' => [
                        'path_match' => 'price.*.percentage.*',
                        'mapping' => ['type' => 'double'],
                    ],
                ],
                [
                    // without it a price is detected as a 32 bit float, which cannot hold every price to the cent
                    'price_fields' => [
                        'path_match' => 'price.*.*',
                        'mapping' => ['type' => 'double'],
                    ],
                ],
                [
                    'purchase_price_fields' => [
                        'path_match' => 'purchasePricesByCurrency.*.*',
                        'mapping' => ['type' => 'double'],
                    ],
                ],
                [
                    // a sales channel created after the last full index has no explicit field yet, it must not become a double
                    'visibility' => [
                        'path_match' => 'visibility_*',
                        'match_mapping_type' => 'long',
                        'mapping' => $visibilityField,
                    ],
                ],
                [
                    'long_to_double' => [
                        'match_mapping_type' => 'long',
                        'mapping' => ['type' => 'double'],
                    ],
                ],
            ],
            'properties' => $properties,
        ];

        if (!$this->excludeSource && !$debug) {
            $mapping['_source'] = ['includes' => ['id', 'autoIncrement']];
        }

        return $mapping;
    }

    /**
     * {@inheritdoc}
     */
    public function buildTermQuery(Context $context, Criteria $criteria): BuilderInterface
    {
        return $this->searchQueryBuilder->build($criteria, $context);
    }

    /**
     * {@inheritDoc}
     *
     * @throws \JsonException
     */
    public function fetch(array $ids, Context $context): array
    {
        $data = $this->fetchProducts($ids, $context);

        if ($data === []) {
            return [];
        }

        $documents = [];

        $groupIds = [];

        /** @var array<string, string> $row */
        foreach ($data as $row) {
            foreach (ElasticsearchIndexingUtils::parseJson($row, 'propertyIds') as $id) {
                $groupIds[(string) $id] = true;
            }
            foreach (ElasticsearchIndexingUtils::parseJson($row, 'optionIds') as $id) {
                $groupIds[(string) $id] = true;
            }
        }

        $groups = $this->fetchProperties(\array_keys($groupIds));

        $productDocuments = $this->fetchDocuments(\array_keys($data));

        $languageMapping = $this->getLanguageMapping();

        foreach ($data as $id => $item) {
            /** @var list<array<string, string|null>> $translation */
            $translation = $item['translation'] ?? [];
            /** @var list<array<string, string|null>> $categories */
            $categories = $item['categories'] ?? [];

            $names = ElasticsearchFieldMapper::translated(field: 'name', items: $translation);
            $names = $this->fillFallbackTranslation($languageMapping, $names);
            $parentNames = ElasticsearchFieldMapper::translated(field: 'parentName', items: $translation);
            $parentNames = $this->fillFallbackTranslation($languageMapping, $parentNames);

            $customFields = $this->mapCustomFields(
                variantCustomFields: ElasticsearchFieldMapper::translated(field: 'customFields', items: $translation, stripText: false),
                parentCustomFields: ElasticsearchFieldMapper::translated(field: 'parentCustomFields', items: $translation, stripText: false),
                context: $context
            );

            /** @var array<string, string> $item */
            $visibilities = ElasticsearchIndexingUtils::parseJson($item, 'visibilities');

            $visibilitiesFlatten = [];

            foreach ($visibilities as $key => $visibility) {
                if (!isset($visibility['salesChannelId'])) {
                    unset($visibilities[$key]);
                    continue;
                }

                $visibilitiesFlatten['visibility_' . $visibility['salesChannelId']] = $visibility['visibility'] ?? 0;
            }

            // no visibilities found, skip this product
            if ($visibilitiesFlatten === []) {
                continue;
            }

            $documents[$id] = [
                'id' => $id,
                'autoIncrement' => (int) $item['autoIncrement'],
                'ratingAverage' => isset($item['ratingAverage']) ? (float) $item['ratingAverage'] : null,
                'active' => (bool) $item['active'],
                'available' => (bool) $item['available'],
                'isCloseout' => (bool) $item['isCloseout'],
                'shippingFree' => (bool) $item['shippingFree'],
                'markAsTopseller' => (bool) $item['markAsTopseller'],
                'visibilities' => array_map(static function (array $visibility): array {
                    return array_merge([
                        '_count' => 1,
                    ], $visibility);
                }, $visibilities),
                'availableStock' => (int) $item['availableStock'],
                'productNumber' => array_filter([$item['productNumber'], $item['parentProductNumber'] ?? null]),
                'ean' => $item['ean'],
                'displayGroup' => $item['displayGroup'],
                'sales' => (int) $item['sales'],
                'stock' => (int) $item['stock'],
                'weight' => isset($item['weight']) ? (float) $item['weight'] : null,
                'width' => isset($item['width']) ? (float) $item['width'] : null,
                'length' => isset($item['length']) ? (float) $item['length'] : null,
                'height' => isset($item['height']) ? (float) $item['height'] : null,
                'type' => $item['type'],
                'manufacturerId' => $item['productManufacturerId'],
                'manufacturerNumber' => $item['manufacturerNumber'],
                'deliveryTimeId' => $item['deliveryTimeId'],
                'releaseDate' => isset($item['releaseDate']) ? (new \DateTime($item['releaseDate']))->format(\DateTimeInterface::RFC3339_EXTENDED) : null,
                'createdAt' => isset($item['createdAt']) ? (new \DateTime($item['createdAt']))->format(\DateTimeInterface::RFC3339_EXTENDED) : null,
                'categoryTree' => ElasticsearchIndexingUtils::parseJson($item, 'categoryTree'),
                'categoriesRo' => array_values(array_map(static fn (string $categoryId): array => ['id' => $categoryId, '_count' => 1], ElasticsearchIndexingUtils::parseJson($item, 'categoryTree'))),
                'taxId' => $item['taxId'],
                'tags' => array_filter(array_map(static function (array $tag): ?array {
                    return ($tag['id'] ?? '') === '' ? null : [
                        'id' => $tag['id'],
                        'name' => ElasticsearchIndexingUtils::stripText($tag['name'] ?? ''),
                        '_count' => 1,
                    ];
                }, ElasticsearchIndexingUtils::parseJson($item, 'tags'))),
                'parentId' => $item['parentId'],
                'coverId' => $item['coverId'],
                'documents' => $productDocuments[$id] ?? [],
                'childCount' => (int) $item['childCount'],
                'categories' => ElasticsearchFieldMapper::toManyAssociations(items: $categories, translatedFields: ['name']),
                'manufacturer' => [
                    'id' => $item['productManufacturerId'],
                    'name' => ElasticsearchFieldMapper::translated(field: 'manufacturerName', items: $translation),
                    '_count' => 1,
                ],
                'deliveryTime' => [
                    'id' => $item['deliveryTimeId'],
                    'name' => ElasticsearchFieldMapper::translated(field: 'deliveryTimeName', items: $translation),
                    '_count' => 1,
                ],
                'properties' => array_values(array_map(static function (string $propertyId) use ($groups): array {
                    return array_merge([
                        'id' => $propertyId,
                        '_count' => 1,
                    ], $groups[$propertyId] ?? []);
                }, ElasticsearchIndexingUtils::parseJson($item, 'propertyIds'))),
                'options' => array_values(array_map(static function (string $optionId) use ($groups): array {
                    return array_merge([
                        'id' => $optionId,
                        '_count' => 1,
                    ], $groups[$optionId] ?? []);
                }, ElasticsearchIndexingUtils::parseJson($item, 'optionIds'))),
                'categoryIds' => ElasticsearchIndexingUtils::parseJson($item, 'categoryIds'),
                'optionIds' => ElasticsearchIndexingUtils::parseJson($item, 'optionIds'),
                'propertyIds' => ElasticsearchIndexingUtils::parseJson($item, 'propertyIds'),
                'tagIds' => ElasticsearchIndexingUtils::parseJson($item, 'tagIds'),
                'streamIds' => ElasticsearchIndexingUtils::parseJson($item, 'streamIds'),
                'states' => ElasticsearchIndexingUtils::parseJson($item, 'states'),
                'customFields' => $customFields,
                'name' => $names,
                'parent' => $item['parentId'] !== null ? [
                    'id' => $item['parentId'],
                    '_count' => 1,
                    'name' => $parentNames,
                ] : null,
                'description' => array_map(
                    static fn (?string $description): ?string => $description === null ? null : ElasticsearchIndexingUtils::stripHtml($description),
                    ElasticsearchFieldMapper::translated(field: 'description', items: $translation, stripText: false),
                ),
                'metaTitle' => ElasticsearchFieldMapper::translated(field: 'metaTitle', items: $translation),
                'metaDescription' => ElasticsearchFieldMapper::translated(field: 'metaDescription', items: $translation),
                'customSearchKeywords' => ElasticsearchFieldMapper::translated(field: 'customSearchKeywords', items: $translation),
                'price' => $this->mapPrice(ElasticsearchIndexingUtils::parseJson($item, 'price')),
                'purchasePricesByCurrency' => $this->mapPrice(ElasticsearchIndexingUtils::parseJson($item, 'purchasePrices')),
                ...$this->mapCheapestPrice(ElasticsearchIndexingUtils::parseJson($item, 'cheapest_price_accessor')),
                ...$visibilitiesFlatten,
            ];

            // @deprecated tag:v6.8.0 - `product.states` is removed in v6.8, so it is not indexed
            if (Feature::isActive('v6.8.0.0')) {
                unset($documents[$id]['states']);
            }
        }

        return $documents;
    }

    /**
     * @param array<string> $ids
     *
     * @return array<string, array<string, string|array<int, array<string, string|null>>|null>>
     */
    private function fetchProducts(array $ids, Context $context): array
    {
        $languages = \array_keys($this->salesChannelLanguageLoader->loadLanguages());

        // always add the system language to have a fallback
        if (!\in_array(Defaults::LANGUAGE_SYSTEM, $languages, true)) {
            $languages[] = Defaults::LANGUAGE_SYSTEM;
        }

        $baseSql = <<<'SQL'
SELECT
    LOWER(HEX(p.id)) AS id,
    IFNULL(p.active, pp.active) AS active,
    p.available AS available,
    (
        SELECT #tags#
        FROM product_tag
            LEFT JOIN tag ON tag.id = product_tag.tag_id
        WHERE product_tag.product_id = p.tags AND product_tag.product_version_id = p.version_id
    ) AS tags,
    (
        SELECT #visibilities#
        FROM product_visibility
        WHERE product_visibility.product_id = p.visibilities AND product_visibility.product_version_id = p.version_id
    ) AS visibilities,
    IFNULL(p.manufacturer_number, pp.manufacturer_number) AS manufacturerNumber,
    IFNULL(p.available_stock, pp.available_stock) AS availableStock,
    IFNULL(p.rating_average, pp.rating_average) AS ratingAverage,
    p.product_number as productNumber,
    pp.product_number as parentProductNumber,
    p.sales,
    LOWER(HEX(p.manufacturer)) AS productManufacturerId,
    LOWER(HEX(p.deliveryTime)) as deliveryTimeId,
    IFNULL(p.shipping_free, pp.shipping_free) AS shippingFree,
    IFNULL(p.is_closeout, pp.is_closeout) AS isCloseout,
    LOWER(HEX(IFNULL(p.product_media_id, pp.product_media_id))) AS coverId,
    IFNULL(p.weight, pp.weight) AS weight,
    IFNULL(p.length, pp.length) AS length,
    IFNULL(p.height, pp.height) AS height,
    IFNULL(p.width, pp.width) AS width,
    IFNULL(p.release_date, pp.release_date) AS releaseDate,
    IFNULL(p.created_at, pp.created_at) AS createdAt,
    IFNULL(p.category_tree, pp.category_tree) AS categoryTree,
    IFNULL(p.category_ids, pp.category_ids) AS categoryIds,
    IFNULL(p.option_ids, pp.option_ids) AS optionIds,
    IFNULL(p.property_ids, pp.property_ids) AS propertyIds,
    IFNULL(p.tag_ids, pp.tag_ids) AS tagIds,
    IFNULL(p.stream_ids, pp.stream_ids) AS streamIds,
    LOWER(HEX(IFNULL(p.tax_id, pp.tax_id))) AS taxId,
    IFNULL(p.stock, pp.stock) AS stock,
    IFNULL(p.ean, pp.ean) AS ean,
    IFNULL(p.mark_as_topseller, pp.mark_as_topseller) AS markAsTopseller,
    p.auto_increment as autoIncrement,
    p.display_group as displayGroup,
    IFNULL(p.cheapest_price_accessor, pp.cheapest_price_accessor) as cheapest_price_accessor,
    IFNULL(p.price, pp.price) as price,
    IFNULL(p.purchase_prices, pp.purchase_prices) as purchasePrices,
    LOWER(HEX(p.parent_id)) as parentId,
    p.child_count as childCount,
    p.type#states#

FROM product p
    LEFT JOIN product pp ON(p.parent_id = pp.id AND pp.version_id = :liveVersionId)

WHERE p.id IN (:ids) AND p.version_id = :liveVersionId AND (p.child_count = 0 OR p.parent_id IS NOT NULL OR JSON_EXTRACT(`p`.`variant_listing_config`, "$.displayParent") = 1)
SQL;

        $baseMapping = [
            // @deprecated tag:v6.8.0 - the `product.states` column is removed in v6.8 (see Migration1763125892),
            // so it can only be selected while the column still exists
            '#states#' => Feature::isActive('v6.8.0.0') ? '' : ",\n    p.states",
            '#tags#' => SqlHelper::objectArray([
                'name' => 'tag.name',
                'id' => 'LOWER(HEX(tag.id))',
            ], 'tags'),
            '#visibilities#' => SqlHelper::objectArray([
                'visibility' => 'product_visibility.visibility',
                'salesChannelId' => 'LOWER(HEX(product_visibility.sales_channel_id))',
            ], 'visibilities'),
        ];

        /** @var array<string, array<string, string|null>> $base */
        $base = $this->connection->fetchAllAssociativeIndexed(
            str_replace(array_keys($baseMapping), array_values($baseMapping), $baseSql),
            [
                'ids' => $ids,
                'liveVersionId' => Uuid::fromHexToBytes($context->getVersionId()),
            ],
            [
                'ids' => ArrayParameterType::BINARY,
            ]
        );

        $validProductIds = array_keys($base);

        $translationSql = <<<'SQL'
SELECT
    LOWER(HEX(p.id)) AS id,
    IFNULL(product_main.name, product_parent.name) AS name,
    product_parent.name AS parentName,
    IFNULL(product_main.description, product_parent.description) AS description,
    IFNULL(product_main.meta_title, product_parent.meta_title) AS metaTitle,
    IFNULL(product_main.meta_description, product_parent.meta_description) AS metaDescription,
    product_main.custom_fields AS customFields,
    product_parent.custom_fields AS parentCustomFields,
    IFNULL(product_main.custom_search_keywords, product_parent.custom_search_keywords) AS customSearchKeywords,
    manufacturer.name AS manufacturerName,
    delivery_time_translation.name as deliveryTimeName,
    #categories#
FROM product p
    LEFT JOIN product_translation product_main ON product_main.product_id = p.id AND product_main.product_version_id = p.version_id AND product_main.language_id = :languageId
    LEFT JOIN product_translation product_parent ON product_parent.product_id = p.parent_id AND product_parent.product_version_id = p.version_id AND product_parent.language_id = :languageId
    LEFT JOIN product_manufacturer_translation manufacturer ON manufacturer.product_manufacturer_id = p.manufacturer AND manufacturer.language_id = :languageId AND manufacturer.product_manufacturer_version_id = p.version_id AND manufacturer.name IS NOT NULL
    LEFT JOIN product_category ON (product_category.product_id = p.categories AND product_category.product_version_id = p.version_id)
    LEFT JOIN category_translation category ON category.category_id = product_category.category_id AND category.category_version_id = product_category.category_version_id AND category.name IS NOT NULL AND category.language_id = :languageId
    LEFT JOIN delivery_time_translation ON delivery_time_translation.delivery_time_id = p.deliveryTime AND delivery_time_translation.language_id = :languageId

WHERE p.id IN (:ids) AND p.version_id = :liveVersionId

GROUP BY p.id
SQL;

        $translationMapping = [
            '#categories#' => SqlHelper::objectArray([
                'languageId' => 'LOWER(HEX(category.language_id))',
                'id' => 'LOWER(HEX(category.category_id))',
                'name' => 'category.name',
            ], 'categories'),
        ];

        $translationSql = str_replace(array_keys($translationMapping), array_values($translationMapping), $translationSql);

        foreach ($languages as $languageId) {
            /** @var array<string, array<string, string|null>> $translations */
            $translations = $this->connection->fetchAllAssociativeIndexed(
                $translationSql,
                [
                    'ids' => Uuid::fromHexToBytesList($validProductIds),
                    'languageId' => Uuid::fromHexToBytes($languageId),
                    'liveVersionId' => Uuid::fromHexToBytes($context->getVersionId()),
                ],
                [
                    'ids' => ArrayParameterType::BINARY,
                ]
            );

            foreach ($translations as $id => $translation) {
                $translation['languageId'] = $languageId;
                /** @var list<array<string, string|null>> $categories */
                $categories = $base[$id]['categories'] ?? [];
                $translatedCategories = ElasticsearchIndexingUtils::parseJson($translation, 'categories');

                $customSearchKeywords = $translation['customSearchKeywords'] ?? null;
                if ($customSearchKeywords !== null && $customSearchKeywords !== '') {
                    $translation['customSearchKeywords'] = ElasticsearchIndexingUtils::parseJson($translation, 'customSearchKeywords');
                }

                $base[$id]['translation'] ??= [];
                \assert(\is_array($base[$id]['translation']));
                $base[$id]['translation'][] = $translation;
                $base[$id]['categories'] = [...$categories, ...$translatedCategories];
            }
        }

        return $base;
    }

    /**
     * @param array<string> $productIds
     *
     * @return array<string, list<array{id: string, _count: int, translations: list<array{languageId: string, _count: int}>}>>
     */
    private function fetchDocuments(array $productIds): array
    {
        $liveVersionId = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);

        /** @var array<string, string> $ownerIds */
        $ownerIds = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(id)), LOWER(HEX(documents)) FROM product WHERE id IN (:ids) AND version_id = :liveVersionId AND documents IS NOT NULL',
            ['ids' => Uuid::fromHexToBytesList($productIds), 'liveVersionId' => $liveVersionId],
            ['ids' => ArrayParameterType::BINARY]
        );

        if ($ownerIds === []) {
            return [];
        }

        $sql = <<<'SQL'
SELECT
       LOWER(HEX(pd.product_id)) AS ownerId,
       LOWER(HEX(pd.id)) AS id,
       LOWER(HEX(pdt.language_id)) AS languageId
FROM product_document pd
         LEFT JOIN product_document_translation pdt
            ON pdt.product_document_id = pd.id
            AND pdt.product_document_version_id = pd.version_id
WHERE pd.product_id IN (:ownerIds)
  AND pd.product_version_id = :liveVersionId
  AND pd.version_id = :liveVersionId
SQL;

        /** @var list<array{ownerId: string, id: string, languageId: string|null}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            $sql,
            [
                'ownerIds' => Uuid::fromHexToBytesList(array_values(array_unique($ownerIds))),
                'liveVersionId' => $liveVersionId,
            ],
            [
                'ownerIds' => ArrayParameterType::BINARY,
            ]
        );

        $documentsByOwner = [];
        foreach ($rows as $row) {
            $documentsByOwner[$row['ownerId']][$row['id']] ??= ['id' => $row['id'], '_count' => 1, 'translations' => []];

            if ($row['languageId'] !== null) {
                $documentsByOwner[$row['ownerId']][$row['id']]['translations'][] = ['languageId' => $row['languageId'], '_count' => 1];
            }
        }

        $documents = [];
        foreach ($ownerIds as $productId => $ownerId) {
            if (isset($documentsByOwner[$ownerId])) {
                $documents[$productId] = array_values($documentsByOwner[$ownerId]);
            }
        }

        return $documents;
    }

    /**
     * @param list<string> $propertyIds
     *
     * @return array<string, array{id: string, groupId: string, group: array<string, string|int>, translations?: string, name: array<string, string|null>}>
     */
    private function fetchProperties(array $propertyIds): array
    {
        if ($propertyIds === []) {
            return [];
        }

        $sql = <<<'SQL'
SELECT
       LOWER(HEX(id)) as id,
       LOWER(HEX(property_group_id)) as groupId,
       #translations#
FROM property_group_option
         LEFT JOIN property_group_option_translation
            ON property_group_option_translation.property_group_option_id = property_group_option.id

WHERE property_group_option.id in (:ids)
GROUP BY property_group_option.id
SQL;

        /** @var array<string, array{id: string, groupId: string, translations: string}> $options */
        $options = $this->connection->fetchAllAssociativeIndexed(
            str_replace(
                '#translations#',
                SqlHelper::objectArray([
                    'languageId' => 'LOWER(HEX(property_group_option_translation.language_id))',
                    'name' => 'property_group_option_translation.name',
                ], 'translations'),
                $sql
            ),
            [
                'ids' => Uuid::fromHexToBytesList($propertyIds),
            ],
            [
                'ids' => ArrayParameterType::BINARY,
            ]
        );

        foreach ($options as $optionId => $option) {
            $translation = ElasticsearchIndexingUtils::parseJson($option, 'translations');

            $options[$optionId]['group'] = [
                'id' => $option['groupId'],
                '_count' => 1,
            ];
            $options[$optionId]['name'] = ElasticsearchFieldMapper::translated('name', $translation);
            unset($options[$optionId]['translations']);
        }

        return $options;
    }

    /**
     * @param array<string, array<string, array{gross: float, net: float, percentage: array{gross: float, net: float}}>> $cheapestPriceAccessor
     *
     * @return array<string, float>
     */
    private function mapCheapestPrice(array $cheapestPriceAccessor): array
    {
        $mapped = [];

        foreach ($cheapestPriceAccessor as $rule => $cheapestPriceCurrencies) {
            foreach ($cheapestPriceCurrencies as $currency => $taxes) {
                $key = 'cheapest_price_' . $rule . '_' . $currency . '_gross';
                $mapped[$key] = $taxes['gross'];

                $key = 'cheapest_price_' . $rule . '_' . $currency . '_net';
                $mapped[$key] = $taxes['net'];

                if (($taxes['percentage'] ?? []) === []) {
                    continue;
                }

                $key = 'cheapest_price_' . $rule . '_' . $currency . '_gross_percentage';
                $mapped[$key] = $taxes['percentage']['gross'];

                $key = 'cheapest_price_' . $rule . '_' . $currency . '_net_percentage';
                $mapped[$key] = $taxes['percentage']['net'];
            }
        }

        return $mapped;
    }

    /**
     * The database keys a price by `c<currencyId>`, the index uses `c_<currencyId>`, which is the accessor
     * {@see \Shopware\Elasticsearch\Framework\DataAbstractionLayer\CriteriaParser::buildAccessor()} builds
     * for a price field. An entry that is not keyed by currency is skipped, as the database accessor cannot
     * resolve it either.
     *
     * @param array<array-key, array{gross?: float|string, net?: float|string}> $price
     *
     * @return array<string, array{gross: float, net: float}>
     */
    private function mapPrice(array $price): array
    {
        $mapped = [];

        foreach ($price as $currency => $taxes) {
            if (!\is_string($currency) || !str_starts_with($currency, 'c') || !isset($taxes['gross'], $taxes['net'])) {
                continue;
            }

            // only the single `c` prefix is stripped - a currency id is hex and may start with a `c` itself
            $mapped['c_' . substr($currency, 1)] = [
                'gross' => (float) $taxes['gross'],
                'net' => (float) $taxes['net'],
            ];
        }

        return $mapped;
    }

    /**
     * @param array<string, mixed> $variantCustomFields
     * @param array<string, mixed> $parentCustomFields
     *
     * @throws \JsonException
     *
     * @return array<string, array<string, mixed>>
     */
    private function mapCustomFields(array $variantCustomFields, array $parentCustomFields, Context $context): array
    {
        $customFields = [];

        $customFieldsLanguageIds = array_unique(array_merge(array_keys($parentCustomFields), array_keys($variantCustomFields)));

        foreach ($customFieldsLanguageIds as $languageId) {
            $merged = [];

            $chains = [
                $parentCustomFields[$languageId] ?? [],
                $variantCustomFields[$languageId] ?? [],
            ];

            /** @var array<mixed>|string $chain */
            foreach ($chains as $chain) {
                // chain is empty string, when no custom fields are set
                if ($chain === '') {
                    $chain = [];
                }

                if (\is_string($chain)) {
                    $chain = json_decode($chain, true, 512, \JSON_THROW_ON_ERROR);
                }

                foreach ($chain as $k => $v) {
                    if ($v === null) {
                        continue;
                    }

                    $merged[$k] = $v;
                }
            }

            $customFields[$languageId] = $merged;
        }

        return $this->fieldMapper->customFields(ProductDefinition::ENTITY_NAME, $customFields, $context);
    }

    /**
     * @return array<string, string>
     */
    private function getLanguageMapping(): array
    {
        $languages = $this->languageLoader->loadLanguages();
        $salesChannelLanguages = $this->salesChannelLanguageLoader->loadLanguages();

        $mapping = [];

        foreach ($languages as $languageId => $language) {
            if (!isset($salesChannelLanguages[$languageId])) {
                continue;
            }
            // If the language has parent language, we add the parent language into the mapping
            if (isset($language['parentId'])) {
                $mapping[$language['parentId']] = Defaults::LANGUAGE_SYSTEM;
            }

            $mapping[$languageId] = $language['parentId'] ?? Defaults::LANGUAGE_SYSTEM;
        }

        return $mapping;
    }

    /**
     * @param array<string, string> $languageMapping
     * @param array<string, mixed> $value
     *
     * @return array<string, mixed>
     */
    private function fillFallbackTranslation(array $languageMapping, array $value): array
    {
        foreach ($languageMapping as $languageId => $fallback) {
            if ($languageId === Defaults::LANGUAGE_SYSTEM) {
                continue;
            }

            if (isset($value[$languageId])) {
                continue;
            }

            $value[$languageId] = $value[$fallback] ?? $value[Defaults::LANGUAGE_SYSTEM];
        }

        return $value;
    }
}
