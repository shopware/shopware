<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Framework\DataAbstractionLayer;

use OpenSearch\Client;
use OpenSearch\Exception\HttpExceptionInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
final class ListingMultiSearch
{
    /**
     * @param array{index: string, search_type: string} $header
     * @param array<string, mixed>|null $filters
     * @param array{page: array<string, mixed>, count: array<string, mixed>}|array{} $listing
     *
     * @return array{page?: array<string, mixed>, count?: array<string, mixed>, filters?: array<string, mixed>}
     */
    public static function execute(Client $client, array $header, Criteria $criteria, ?array $filters, array $listing = []): array
    {
        $searches = $listing;
        if ($filters !== null) {
            $searches += self::splitFilters($criteria, $filters);
        }

        if (\count($searches) < 2) {
            return [];
        }

        $body = [];
        foreach ($searches as $name => $search) {
            $body[] = $header + ['request_cache' => $name !== 'page'];
            $body[] = $search;
        }

        try {
            $responses = $client->msearch(['body' => $body, 'max_concurrent_searches' => \count($searches)])['responses'] ?? [];
        } catch (HttpExceptionInterface $exception) {
            // Proxies may allow indexed searches but reject the multi-search endpoint.
            if (!\in_array($exception->getStatusCode(), [403, 404, 405, 501], true)) {
                throw $exception;
            }

            return [];
        }

        $result = [];
        foreach (array_keys($searches) as $position => $name) {
            $response = $responses[$position] ?? null;
            if (!$response || isset($response['error']) || ($response['timed_out'] ?? false) || ($response['_shards']['failed'] ?? 0) > 0) {
                break;
            }

            $result[$name] = $response;
        }

        if (isset($searches['properties'], $filters['aggregations'])) {
            // Discard both parts on a partial failure. The repository retries the original filter request.
            $buckets = ($result['filters']['aggregations'] ?? []) + ($result['properties']['aggregations'] ?? []);
            if (!isset($result['filters'], $result['properties']) || array_diff_key($filters['aggregations'], $buckets)) {
                unset($result['filters']);
            } else {
                // Hydration follows the original aggregation order.
                $result['filters']['aggregations'] = array_replace($filters['aggregations'], $buckets);
            }
        }

        unset($result['properties']);

        return $result;
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array{filters: array<string, mixed>, properties?: array<string, mixed>}
     */
    private static function splitFilters(Criteria $criteria, array $filters): array
    {
        // Keep each property bucket intact, including its group and selection filters.
        $properties = [];
        foreach ($filters['aggregations'] ?? [] as $name => $aggregation) {
            // A pipeline aggregation can reference a sibling that would end up in the other search.
            foreach ($aggregation as $options) {
                if (\is_array($options) && isset($options['buckets_path'])) {
                    return ['filters' => $filters];
                }
            }

            if ($criteria->getAggregation($name)?->getField() === 'product.properties.id') {
                $properties[$name] = $aggregation;
            }
        }

        if ($properties === [] || \count($properties) === \count($filters['aggregations'])) {
            return ['filters' => $filters];
        }

        return [
            'filters' => ['aggregations' => array_diff_key($filters['aggregations'], $properties)] + $filters,
            'properties' => ['aggregations' => $properties] + $filters,
        ];
    }
}
