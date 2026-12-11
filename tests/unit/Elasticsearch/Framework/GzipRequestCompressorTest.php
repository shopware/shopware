<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework;

use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Framework\GzipRequestCompressor;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(GzipRequestCompressor::class)]
class GzipRequestCompressorTest extends TestCase
{
    public function testCompressesLargeBodies(): void
    {
        $body = str_repeat('{"name":"Grüße"}' . "\n", 200);
        $request = new Request('POST', 'http://localhost:9200/_bulk', ['Content-Type' => 'application/json', 'Content-Length' => (string) \strlen($body)], $body);

        $compressed = (new GzipRequestCompressor())($request);

        $compressedBody = (string) $compressed->getBody();
        static::assertSame('gzip', $compressed->getHeaderLine('Content-Encoding'));
        static::assertSame('application/json', $compressed->getHeaderLine('Content-Type'));
        static::assertSame((string) \strlen($compressedBody), $compressed->getHeaderLine('Content-Length'));
        static::assertLessThan(\strlen($body), \strlen($compressedBody));
        static::assertSame($body, gzdecode($compressedBody));
    }

    public function testKeepsSmallBodiesUncompressed(): void
    {
        $request = new Request('POST', 'http://localhost:9200/_search', [], str_repeat('a', GzipRequestCompressor::MIN_BODY_SIZE - 1));

        static::assertSame($request, (new GzipRequestCompressor())($request));
    }

    public function testKeepsRequestsWithoutBodyUntouched(): void
    {
        $request = new Request('GET', 'http://localhost:9200/');

        static::assertSame($request, (new GzipRequestCompressor())($request));
    }

    public function testDoesNotCompressAlreadyEncodedBodies(): void
    {
        $request = new Request('POST', 'http://localhost:9200/_bulk', ['content-encoding' => 'br'], str_repeat('a', GzipRequestCompressor::MIN_BODY_SIZE * 2));

        static::assertSame($request, (new GzipRequestCompressor())($request));
    }

    #[DataProvider('clusterSettingsUris')]
    public function testDoesNotCompressClusterSettingsRequests(string $uri): void
    {
        $request = new Request('PUT', $uri, [], str_repeat('a', GzipRequestCompressor::MIN_BODY_SIZE * 2));

        static::assertSame($request, (new GzipRequestCompressor())($request));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function clusterSettingsUris(): iterable
    {
        yield 'plain' => ['http://localhost:9200/_cluster/settings?flat_settings=true'];
        yield 'trailing slash' => ['http://localhost:9200/_cluster/settings/'];
        yield 'base path' => ['https://proxy.example.com/opensearch/_cluster/settings'];
    }

    public function testCompressesIndexSettingsRequests(): void
    {
        $request = new Request('PUT', 'http://localhost:9200/sw_product/_settings', [], str_repeat('a', GzipRequestCompressor::MIN_BODY_SIZE * 2));

        static::assertSame('gzip', (new GzipRequestCompressor())($request)->getHeaderLine('Content-Encoding'));
    }
}
