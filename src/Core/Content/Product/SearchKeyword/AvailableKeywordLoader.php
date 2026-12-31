<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\SearchKeyword;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Content\Product\SearchKeyword\AvailableKeywordLoaderTest
 */
#[Package('inventory')]
class AvailableKeywordLoader
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @param list<string> $keywords
     *
     * @return list<string>
     */
    public function fetch(array $keywords, string $salesChannelId, Context $context): array
    {
        return $this->connection->fetchFirstColumn(
            '# search::detect-available-keywords
            SELECT dictionary.keyword
            FROM product_keyword_dictionary dictionary
            WHERE dictionary.language_id = :languageId
            AND dictionary.keyword IN (:keywords)
            AND (
                SELECT /*+ INDEX(product_search_keyword `idx.product_search_keyword.keyword_language`) */ 1
                FROM product_search_keyword
                    INNER JOIN product
                        ON product.id = product_search_keyword.product_id
                        AND product.version_id = product_search_keyword.product_version_id
                    INNER JOIN product_visibility
                        ON product_visibility.product_id = product.visibilities
                        AND product_visibility.product_version_id = product.version_id
                        AND product_visibility.sales_channel_id = :salesChannelId
                    LEFT JOIN product parent
                        ON parent.id = product.parent_id
                        AND parent.version_id = product.parent_version_id
                WHERE product_search_keyword.keyword = dictionary.keyword
                AND product_search_keyword.language_id = dictionary.language_id
                AND product_search_keyword.product_version_id IN (:versionIds)
                AND IFNULL(product.active, parent.active) = 1
                LIMIT 1
            ) IS NOT NULL',
            [
                'languageId' => Uuid::fromHexToBytes($context->getLanguageId()),
                'keywords' => $keywords,
                'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
                'versionIds' => Uuid::fromHexToBytesList([Defaults::LIVE_VERSION, $context->getVersionId()]),
            ],
            [
                'keywords' => ArrayParameterType::STRING,
                'versionIds' => ArrayParameterType::BINARY,
            ]
        );
    }
}
