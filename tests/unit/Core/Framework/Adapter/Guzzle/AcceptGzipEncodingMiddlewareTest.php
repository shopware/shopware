<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Guzzle;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Shopware\Core\Framework\Adapter\Guzzle\AcceptGzipEncodingMiddleware;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AcceptGzipEncodingMiddleware::class)]
class AcceptGzipEncodingMiddlewareTest extends TestCase
{
    public function testRequestsGzipResponsesWhenEnabled(): void
    {
        $mock = new MockHandler([new Response(200)]);

        $this->createClient(true, $mock)->request('GET', 'https://example.com');

        $request = $mock->getLastRequest();
        static::assertInstanceOf(RequestInterface::class, $request);
        static::assertSame('gzip', $request->getHeaderLine('Accept-Encoding'));
    }

    public function testSendsNoAcceptEncodingWhenDisabled(): void
    {
        $mock = new MockHandler([new Response(200)]);

        $this->createClient(false, $mock)->request('GET', 'https://example.com');

        $request = $mock->getLastRequest();
        static::assertInstanceOf(RequestInterface::class, $request);
        static::assertFalse($request->hasHeader('Accept-Encoding'));
    }

    public function testKeepsAnExplicitAcceptEncoding(): void
    {
        $mock = new MockHandler([new Response(200)]);

        $this->createClient(true, $mock)->request('GET', 'https://example.com', ['headers' => ['Accept-Encoding' => 'identity']]);

        $request = $mock->getLastRequest();
        static::assertInstanceOf(RequestInterface::class, $request);
        static::assertSame('identity', $request->getHeaderLine('Accept-Encoding'));
    }

    private function createClient(bool $enabled, MockHandler $mock): Client
    {
        $stack = HandlerStack::create($mock);
        $stack->push(new AcceptGzipEncodingMiddleware($enabled), 'accept_gzip_encoding');

        return new Client(['handler' => $stack]);
    }
}
