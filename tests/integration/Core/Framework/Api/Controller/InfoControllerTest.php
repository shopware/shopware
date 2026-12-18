<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Api\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedEvent;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Checkout\Customer\Event\CustomerLoginEvent;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Event\OrderDeliveryStateMachineStateChangeEvent;
use Shopware\Core\Checkout\Order\Event\OrderTransactionStateMachineStateChangeEvent;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Content\Flow\Dispatching\Aware\OrderDeliveryAware;
use Shopware\Core\Content\Flow\Dispatching\Aware\OrderTransactionAware;
use Shopware\Core\Content\Flow\Dispatching\Aware\ScalarValuesAware;
use Shopware\Core\Content\Media\Event\MediaFileExtensionWhitelistEvent;
use Shopware\Core\Content\Product\SalesChannel\CrossSelling\CrossSellingElementCollection;
use Shopware\Core\Content\Product\SalesChannel\Review\ProductReviewResult;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Property\PropertyGroupCollection;
use Shopware\Core\Defaults;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\Framework\Adapter\Messenger\Stamp\SentAtStamp;
use Shopware\Core\Framework\App\Event\CustomAppEvent;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Event\A11yRenderedDocumentAware;
use Shopware\Core\Framework\Event\CustomerAware;
use Shopware\Core\Framework\Event\CustomerGroupAware;
use Shopware\Core\Framework\Event\MailAware;
use Shopware\Core\Framework\Event\OrderAware;
use Shopware\Core\Framework\Event\SalesChannelAware;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\LogAware;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\Stats\StatsService;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestUser;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Kernel;
use Shopware\Core\Test\AppSystemTestBehaviour;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Envelope;

/**
 * @internal
 */
#[Package('framework')]
class InfoControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    use AppSystemTestBehaviour;

    use EnvTestBehaviour;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
    }

    public function testGetConfig(): void
    {
        $this->setEnvVars([
            'APP_URL' => 'https://test-app.url',
        ]);

        $shopId = static::getContainer()->get(ShopIdProvider::class)->getShopId();

        $expected = [
            'version' => '6.7.9999999.9999999-dev',
            'shopId' => $shopId->id,
            'appUrl' => 'https://test-app.url',
            'versionRevision' => str_repeat('0', 32),
            'adminWorker' => [
                'enableAdminWorker' => true,
                'enableNotificationWorker' => true,
                'transports' => Feature::isActive('WEBHOOKS_REWORK')
                    ? ['webhook', 'async', 'low_priority']
                    : ['async', 'low_priority'],
                'enableQueueStatsWorker' => true,
            ],
            'bundles' => [],
            'settings' => [
                'enableUrlFeature' => true,
                'presignedUploadSupported' => false,
                'appUrlReachable' => true,
                'appUrlStatusCode' => null,
                'appsRequireAppUrl' => false,
                'firstMigrationDate' => null,
                'private_allowed_extensions' => [
                    'jpg',
                    'jpeg',
                    'png',
                    'webp',
                    'avif',
                    'gif',
                    'svg',
                    'bmp',
                    'tiff',
                    'tif',
                    'eps',
                    'webm',
                    'mkv',
                    'flv',
                    'ogv',
                    'ogg',
                    'mov',
                    'mp4',
                    'avi',
                    'wmv',
                    'pdf',
                    'aac',
                    'mp3',
                    'wav',
                    'flac',
                    'oga',
                    'wma',
                    'txt',
                    'doc',
                    'docx',
                    'ico',
                    'glb',
                    'zip',
                    'rar',
                    'csv',
                    'xls',
                    'xlsx',
                    'html',
                    'xml',
                    'vtt',
                    'srt',
                    'sub',
                    'ass',
                    'ssa',
                    'step',
                    'stp',
                ],
                'enableHtmlSanitizer' => true,
                'enableStagingMode' => false,
                'disableExtensionManagement' => false,
                'hideUpdateModule' => false,
                'minSearchTermLength' => 2,
            ],
            'inAppPurchases' => [],
        ];

        if (Feature::isActive('v6.8.0.0')) {
            unset($expected['adminWorker']['enableQueueStatsWorker']);
        }

        $url = '/api/_info/config';
        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, $url);

        $content = $client->getResponse()->getContent();
        static::assertNotFalse($content);
        static::assertJson($content);

        $decodedResponse = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        static::assertArrayHasKey('private_allowed_mime_types_by_extension', $decodedResponse['settings']);
        static::assertIsArray($decodedResponse['settings']['private_allowed_mime_types_by_extension']);
        static::assertContains('application/pdf', $decodedResponse['settings']['private_allowed_mime_types_by_extension']['pdf']);
        static::assertIsArray($decodedResponse['versionHistory']);

        // reset environment-based mismatch
        $decodedResponse['bundles'] = [];
        $decodedResponse['versionRevision'] = $expected['versionRevision'];
        $expected['settings']['firstMigrationDate'] = $decodedResponse['settings']['firstMigrationDate'];
        $expected['versionHistory'] = $decodedResponse['versionHistory'];
        unset($decodedResponse['settings']['private_allowed_mime_types_by_extension']);

        static::assertSame($expected, $decodedResponse);
    }

    public function testGetConfigIncludesMimeTypesForEventAddedPrivateExtensions(): void
    {
        EventHookDispatcher::fromContainer(static::getContainer())->on(MediaFileExtensionWhitelistEvent::class, static function (MediaFileExtensionWhitelistEvent $event): void {
            $extensions = $event->getWhitelist();
            $extensions[] = 'epub';

            $event->setWhitelist($extensions);
        });

        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, '/api/_info/config');

        $content = $client->getResponse()->getContent();
        static::assertNotFalse($content);

        $decodedResponse = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        static::assertContains('epub', $decodedResponse['settings']['private_allowed_extensions']);
        static::assertSame(
            ['application/epub+zip'],
            $decodedResponse['settings']['private_allowed_mime_types_by_extension']['epub']
        );
    }

    public function testGetConfigWithPermissions(): void
    {
        $ids = new IdsCollection();
        $appRepository = static::getContainer()->get('app.repository');
        $appRepository->create([
            [
                'name' => 'PHPUnit',
                'path' => '/foo/bar',
                'active' => true,
                'configurable' => false,
                'version' => '1.0.0',
                'label' => 'PHPUnit',
                'integration' => [
                    'id' => $ids->create('integration'),
                    'label' => 'foo',
                    'accessKey' => '123',
                    'secretAccessKey' => '456',
                ],
                'aclRole' => [
                    'name' => 'PHPUnitRole',
                    'privileges' => [
                        'user:create',
                        'user:read',
                        'user:update',
                        'user:delete',
                        'user_change_me',
                    ],
                ],
                'baseAppUrl' => 'https://example.com',
            ],
        ], Context::createDefaultContext());

        $appUrl = EnvironmentHelper::getVariable('APP_URL');
        static::assertIsString($appUrl);

        $bundle = [
            'active' => true,
            'integrationId' => $ids->get('integration'),
            'type' => 'app',
            'sourceType' => 'local',
            'baseUrl' => 'https://example.com',
            'permissions' => [
                'create' => ['user'],
                'read' => ['user'],
                'update' => ['user'],
                'delete' => ['user'],
                'additional' => ['user_change_me'],
            ],
            'version' => '1.0.0',
            'name' => 'PHPUnit',
        ];

        $expected = [
            'version' => Kernel::SHOPWARE_FALLBACK_VERSION,
            'versionRevision' => str_repeat('0', 32),
            'adminWorker' => [
                'enableAdminWorker' => true,
                'transports' => [],
            ],
            'bundles' => $bundle,
            'settings' => [
                'enableUrlFeature' => true,
                'enableHtmlSanitizer' => true,
            ],
        ];

        $url = '/api/_info/config';
        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, $url);

        $content = $client->getResponse()->getContent();
        static::assertNotFalse($content);
        static::assertJson($content);

        $decodedResponse = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());

        foreach (array_keys($expected) as $key) {
            static::assertArrayHasKey($key, $decodedResponse);
        }

        $bundles = $decodedResponse['bundles'];
        static::assertIsArray($bundles);
        static::assertArrayHasKey('PHPUnit', $bundles);
        static::assertIsArray($bundles['PHPUnit']);
        static::assertSame($bundle, $bundles['PHPUnit']);
    }

    public function testGetConfigWithServiceSourceType(): void
    {
        $ids = new IdsCollection();
        $appRepository = static::getContainer()->get('app.repository');
        $appRepository->create([
            [
                'name' => 'PHPUnitService',
                'path' => '/foo/bar',
                'active' => true,
                'configurable' => false,
                'version' => '1.0.0',
                'label' => 'PHPUnitService',
                'sourceType' => 'service',
                // Service apps are self-managed; this excludes them from the automatic script
                // refresh (ScriptLifecycleHandler::refresh) which would otherwise try to resolve
                // the service filesystem and fail without a full source config.
                'selfManaged' => true,
                'integration' => [
                    'id' => $ids->create('integration'),
                    'label' => 'foo',
                    'accessKey' => '123',
                    'secretAccessKey' => '456',
                ],
                'aclRole' => [
                    'name' => 'PHPUnitServiceRole',
                    'privileges' => [
                        'user:read',
                    ],
                ],
                'baseAppUrl' => 'https://example.com',
            ],
        ], Context::createDefaultContext());

        $bundle = [
            'active' => true,
            'integrationId' => $ids->get('integration'),
            'type' => 'app',
            'sourceType' => 'service',
            'baseUrl' => 'https://example.com',
            'permissions' => [
                'read' => ['user'],
            ],
            'version' => '1.0.0',
            'name' => 'PHPUnitService',
        ];

        $url = '/api/_info/config';
        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, $url);

        $content = $client->getResponse()->getContent();
        static::assertNotFalse($content);
        static::assertJson($content);

        $decodedResponse = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());

        $bundles = $decodedResponse['bundles'];
        static::assertIsArray($bundles);
        static::assertArrayHasKey('PHPUnitService', $bundles);
        static::assertIsArray($bundles['PHPUnitService']);
        static::assertSame($bundle, $bundles['PHPUnitService']);
    }

    public function testGetShopwareVersion(): void
    {
        $expected = [
            'version' => '6.7.9999999.9999999-dev',
        ];

        $url = '/api/_info/version';
        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, $url);

        $content = $client->getResponse()->getContent();
        static::assertNotFalse($content);
        static::assertJson($content);
        static::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());

        $version = mb_substr(json_encode($expected, \JSON_THROW_ON_ERROR), 0, -3);
        static::assertNotSame('', $version);
        static::assertStringStartsWith($version, $content);
    }

    public function testGetShopwareVersionOldVersion(): void
    {
        $expected = [
            'version' => '6.7.9999999.9999999-dev',
        ];

        $url = '/api/v1/_info/version';
        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, $url);

        $content = $client->getResponse()->getContent();
        static::assertNotFalse($content);
        static::assertJson($content);
        static::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());

        $version = mb_substr(json_encode($expected, \JSON_THROW_ON_ERROR), 0, -3);
        static::assertNotSame('', $version);
        static::assertStringStartsWith($version, $content);
    }

    public function testBusinessEventRoute(): void
    {
        $url = '/api/_info/events.json';
        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, $url);

        $content = $client->getResponse()->getContent();
        static::assertNotFalse($content);
        static::assertJson($content);

        $response = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());

        $expected = [
            [
                'extensions' => [],
                'name' => 'checkout.customer.login',
                'class' => CustomerLoginEvent::class,
                'data' => [
                    'customer' => [
                        'type' => 'entity',
                        'entityClass' => CustomerDefinition::class,
                        'entityName' => 'customer',
                    ],
                    'contextToken' => [
                        'type' => 'string',
                        'hiddenFromWebhook' => true,
                    ],
                ],
                'aware' => [
                    ScalarValuesAware::class,
                    lcfirst((new \ReflectionClass(ScalarValuesAware::class))->getShortName()),
                    SalesChannelAware::class,
                    lcfirst((new \ReflectionClass(SalesChannelAware::class))->getShortName()),
                    MailAware::class,
                    lcfirst((new \ReflectionClass(MailAware::class))->getShortName()),
                    CustomerAware::class,
                    lcfirst((new \ReflectionClass(CustomerAware::class))->getShortName()),
                    LogAware::class,
                    lcfirst((new \ReflectionClass(LogAware::class))->getShortName()),
                ],
            ],
            [
                'extensions' => [],
                'name' => 'checkout.order.placed',
                'class' => CheckoutOrderPlacedEvent::class,
                'data' => [
                    'order' => [
                        'type' => 'entity',
                        'entityClass' => OrderDefinition::class,
                        'entityName' => 'order',
                    ],
                ],
                'aware' => [
                    A11yRenderedDocumentAware::class,
                    lcfirst((new \ReflectionClass(A11yRenderedDocumentAware::class))->getShortName()),
                    CustomerAware::class,
                    lcfirst((new \ReflectionClass(CustomerAware::class))->getShortName()),
                    CustomerGroupAware::class,
                    lcfirst((new \ReflectionClass(CustomerGroupAware::class))->getShortName()),
                    MailAware::class,
                    lcfirst((new \ReflectionClass(MailAware::class))->getShortName()),
                    SalesChannelAware::class,
                    lcfirst((new \ReflectionClass(SalesChannelAware::class))->getShortName()),
                    OrderAware::class,
                    lcfirst((new \ReflectionClass(OrderAware::class))->getShortName()),
                ],
            ],
            [
                'extensions' => [],
                'name' => 'state_enter.order_delivery.state.shipped_partially',
                'class' => OrderDeliveryStateMachineStateChangeEvent::class,
                'data' => [
                    'order' => [
                        'type' => 'entity',
                        'entityClass' => OrderDefinition::class,
                        'entityName' => 'order',
                    ],
                    'orderDelivery' => [
                        'type' => 'entity',
                        'entityClass' => OrderDeliveryDefinition::class,
                        'entityName' => 'order_delivery',
                        'hiddenFromWebhook' => true,
                    ],
                    'orderDeliveryId' => [
                        'type' => 'string',
                    ],
                ],
                'aware' => [
                    OrderDeliveryAware::class,
                    lcfirst((new \ReflectionClass(OrderDeliveryAware::class))->getShortName()),
                    ScalarValuesAware::class,
                    lcfirst((new \ReflectionClass(ScalarValuesAware::class))->getShortName()),
                    MailAware::class,
                    lcfirst((new \ReflectionClass(MailAware::class))->getShortName()),
                    SalesChannelAware::class,
                    lcfirst((new \ReflectionClass(SalesChannelAware::class))->getShortName()),
                    OrderAware::class,
                    lcfirst((new \ReflectionClass(OrderAware::class))->getShortName()),
                    CustomerAware::class,
                    lcfirst((new \ReflectionClass(CustomerAware::class))->getShortName()),
                    A11yRenderedDocumentAware::class,
                    lcfirst((new \ReflectionClass(A11yRenderedDocumentAware::class))->getShortName()),
                ],
            ],
            [
                'extensions' => [],
                'name' => 'state_enter.order_transaction.state.paid',
                'class' => OrderTransactionStateMachineStateChangeEvent::class,
                'data' => [
                    'order' => [
                        'type' => 'entity',
                        'entityClass' => OrderDefinition::class,
                        'entityName' => 'order',
                    ],
                    'orderTransaction' => [
                        'type' => 'entity',
                        'entityClass' => OrderTransactionDefinition::class,
                        'entityName' => 'order_transaction',
                        'hiddenFromWebhook' => true,
                    ],
                    'orderTransactionId' => [
                        'type' => 'string',
                    ],
                ],
                'aware' => [
                    OrderTransactionAware::class,
                    lcfirst((new \ReflectionClass(OrderTransactionAware::class))->getShortName()),
                    ScalarValuesAware::class,
                    lcfirst((new \ReflectionClass(ScalarValuesAware::class))->getShortName()),
                    MailAware::class,
                    lcfirst((new \ReflectionClass(MailAware::class))->getShortName()),
                    SalesChannelAware::class,
                    lcfirst((new \ReflectionClass(SalesChannelAware::class))->getShortName()),
                    OrderAware::class,
                    lcfirst((new \ReflectionClass(OrderAware::class))->getShortName()),
                    CustomerAware::class,
                    lcfirst((new \ReflectionClass(CustomerAware::class))->getShortName()),
                    A11yRenderedDocumentAware::class,
                    lcfirst((new \ReflectionClass(A11yRenderedDocumentAware::class))->getShortName()),
                ],
            ],
        ];

        foreach ($expected as $event) {
            $actualEvents = array_values(array_filter($response, static fn (array $x): bool => $x['name'] === $event['name']));
            static::assertNotCount(0, $actualEvents, 'Event with name "' . $event['name'] . '" not found');
            sort($event['aware']);
            sort($actualEvents[0]['aware']);
            static::assertCount(1, $actualEvents);
            static::assertSame($event, $actualEvents[0], $event['name']);
        }
    }

    public function testFlowActionsRoute(): void
    {
        $url = '/api/_info/flow-actions.json';
        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, $url);

        $content = $client->getResponse()->getContent();
        static::assertNotFalse($content);
        static::assertJson($content);

        $response = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());

        $expected = [
            [
                'extensions' => [],
                'name' => 'action.add.order.tag',
                'requirements' => [
                    'orderAware',
                ],
                'delayable' => true,
            ],
        ];

        foreach ($expected as $action) {
            $actualActions = array_values(array_filter($response, static fn (array $x): bool => $x['name'] === $action['name']));
            static::assertNotCount(0, $actualActions, 'Event with name "' . $action['name'] . '" not found');
            static::assertCount(1, $actualActions);
            static::assertSame($action, $actualActions[0]);
        }
    }

    public function testFlowActionRouteHasAppFlowActions(): void
    {
        $aclRoleId = Uuid::randomHex();
        $this->createAclRole($aclRoleId);

        $appId = Uuid::randomHex();
        $this->createApp($appId, $aclRoleId);

        $flowAppId = Uuid::randomHex();
        $this->createAppFlowAction($flowAppId, $appId);

        $url = '/api/_info/flow-actions.json';
        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, $url);

        $content = $client->getResponse()->getContent();
        static::assertNotFalse($content);
        static::assertJson($content);

        $response = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        $expected = [
            [
                'extensions' => [],
                'name' => 'telegram.send.message',
                'requirements' => [
                    'orderaware',
                ],
                'delayable' => true,
            ],
        ];

        foreach ($expected as $action) {
            $actualActions = array_values(array_filter($response, static fn (array $x): bool => $x['name'] === $action['name']));
            static::assertNotCount(0, $actualActions, 'Event with name "' . $action['name'] . '" not found');
            static::assertCount(1, $actualActions);
            static::assertSame($action, $actualActions[0]);
        }
    }

    public function testMailAwareBusinessEventRoute(): void
    {
        $url = '/api/_info/events.json';
        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, $url);

        $content = $client->getResponse()->getContent();
        static::assertNotFalse($content);
        static::assertJson($content);

        $response = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());

        foreach ($response as $event) {
            if (\in_array($event['name'], ['mail.after.create.message', 'mail.before.send', 'mail.sent'], true)) {
                static::assertNotContains(MailAware::class, $event['aware']);

                continue;
            }

            static::assertContains(MailAware::class, $event['aware'], $event['name']);
        }
    }

    public function testFlowBusinessEventRouteHasAppFlowEvents(): void
    {
        $aclRoleId = Uuid::randomHex();
        $this->createAclRole($aclRoleId);

        $appId = Uuid::randomHex();
        $this->createApp($appId, $aclRoleId);

        $flowAppId = Uuid::randomHex();
        $this->createAppFlowEvent($flowAppId, $appId);

        $url = '/api/_info/events.json';
        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, $url);

        $content = $client->getResponse()->getContent();
        static::assertNotFalse($content);
        static::assertJson($content);

        $response = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        $expected = [
            [
                'extensions' => [],
                'name' => 'customer.wishlist',
                'class' => CustomAppEvent::class,
                'data' => [],
                'aware' => [
                    'mailAware',
                    'customerAware',
                ],
            ],
        ];

        foreach ($expected as $event) {
            $actualEvent = array_values(array_filter($response, static function (array $x) use ($event): bool {
                return $x['name'] === $event['name'];
            }));

            static::assertNotCount(0, $actualEvent, 'Event with name "' . $event['name'] . '" not found');
            static::assertCount(1, $actualEvent);
            static::assertSame($event, $actualEvent[0]);
        }
    }

    public function testFetchApiRoutes(): void
    {
        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, '/api/_info/routes');

        $content = $client->getResponse()->getContent();
        static::assertNotFalse($content);
        static::assertJson($content);
        static::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());

        $routes = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        foreach ($routes['endpoints'] as $route) {
            static::assertArrayHasKey('path', $route);
            static::assertArrayHasKey('methods', $route);
        }
    }

    public function testContentSystemEntityTypes(): void
    {
        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, '/api/_info/content-system-entity-types.json');

        $response = $client->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $content = $response->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($data);
        static::assertArrayHasKey('entityTypes', $data);
        static::assertIsArray($data['entityTypes']);
        static::assertContains('product', $data['entityTypes']);
        static::assertContains('category', $data['entityTypes']);
        static::assertContains('landing_page', $data['entityTypes']);
    }

    /**
     * Proves the category provider really reaches the endpoint through the DI tag, which is the half of the
     * data-mapping catalogue a unit test with a stubbed registry cannot see.
     */
    public function testContentSystemMappingCandidates(): void
    {
        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, '/api/_info/content-system-mapping-candidates.json');

        $response = $client->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $content = $response->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($data);
        static::assertIsArray($data['mappingCandidates'] ?? null);
        static::assertIsArray($data['mappingCandidates']['category'] ?? null);

        $paths = array_column($data['mappingCandidates']['category'], 'path');

        static::assertContains('category.name', $paths);
        static::assertContains('category.media', $paths);

        $candidatesByPath = array_column($data['mappingCandidates']['category'], null, 'path');
        $nameCandidate = $candidatesByPath['category.name'] ?? null;
        static::assertIsArray($nameCandidate);
        static::assertSame('{{map:category.name}}', $nameCandidate['canonicalToken']);
        static::assertSame('{{map:item@category.name}}', $nameCandidate['canonicalItemToken']);

        foreach ($paths as $path) {
            static::assertStringStartsWith('category.', (string) $path);
        }

        static::assertSame([], $data['mappingCandidates']['none']);
    }

    public function testContentSystemMappingCandidatesWithOnlyContentLayoutReadPermission(): void
    {
        $browser = $this->getBrowser();
        $publicName = 'mapping_public_' . Uuid::randomHex();
        $privateName = 'mapping_private_' . Uuid::randomHex();
        static::getContainer()->get('custom_field_set.repository')->create([[
            'id' => Uuid::randomHex(),
            'name' => 'mapping_catalogue_' . Uuid::randomHex(),
            'active' => true,
            'relations' => [['entityName' => 'product']],
            'customFields' => [[
                'name' => $publicName,
                'type' => 'text',
                'active' => true,
                'storeApiAware' => true,
                'config' => [
                    'label' => ['en-GB' => 'Material'],
                    'helpText' => ['en-GB' => 'The product material'],
                ],
            ], [
                'name' => $privateName,
                'type' => 'text',
                'active' => true,
                'storeApiAware' => false,
            ]],
        ]], Context::createDefaultContext());
        TestUser::createNewTestUser(
            $browser->getContainer()->get(Connection::class),
            ['content_layout:read'],
        )->authorizeBrowser($browser);

        $browser->request(Request::METHOD_GET, '/api/_info/content-system-mapping-candidates.json');

        $response = $browser->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $content = $response->getContent();
        static::assertIsString($content);
        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        $productCandidates = array_column($data['mappingCandidates']['product'], null, 'path');
        static::assertArrayHasKey('product.name', $productCandidates);
        $publicCandidate = $productCandidates['product.customFields.' . $publicName];
        static::assertSame(['en-GB' => 'Material'], $publicCandidate['labelTranslations']);
        static::assertSame(['en-GB' => 'The product material'], $publicCandidate['descriptionTranslations']);
        static::assertArrayNotHasKey('product.customFields.' . $privateName, $productCandidates);
    }

    public function testContentSystemMappingCandidatesRequiresContentLayoutReadPermission(): void
    {
        $browser = $this->getBrowser();
        TestUser::createNewTestUser(
            $browser->getContainer()->get(Connection::class),
            ['custom_field:read'],
        )->authorizeBrowser($browser);

        $browser->request(Request::METHOD_GET, '/api/_info/content-system-mapping-candidates.json');

        static::assertSame(Response::HTTP_FORBIDDEN, $browser->getResponse()->getStatusCode());
    }

    public function testContentSystemRootSources(): void
    {
        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, '/api/_info/content-system-root-sources.json');

        $response = $client->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $content = $response->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($data);
        static::assertArrayHasKey('rootSources', $data);
        static::assertIsArray($data['rootSources']);

        $registry = static::getContainer()->get(RootSourceRegistry::class);
        static::assertInstanceOf(RootSourceRegistry::class, $registry);

        static::assertSame(
            $registry->knownRootSources(),
            array_column($data['rootSources'], 'id'),
        );

        $byId = array_column($data['rootSources'], null, 'id');

        static::assertArrayHasKey('product', $byId);
        static::assertSame('entity', $byId['product']['kind']);
        static::assertSame([
            [
                'contextKey' => 'product',
                'fqcn' => SalesChannelProductEntity::class,
                'contextType' => 'single',
                'distribution' => 'broadcast',
            ],
            [
                'contextKey' => 'configuratorSettings',
                'fqcn' => PropertyGroupCollection::class,
                'contextType' => 'single',
                'distribution' => 'broadcast',
            ],
            [
                'contextKey' => 'reviews',
                'fqcn' => ProductReviewResult::class,
                'contextType' => 'single',
                'distribution' => 'broadcast',
            ],
            [
                'contextKey' => 'crossSellings',
                'fqcn' => CrossSellingElementCollection::class,
                'contextType' => 'single',
                'distribution' => 'broadcast',
            ],
        ], $byId['product']['providedContext']);

        static::assertArrayHasKey('none', $byId);
        static::assertSame('none', $byId['none']['kind']);
        static::assertSame([], $byId['none']['providedContext']);
    }

    public function testContentSystemElementTypes(): void
    {
        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, '/api/_info/content-system-element-types.json');

        $response = $client->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $content = $response->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($data);
        static::assertArrayHasKey('types', $data);
        static::assertIsArray($data['types']);
        static::assertSame(
            ['xs' => ['sm', 'lg'], 'sm' => ['lg'], 'md' => ['lg'], 'lg' => [], 'xl' => ['lg'], 'xxl' => ['xl', 'lg']],
            $data['breakpointFallbacks'],
        );

        $typesByName = [];
        foreach ($data['types'] as $type) {
            static::assertArrayHasKey('bindingSpecifications', $type);
            $typesByName[$type['name']] = $type;
        }

        // The Image type declares its `media` reference property with `resolvedBy: mediaId`, so the binding
        // loader synthesizes this type's own default specification: its id is the type name itself, its label
        // falls back to the type's `meta.label`, and it wires the `media` reference from the entity loader
        // against the undeclared `mediaId` storage key. A synthesized default carries no inputs.
        static::assertArrayHasKey('Sw:Media:Image', $typesByName);
        static::assertSame(
            [
                'id' => 'Sw:Media:Image',
                'type' => 'Sw:Media:Image',
                'label' => 'Image',
                // 'Sw:Media:Image' === 'Sw:Media:Image', so this synthesized specification is the type's default.
                'default' => true,
                'resolves' => [
                    'media' => ['loader' => 'entity', 'config' => ['entity' => 'media', 'property' => 'mediaId']],
                ],
                'inputs' => [],
            ],
            $typesByName['Sw:Media:Image']['bindingSpecifications']['core:Sw:Media:Image'],
        );

        static::assertArrayHasKey('Sw:Product:Listing', $typesByName);
        static::assertSame(
            [['filters-panel', null], ['product-grid', null], ['product-card', ['over' => 'listing', 'as' => 'product']], ['pagination', null]],
            array_map(static fn (array $slot): array => [$slot['name'], $slot['repeat']], $typesByName['Sw:Product:Listing']['slots']),
        );

        static::assertArrayHasKey('Sw:Product:Slider', $typesByName);
        static::assertSame(
            [['product-card', ['over' => 'products', 'as' => 'product']]],
            array_map(static fn (array $slot): array => [$slot['name'], $slot['repeat']], $typesByName['Sw:Product:Slider']['slots']),
        );

        // A type with no registered specification carries an empty map, encoded as {} on the wire.
        static::assertArrayHasKey('Sw:Content:Text', $typesByName);
        static::assertSame([], $typesByName['Sw:Content:Text']['bindingSpecifications']);
        static::assertStringContainsString('"bindingSpecifications":{}', $content);
    }

    public function testPublishesTranslatableFlagForTranslatableProperty(): void
    {
        [$typesByName] = $this->requestElementTypesWithStorageSchema();

        // content/text.yaml declares `text` as a translatable string with a default and no `required`, so the
        // property tier publishes it as a non-required string carrying its default, flagged translatable so a
        // client knows the stored value is a language map of that scalar. The default itself is a long
        // editorial paragraph, so only its presence and type are pinned.
        static::assertArrayHasKey('Sw:Content:Text', $typesByName);
        $text = $typesByName['Sw:Content:Text']['storageSchema']['text'];
        static::assertSame('property', $text['kind']);
        static::assertSame('string', $text['type']);
        static::assertFalse($text['required']);
        static::assertArrayHasKey('default', $text);
        static::assertIsString($text['default']);
        static::assertTrue($text['translatable']);
    }

    public function testOmitsTranslatableFlagForPlainStringProperty(): void
    {
        [$typesByName] = $this->requestElementTypesWithStorageSchema();

        static::assertArrayNotHasKey(
            'translatable',
            $typesByName['Sw:Grid:Container']['storageSchema']['maxWidth'],
        );
    }

    public function testPublishesStructuredGridLayoutSchema(): void
    {
        [$typesByName] = $this->requestElementTypesWithStorageSchema();
        $grid = $typesByName['Sw:Grid:Container'];

        $mode = $grid['properties']['mode'];
        static::assertSame('explicit', $mode['default']);
        static::assertSame(['explicit', 'auto-fit', 'max-content'], $mode['enum']);
        static::assertSame($mode['enum'], array_column($mode['adminUI']['props']['options'], 'value'));
        static::assertSame(
            ['field' => 'mode', 'equals' => 'auto-fit'],
            $grid['properties']['itemMinWidth']['adminUI']['visibleWhen'],
        );

        $layout = $grid['properties']['gridLayout'];
        static::assertSame('general', $layout['adminUI']['panel']);
        static::assertSame(['field' => 'mode', 'equals' => 'explicit'], $layout['adminUI']['visibleWhen']);
        static::assertSame('object', $layout['type']);
        static::assertTrue($layout['properties']['lg']['required']);
        static::assertFalse($layout['properties']['xs']['required']);
        static::assertSame('object', $layout['properties']['xxl']['type']);
        static::assertSame('array', $layout['properties']['xs']['properties']['columns']['type']);
        static::assertSame('object', $layout['properties']['xs']['properties']['columns']['items']['type']);
        static::assertSame('array', $layout['properties']['xs']['properties']['areas']['items']['type']);
        static::assertSame('string', $layout['properties']['xs']['properties']['areas']['items']['items']['type']);
    }

    public function testDerivesResolvedByStorageKeyFromMediaSpecification(): void
    {
        [$typesByName] = $this->requestElementTypesWithStorageSchema();

        // media/image.yaml declares `media` with `resolvedBy: mediaId`, so the storage key is derived from the
        // synthesized `core:Sw:Media:Image` specification's `resolves.media.config.property`, and its type is
        // the entity loader's `referencedType` for that config key.
        static::assertArrayHasKey('Sw:Media:Image', $typesByName);
        static::assertSame(
            ['kind' => 'resolvedByStorage', 'type' => 'string', 'required' => true],
            $typesByName['Sw:Media:Image']['storageSchema']['mediaId'],
        );

        // The declared FQCN property is filled by the pipeline, never stored, so it contributes no entry.
        static::assertArrayNotHasKey('media', $typesByName['Sw:Media:Image']['storageSchema']);
    }

    public function testEncodesEmptyStorageSchemaAsObject(): void
    {
        [$typesByName, $content] = $this->requestElementTypesWithStorageSchema();

        // The quantity selector retains `resolvedBy: productId` alongside its default product mapping,
        // so manual product selection remains available after unmapping.
        static::assertArrayHasKey('Sw:Product:QuantitySelector', $typesByName);
        static::assertSame(
            ['productId' => ['kind' => 'resolvedByStorage', 'type' => 'string', 'required' => true]],
            $typesByName['Sw:Product:QuantitySelector']['storageSchema'],
        );

        // The property-free test type has no storage keys. Its empty schema must be encoded as {} rather
        // than [], independently of changes to shipped element definitions.
        static::assertArrayHasKey(TestElementTypeLoader::RESOLVABLE, $typesByName);
        static::assertSame([], $typesByName[TestElementTypeLoader::RESOLVABLE]['storageSchema']);
        static::assertStringContainsString('"storageSchema":{}', $content);
    }

    public function testFetchMessageStats(): void
    {
        $statsService = $this->getContainer()->get(StatsService::class);
        $statsService->registerMessage(new Envelope(new \stdClass(), [
            new SentAtStamp(new \DateTimeImmutable('@' . (time() - 2))),
        ]));
        $statsService->registerMessage(new Envelope(new \stdClass(), [
            new SentAtStamp(new \DateTimeImmutable('@' . (time() - 1))),
        ]));

        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, '/api/_info/message-stats.json');

        $content = $client->getResponse()->getContent();
        static::assertNotFalse($content);
        static::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());

        static::assertJson($content);
        $stats = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        static::assertIsArray($stats);
        static::assertArrayHasKey('enabled', $stats);
        static::assertTrue($stats['enabled']);
        static::assertArrayHasKey('stats', $stats);
        static::assertIsArray($stats['stats']);
        static::assertArrayHasKey('totalMessagesProcessed', $stats['stats']);
        static::assertGreaterThanOrEqual(2, $stats['stats']['totalMessagesProcessed']);
        static::assertArrayHasKey('processedSince', $stats['stats']);
        static::assertInstanceOf(\DateTimeInterface::class, \DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC3339_EXTENDED, $stats['stats']['processedSince']));
        static::assertArrayHasKey('averageTimeInQueue', $stats['stats']);
        static::assertIsFloat($stats['stats']['averageTimeInQueue']);
        static::assertArrayHasKey('messageTypeStats', $stats['stats']);
        static::assertIsArray($stats['stats']['messageTypeStats']);
        static::assertArrayHasKey('type', $stats['stats']['messageTypeStats'][0]);
        static::assertSame('stdClass', $stats['stats']['messageTypeStats'][0]['type']);
        static::assertArrayHasKey('count', $stats['stats']['messageTypeStats'][0]);
    }

    /**
     * @return array{array<string, array<string, mixed>>, string}
     */
    private function requestElementTypesWithStorageSchema(): array
    {
        $client = $this->getBrowser();
        $client->request(Request::METHOD_GET, '/api/_info/content-system-element-types.json');

        $response = $client->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $content = $response->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($data);
        static::assertArrayHasKey('types', $data);
        static::assertIsArray($data['types']);

        $typesByName = [];
        foreach ($data['types'] as $type) {
            static::assertIsArray($type);
            static::assertArrayHasKey('storageSchema', $type);
            $typesByName[$type['name']] = $type;
        }

        return [$typesByName, $content];
    }

    private function createApp(string $appId, string $aclRoleId): void
    {
        $this->connection->insert('app', [
            'id' => Uuid::fromHexToBytes($appId),
            'name' => 'flowbuilderactionapp',
            'active' => 1,
            'path' => 'custom/apps/flowbuilderactionapp',
            'version' => '1.0.0',
            'configurable' => 0,
            'app_secret' => 'appSecret',
            'acl_role_id' => Uuid::fromHexToBytes($aclRoleId),
            'integration_id' => $this->getIntegrationId(),
            'created_at' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    private function createAppFlowAction(string $flowAppId, string $appId): void
    {
        $this->connection->insert('app_flow_action', [
            'id' => Uuid::fromHexToBytes($flowAppId),
            'app_id' => Uuid::fromHexToBytes($appId),
            'name' => 'telegram.send.message',
            'badge' => 'Telegram',
            'url' => 'https://example.xyz',
            'delayable' => true,
            'requirements' => json_encode(['orderaware'], \JSON_THROW_ON_ERROR),
            'created_at' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    private function createAppFlowEvent(string $flowAppId, string $appId): void
    {
        $this->connection->insert('app_flow_event', [
            'id' => Uuid::fromHexToBytes($flowAppId),
            'app_id' => Uuid::fromHexToBytes($appId),
            'name' => 'customer.wishlist',
            'aware' => json_encode(['mailAware', 'customerAware'], \JSON_THROW_ON_ERROR),
            'created_at' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    private function getIntegrationId(): string
    {
        $integrationId = Uuid::randomBytes();

        $this->connection->insert('integration', [
            'id' => $integrationId,
            'access_key' => 'test',
            'secret_access_key' => 'test',
            'label' => 'test',
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $integrationId;
    }

    private function createAclRole(string $aclRoleId): void
    {
        $this->connection->insert('acl_role', [
            'id' => Uuid::fromHexToBytes($aclRoleId),
            'name' => 'aclTest',
            'privileges' => json_encode(['users_and_permissions.viewer'], \JSON_THROW_ON_ERROR),
            'created_at' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }
}
