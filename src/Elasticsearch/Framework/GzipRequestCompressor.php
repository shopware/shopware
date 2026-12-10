<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Framework;

use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Shopware\Core\Framework\Log\Package;

/**
 * Gzip-compresses OpenSearch/Elasticsearch request bodies (bulk indexing, large queries).
 * Register it before request signing (SigV4), so the signature covers the compressed body.
 *
 * @internal
 */
#[Package('framework')]
class GzipRequestCompressor
{
    /**
     * Small bodies do not benefit from compression, the gzip overhead would outweigh the savings
     */
    final public const MIN_BODY_SIZE = 1024;

    /**
     * AWS OpenSearch Service rejects compressed requests to these endpoints
     *
     * @see https://docs.aws.amazon.com/opensearch-service/latest/developerguide/gzip.html
     */
    private const UNCOMPRESSED_PATH_SUFFIXES = ['/_cluster/settings'];

    public function __invoke(RequestInterface $request): RequestInterface
    {
        if ($request->hasHeader('Content-Encoding') || $this->requiresUncompressedBody($request)) {
            return $request;
        }

        $body = (string) $request->getBody();
        if (\strlen($body) < self::MIN_BODY_SIZE) {
            return $request;
        }

        $compressed = gzencode($body);
        if ($compressed === false) {
            return $request;
        }

        return $request
            ->withBody(Utils::streamFor($compressed))
            ->withHeader('Content-Encoding', 'gzip')
            ->withHeader('Content-Length', (string) \strlen($compressed));
    }

    private function requiresUncompressedBody(RequestInterface $request): bool
    {
        $path = rtrim($request->getUri()->getPath(), '/');

        foreach (self::UNCOMPRESSED_PATH_SUFFIXES as $suffix) {
            if (str_ends_with($path, $suffix)) {
                return true;
            }
        }

        return false;
    }
}
