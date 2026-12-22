<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Framework\DataAbstractionLayer;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;

/**
 * @internal
 */
#[Package('framework')]
final class ListingAggregations extends Struct
{
    /**
     * @param array<string, mixed> $request
     * @param array<string, mixed> $response
     */
    public function __construct(
        private readonly array $request,
        private readonly array $response,
    ) {
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return array<string, mixed>|null
     */
    public function forRequest(array $request): ?array
    {
        // Repository decorators and criteria processors can change the filters after the ID search.
        // Compare the wire representation, including independently created empty JSON objects.
        return \json_encode($this->request, \JSON_THROW_ON_ERROR) === \json_encode($request, \JSON_THROW_ON_ERROR) ? $this->response : null;
    }
}
