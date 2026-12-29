<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Service;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Service\ServiceClientFactory;
use Shopware\Core\Service\ServiceRegistry\Client;
use Shopware\Core\Service\ServiceSourceResolver;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Lists the published services in the order they were published. Their files come from the folder of the same name in
 * `_fixtures`.
 *
 * @internal
 */
#[Package('framework')]
class FakeServiceRegistry
{
    final public const REVISION_HASH = '9f2c1b7ad4e35608c1de92f470ab35d1';

    private const URL = 'https://registry.services.example.com';

    private const SERVICES_PATH = '/api/service/v2';

    private const SELECT_APP_PATH = '/api/distribution/service/select-app/';

    /**
     * @var array<string, \Closure(): MockResponse> the answers to the app info requests, by service name
     */
    private array $services = [];

    /**
     * Lists the service, or replaces its version when it is listed already.
     *
     * @param list<string> $requirements
     */
    public function publish(string $name, string $version, array $requirements): void
    {
        $this->answerAppInfo($name, static fn (): JsonMockResponse => new JsonMockResponse([
            'app-version' => $version,
            'app-revision' => \sprintf('%s-%s', $version, self::REVISION_HASH),
            'app-hash' => '3ab5f0c9e71d42568b0ac3fd19e77b24',
            'app-hash-algorithm' => 'xxh128',
            'app-min-shop-supported-version' => '6.7.0.0',
            'app-zip-url' => \sprintf('%s/api/distribution/service/app-zip/%s/%s', self::URL, $name, self::REVISION_HASH),
            'app-requirements' => $requirements,
        ]));
    }

    /**
     * @param \Closure(): MockResponse $answer
     */
    public function answerAppInfo(string $name, \Closure $answer): void
    {
        $this->services[$name] = $answer;
    }

    public function unlist(string $name): void
    {
        unset($this->services[$name]);
    }

    public function replaceIn(ContainerInterface $container): void
    {
        $httpClient = new MockHttpClient(fn (string $method, string $url): MockResponse => $this->answer((string) parse_url($url, \PHP_URL_PATH)));
        $client = new Client(self::URL, 'https://shop.example.com', $httpClient);
        $shopwareVersion = $container->getParameter('kernel.shopware_version');
        TestCase::assertIsString($shopwareVersion);

        $container->set(Client::class, $client);
        $container->set(ServiceClientFactory::class, new ServiceClientFactory($httpClient, $client, $shopwareVersion));
        $container->set(ServiceSourceResolver::class, new FixtureServiceSourceResolver());
    }

    private function answer(string $path): MockResponse
    {
        if ($path === self::SERVICES_PATH) {
            return new JsonMockResponse([
                'services' => array_map(static fn (string $name): array => [
                    'name' => $name,
                    'label' => $name,
                    'host' => \sprintf('https://%s.example.com', $name),
                    'app-endpoint' => self::URL . self::SELECT_APP_PATH . $name,
                    'license-sync-endpoint' => '/api/service/license/commercial/sync',
                    'activate-on-install' => true,
                    'status' => 'active',
                ], array_keys($this->services)),
                'pagination' => ['page' => 1, 'total-pages' => 1, 'pages' => 1, 'total' => \count($this->services), 'limit' => 100],
            ]);
        }

        $name = str_replace(self::SELECT_APP_PATH, '', $path);

        return isset($this->services[$name]) ? $this->services[$name]() : new MockResponse('', ['http_code' => 404]);
    }
}
