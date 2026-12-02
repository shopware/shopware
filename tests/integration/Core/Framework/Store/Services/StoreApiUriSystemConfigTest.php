<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Store\Services;

use Doctrine\DBAL\Connection;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Store\Services\StoreClientFactory;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\Store\MemoizedSystemConfigStore;
use Shopware\Core\System\SystemConfig\SystemConfigException;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
class StoreApiUriSystemConfigTest extends TestCase
{
    use AdminApiTestBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private const STORE_API_URI_KEY = 'core.store.apiUri';

    private const CONFIGURED_STORE_API_URI = 'https://api.shopware.com';

    private const OTHER_STORE_API_URI = 'https://store.example.com';

    private const SYSTEM_CONFIG_PRIVILEGES = [
        'system_config:read',
        'system_config:update',
        'system_config:create',
        'system_config:delete',
    ];

    public function testStoreApiUriIsProvidedByTheStaticConfiguration(): void
    {
        static::assertSame(self::CONFIGURED_STORE_API_URI, $this->getSystemConfigService()->get(self::STORE_API_URI_KEY));
        static::assertSame(self::CONFIGURED_STORE_API_URI, $this->getEffectiveStoreApiUri());
    }

    public function testSystemConfigEndpointCannotChangeTheStoreApiUri(): void
    {
        $browser = $this->createClient();
        $this->authorizeBrowser($browser, [], self::SYSTEM_CONFIG_PRIVILEGES);

        $browser->jsonRequest('POST', '/api/_action/system-config', [
            self::STORE_API_URI_KEY => self::OTHER_STORE_API_URI,
        ]);

        $this->assertManagedKeyError($browser->getResponse());
        static::assertSame(self::CONFIGURED_STORE_API_URI, $this->getEffectiveStoreApiUri());
    }

    public function testSystemConfigBatchEndpointCannotChangeTheStoreApiUri(): void
    {
        $browser = $this->createClient();
        $this->authorizeBrowser($browser, [], self::SYSTEM_CONFIG_PRIVILEGES);

        $browser->jsonRequest('POST', '/api/_action/system-config/batch', [
            'null' => [
                self::STORE_API_URI_KEY => self::OTHER_STORE_API_URI,
            ],
        ]);

        $this->assertManagedKeyError($browser->getResponse());
        static::assertSame(self::CONFIGURED_STORE_API_URI, $this->getEffectiveStoreApiUri());
    }

    public function testSyncApiCannotChangeTheEffectiveStoreApiUri(): void
    {
        $browser = $this->createClient();
        $this->authorizeBrowser($browser, [], self::SYSTEM_CONFIG_PRIVILEGES);

        $browser->jsonRequest('POST', '/api/_action/sync', [
            'write-store-api-uri' => [
                'entity' => 'system_config',
                'action' => 'upsert',
                'payload' => [
                    [
                        'id' => $this->getStoredStoreApiUriId(),
                        'configurationKey' => self::STORE_API_URI_KEY,
                        'configurationValue' => self::OTHER_STORE_API_URI,
                    ],
                ],
            ],
        ]);

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        static::assertSame(
            self::OTHER_STORE_API_URI,
            json_decode((string) static::getContainer()->get(Connection::class)->fetchOne(
                'SELECT configuration_value FROM system_config WHERE configuration_key = :key AND sales_channel_id IS NULL',
                ['key' => self::STORE_API_URI_KEY]
            ), true, flags: \JSON_THROW_ON_ERROR)['_value'] ?? null
        );

        // the stored row is ignored, the statically configured value takes precedence
        static::assertSame(self::CONFIGURED_STORE_API_URI, $this->getEffectiveStoreApiUri());
        static::assertSame(self::CONFIGURED_STORE_API_URI, $this->getSystemConfigService()->get(self::STORE_API_URI_KEY));
    }

    public function testSavingTheConfiguredValueAgainIsAccepted(): void
    {
        $browser = $this->createClient();
        $this->authorizeBrowser($browser, [], self::SYSTEM_CONFIG_PRIVILEGES);

        $browser->jsonRequest('POST', '/api/_action/system-config', [
            self::STORE_API_URI_KEY => self::CONFIGURED_STORE_API_URI,
        ]);

        static::assertSame(Response::HTTP_NO_CONTENT, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        static::assertSame(self::CONFIGURED_STORE_API_URI, $this->getEffectiveStoreApiUri());
    }

    private function assertManagedKeyError(Response $response): void
    {
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $errors = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR)['errors'] ?? [];
        static::assertSame(SystemConfigException::SYSTEM_MANAGED_SYSTEM_CONFIG, $errors[0]['code'] ?? null);
    }

    private function getEffectiveStoreApiUri(): string
    {
        // read the configuration as a later request would, without previously cached values
        static::getContainer()->get('cache.object')->clear();
        static::getContainer()->get(MemoizedSystemConfigStore::class)->reset();
        $this->getSystemConfigService()->reset();

        $client = (new StoreClientFactory($this->getSystemConfigService()))->create();
        static::assertInstanceOf(Client::class, $client);

        // Guzzle offers no public accessor for the base URI of a client
        $config = (new \ReflectionProperty(Client::class, 'config'))->getValue($client);
        static::assertIsArray($config);

        return (string) $config['base_uri'];
    }

    private function getStoredStoreApiUriId(): string
    {
        $id = static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT LOWER(HEX(id)) FROM system_config WHERE configuration_key = :key AND sales_channel_id IS NULL',
            ['key' => self::STORE_API_URI_KEY]
        );

        if (\is_string($id)) {
            return $id;
        }

        return Uuid::randomHex();
    }

    private function getSystemConfigService(): SystemConfigService
    {
        return static::getContainer()->get(SystemConfigService::class);
    }
}
