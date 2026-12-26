<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Framework\Indexing;

use OpenSearch\Client;
use OpenSearch\Exception\ForbiddenHttpException;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
final class AliasLookup
{
    public static function exists(Client $client, string $alias): bool
    {
        if ($client->indices()->existsAlias(self::scopedToAliasIndices($alias))) {
            return true;
        }

        try {
            return $client->indices()->existsAlias(['name' => $alias]);
        } catch (ForbiddenHttpException) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function get(Client $client, string $alias): array
    {
        try {
            return $client->indices()->getAlias(['name' => $alias]);
        } catch (ForbiddenHttpException) {
            return $client->indices()->getAlias(self::scopedToAliasIndices($alias));
        }
    }

    /**
     * @return array{index: string, name: string}
     */
    private static function scopedToAliasIndices(string $alias): array
    {
        return ['index' => $alias . '_*', 'name' => $alias];
    }
}
