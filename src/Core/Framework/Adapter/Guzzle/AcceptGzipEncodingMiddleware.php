<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Guzzle;

use Psr\Http\Message\RequestInterface;
use Shopware\Core\Framework\Log\Package;

/**
 * Asks servers for gzip-compressed responses when `shopware.http_client.compression` is enabled.
 * Guzzle decodes them transparently.
 *
 * @internal
 */
#[Package('framework')]
class AcceptGzipEncodingMiddleware
{
    public function __construct(private readonly bool $enabled)
    {
    }

    public function __invoke(callable $handler): callable
    {
        return function (RequestInterface $request, array $options) use ($handler) {
            if ($this->enabled && !$request->hasHeader('Accept-Encoding')) {
                $request = $request->withHeader('Accept-Encoding', 'gzip');
            }

            return $handler($request, $options);
        };
    }
}
