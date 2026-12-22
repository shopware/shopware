<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework\DataAbstractionLayer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ListingAggregations;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ListingAggregations::class)]
final class ListingAggregationsTest extends TestCase
{
    public function testEquivalentReverseNestedRequestsReuseBuckets(): void
    {
        $response = ['aggregations' => ['rating' => ['value' => 5]]];
        $prefetched = new ListingAggregations(['reverse_nested' => new \stdClass()], $response);

        static::assertSame($response, $prefetched->forRequest(['reverse_nested' => new \stdClass()]));
        static::assertNull($prefetched->forRequest(['reverse_nested' => []]));
    }
}
