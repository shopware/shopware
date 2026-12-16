<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Store\Services;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Store\Services\StoreClientFactory;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * @internal
 */
#[Package('checkout')]
class StoreClientFactoryTest extends TestCase
{
    use IntegrationTestBehaviour;

    private const CONFIGURED_STORE_URI = 'https://api.shopware.com';

    public function testItCreatesAnClientWithBaseConfig(): void
    {
        $storeClientFactory = new StoreClientFactory($this->getSystemConfigService());

        $client = $storeClientFactory->create();
        $config = $this->getConfigFromClient($client);

        static::assertSame(self::CONFIGURED_STORE_URI, (string) $config['base_uri']);

        static::assertArrayHasKey('Content-Type', $config['headers']);
        static::assertSame('application/json', $config['headers']['Content-Type']);

        static::assertArrayHasKey('Accept', $config['headers']);
        static::assertSame('application/vnd.api+json,application/json', $config['headers']['Accept']);

        $stack = $config['handler'];
        static::assertInstanceOf(HandlerStack::class, $stack);

        static::assertTrue($stack->hasHandler());
    }

    private function getSystemConfigService(): SystemConfigService
    {
        return static::getContainer()->get(SystemConfigService::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function getConfigFromClient(ClientInterface $client): array
    {
        $reflObject = new \ReflectionObject($client);

        return $reflObject->getProperty('config')->getValue($client);
    }
}
