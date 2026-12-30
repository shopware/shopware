<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework;

use AsyncAws\Core\Credentials\Credentials;
use AsyncAws\Core\Request as AwsRequest;
use AsyncAws\Core\RequestContext;
use AsyncAws\Core\Signer\SignerV4;
use AsyncAws\Core\Stream\StringStream;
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
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Elasticsearch\Framework\ClientFactory;
use Shopware\Elasticsearch\Profiler\ClientProfiler;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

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

    public function testSigV4SignsOutgoingRequests(): void
    {
        $client = ClientFactory::createClient('https://test', new NullLogger(), false, ['verify_server_cert' => true, 'sigV4' => ['enabled' => true, 'region' => 'us-east-2', 'service' => 'es', 'credentials_provider' => ['key_id' => 'key', 'secret_key' => 'secret']]]);

        $handlerStack = $this->getGuzzleConfig($client)['handler'];
        static::assertInstanceOf(HandlerStack::class, $handlerStack);

        $mockHandler = new MockHandler([new Response(200, ['Content-Type' => 'application/json'], '{}')]);
        $handlerStack->setHandler($mockHandler);

        $client->info();

        $request = $mockHandler->getLastRequest();
        static::assertNotNull($request);
        static::assertMatchesRegularExpression(
            '#^AWS4-HMAC-SHA256 Credential=key/\d{8}/us-east-2/es/aws4_request, SignedHeaders=[^,]*host[^,]*, Signature=[0-9a-f]{64}$#',
            $request->getHeaderLine('Authorization')
        );
        static::assertNotSame('', $request->getHeaderLine('X-Amz-Date'));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testSigV4SignsOutgoingRequestsOfMultiHostClient(): void
    {
        $server = new Process([(string) (new PhpExecutableFinder())->find(), __DIR__ . '/_fixtures/request-echo-server.php']);
        $server->start();

        try {
            $server->waitUntil(static fn (string $type, string $output): bool => str_contains($output, \PHP_EOL));
            $host = 'http://127.0.0.1:' . trim($server->getOutput());

            $client = ClientFactory::createClient($host . ',' . $host, new NullLogger(), false, ['verify_server_cert' => false, 'sigV4' => ['enabled' => true, 'region' => 'us-east-2', 'service' => 'es', 'credentials_provider' => ['key_id' => 'key', 'secret_key' => 'secret']]]);
            $received = $client->search(['index' => 'products', 'size' => 1, 'body' => ['query' => ['match_all' => new \stdClass()]]]);
        } finally {
            $server->stop(0);
        }

        static::assertSame('POST', $received['method'] ?? null);
        static::assertSame('/products/_search?size=1', $received['target'] ?? null);
        static::assertSame('127.0.0.1', $received['host'] ?? null);
        static::assertSame('{"query":{"match_all":{}}}', $received['body'] ?? null);
        static::assertIsString($received['x-amz-date'] ?? null);

        $expected = new AwsRequest('POST', '/products/_search', ['size' => '1'], [], StringStream::create('{"query":{"match_all":{}}}'));
        $expected->setEndpoint('http://127.0.0.1/products/_search?size=1');
        (new SignerV4('es', 'us-east-2'))->sign($expected, new Credentials('key', 'secret'), new RequestContext(['currentDate' => new \DateTimeImmutable($received['x-amz-date'])]));

        static::assertSame($expected->getHeader('Authorization'), $received['authorization'] ?? null);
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
