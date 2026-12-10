<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use OpenSearch\Client;
use OpenSearch\HttpTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Framework\ClientFactory;
use Shopware\Elasticsearch\Profiler\ClientProfiler;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ClientFactory::class)]
class ClientFactoryTest extends TestCase
{
    public function testBuildClient(): void
    {
        $client = ClientFactory::createClient('test', new NullLogger(), false, ['verify_server_cert' => false, 'sigV4' => ['enabled' => false]]);
        static::assertNotInstanceOf(ClientProfiler::class, $client);
        $config = $this->getGuzzleConfig($client);

        static::assertSame('http://test:9200/', (string) $config['base_uri']);
        static::assertFalse($config['verify']);
    }

    public function testBuildDebugClientCreatesClientProfiler(): void
    {
        $client = ClientFactory::createClient('test', new NullLogger(), true, ['verify_server_cert' => false, 'sigV4' => ['enabled' => false]]);
        static::assertInstanceOf(ClientProfiler::class, $client);

        $baseUriProperty = new \ReflectionProperty(ClientProfiler::class, 'baseUri');
        static::assertSame('http://test:9200/', (string) $baseUriProperty->getValue($client));

        $config = $this->getGuzzleConfig($client);

        static::assertSame('http://test:9200/', (string) $config['base_uri']);
        static::assertFalse($config['verify']);
    }

    public function testBuildClientWithoutHttpCompressionKeepsGuzzleDefaults(): void
    {
        $client = ClientFactory::createClient('test', new NullLogger(), false, ['verify_server_cert' => true, 'sigV4' => ['enabled' => false]]);
        $config = $this->getGuzzleConfig($client);

        static::assertTrue($config['decode_content']);
        static::assertInstanceOf(HandlerStack::class, $config['handler']);
        static::assertStringNotContainsString('Name: \'gzip_request\'', (string) $config['handler']);
    }

    public function testBuildClientWithHttpCompressionUsesGzipForRequestsAndResponses(): void
    {
        $client = ClientFactory::createClient('test', new NullLogger(), false, ['verify_server_cert' => true, 'sigV4' => ['enabled' => false]], true);
        $config = $this->getGuzzleConfig($client);

        static::assertSame('gzip', $config['decode_content']);
        static::assertInstanceOf(HandlerStack::class, $config['handler']);
        static::assertStringContainsString('Name: \'gzip_request\'', (string) $config['handler']);
    }

    public function testSigV4SignsTheCompressedRequestBody(): void
    {
        $client = ClientFactory::createClient('https://test', new NullLogger(), false, ['verify_server_cert' => true, 'sigV4' => ['enabled' => true, 'region' => 'eu-central-1', 'service' => 'es', 'credentials_provider' => ['key_id' => 'key', 'secret_key' => 'secret']]], true);
        $mock = $this->mockHandler($client);

        $client->bulk(['body' => $this->bulkBody()]);

        $request = $mock->getLastRequest();
        static::assertNotNull($request);
        $body = (string) $request->getBody();

        static::assertSame('gzip', $request->getHeaderLine('Content-Encoding'));
        static::assertStringStartsWith('AWS4-HMAC-SHA256 Credential=key/', $request->getHeaderLine('Authorization'));
        static::assertStringContainsString('/eu-central-1/es/aws4_request', $request->getHeaderLine('Authorization'));
        static::assertStringContainsString('content-encoding', $request->getHeaderLine('Authorization'));
        static::assertNotFalse(gzdecode($body));
    }

    public function testSigV4SigningRunsAfterRequestCompression(): void
    {
        $client = ClientFactory::createClient('https://test', new NullLogger(), false, ['verify_server_cert' => true, 'sigV4' => ['enabled' => true, 'region' => 'eu-central-1', 'service' => 'es', 'credentials_provider' => ['key_id' => 'key', 'secret_key' => 'secret']]], true);

        // The stack description lists the request path first, from the outermost to the innermost middleware
        $stack = (string) $this->getGuzzleConfig($client)['handler'];
        $gzipPosition = strpos($stack, 'Name: \'gzip_request\'');
        $signerPosition = strpos($stack, 'Name: \'sigv4\'');

        static::assertNotFalse($gzipPosition);
        static::assertNotFalse($signerPosition);
        static::assertLessThan($signerPosition, $gzipPosition);
    }

    public function testSigV4SignsTheUncompressedRequestBodyWithoutHttpCompression(): void
    {
        $client = ClientFactory::createClient('https://test', new NullLogger(), false, ['verify_server_cert' => true, 'sigV4' => ['enabled' => true, 'region' => 'eu-central-1', 'service' => 'es', 'credentials_provider' => ['key_id' => 'key', 'secret_key' => 'secret']]]);
        $mock = $this->mockHandler($client);

        $client->bulk(['body' => $this->bulkBody()]);

        $request = $mock->getLastRequest();
        static::assertNotNull($request);

        static::assertFalse($request->hasHeader('Content-Encoding'));
        static::assertStringStartsWith('AWS4-HMAC-SHA256 Credential=key/', $request->getHeaderLine('Authorization'));
        static::assertStringContainsString('/eu-central-1/es/aws4_request', $request->getHeaderLine('Authorization'));
        static::assertStringContainsString('"index"', (string) $request->getBody());
    }

    public function testRequestsAreNotSignedWithoutSigV4(): void
    {
        $client = ClientFactory::createClient('https://test', new NullLogger(), false, ['verify_server_cert' => true, 'sigV4' => ['enabled' => false]]);
        $mock = $this->mockHandler($client);

        $client->bulk(['body' => $this->bulkBody()]);

        $request = $mock->getLastRequest();
        static::assertNotNull($request);
        static::assertFalse($request->hasHeader('Authorization'));
    }

    public function testBuildClientWithoutConfiguredHostFallsBackToLocalhost(): void
    {
        $client = ClientFactory::createClient('', new NullLogger(), false, ['verify_server_cert' => false, 'sigV4' => ['enabled' => false]]);
        static::assertNotInstanceOf(ClientProfiler::class, $client);

        static::assertSame('http://localhost:9200/', (string) $this->getGuzzleConfig($client)['base_uri']);
    }

    public function testBuildHttpsClient(): void
    {
        $client = ClientFactory::createClient('https://test', new NullLogger(), false, ['verify_server_cert' => true, 'cert_path' => 'cert.pem', 'cert_key_path' => 'cert.key', 'sigV4' => ['enabled' => true]]);
        static::assertNotInstanceOf(ClientProfiler::class, $client);
        $config = $this->getGuzzleConfig($client);

        static::assertSame('https://test:9200/', (string) $config['base_uri']);
        static::assertTrue($config['verify']);
        static::assertSame(['cert.pem', ''], $config['cert']);
        static::assertSame(['cert.key', ''], $config['ssl_key']);
    }

    public function testBuildHttpsClientWithSigV4CredentialProvider(): void
    {
        $client = ClientFactory::createClient('https://test', new NullLogger(), false, ['verify_server_cert' => true, 'cert_path' => 'cert.pem', 'cert_key_path' => 'cert.key', 'sigV4' => ['enabled' => true, 'region' => 'us-east-2', 'service' => 'es', 'credentials_provider' => ['key_id' => 'key', 'secret_key' => 'secret']]]);
        static::assertNotInstanceOf(ClientProfiler::class, $client);

        static::assertSame('https://test:9200/', (string) $this->getGuzzleConfig($client)['base_uri']);
    }

    private function mockHandler(Client $client): MockHandler
    {
        $handler = $this->getGuzzleConfig($client)['handler'];
        static::assertInstanceOf(HandlerStack::class, $handler);

        $mock = new MockHandler([new Response(200, ['Content-Type' => 'application/json'], '{"took":1,"errors":false,"items":[]}')]);
        $handler->setHandler($mock);

        return $mock;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function bulkBody(): array
    {
        $body = [];
        for ($i = 0; $i < 50; ++$i) {
            $body[] = ['index' => ['_index' => 'test', '_id' => (string) $i]];
            $body[] = ['name' => 'Product ' . $i, 'description' => str_repeat('Lorem ipsum ', 10)];
        }

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    private function getGuzzleConfig(Client $client): array
    {
        $transportProperty = new \ReflectionProperty(Client::class, 'httpTransport');
        $transport = $transportProperty->getValue($client);

        static::assertInstanceOf(HttpTransport::class, $transport);

        $httpClientProperty = new \ReflectionProperty($transport, 'client');
        $httpClient = $httpClientProperty->getValue($transport);
        $guzzleClient = $this->resolveGuzzleClient($httpClient);
        $property = new \ReflectionProperty(GuzzleClient::class, 'config');

        return $property->getValue($guzzleClient);
    }

    private function resolveGuzzleClient(mixed $httpClient): GuzzleClient
    {
        if ($httpClient instanceof GuzzleClient) {
            return $httpClient;
        }

        static::assertInstanceOf(ClientInterface::class, $httpClient);
        static::assertTrue(property_exists($httpClient, 'client'));

        $property = new \ReflectionProperty($httpClient, 'client');

        return $this->resolveGuzzleClient($property->getValue($httpClient));
    }
}
