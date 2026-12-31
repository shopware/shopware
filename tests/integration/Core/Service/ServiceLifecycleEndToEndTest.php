<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Service;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\Lifecycle\AppManager;
use Shopware\Core\Framework\App\Lifecycle\Parameters\AppInstallParameters;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Service\LifecycleManager;
use Shopware\Core\Service\Permission\PermissionsService;
use Shopware\Core\Service\ServiceLifecycle;
use Shopware\Tests\Integration\Core\Framework\App\FakeAppServer;
use Shopware\Tests\Integration\Core\Framework\App\GuzzleTestClientBehaviour;

/**
 * A service that replaces an installed app has to end in the same state as a freshly installed one. Only the registry
 * and the app servers are faked: the servers check every signature and use the Admin API with the key they were given.
 *
 * @internal
 */
#[Package('framework')]
class ServiceLifecycleEndToEndTest extends TestCase
{
    use AdminApiTestBehaviour;
    use EnvTestBehaviour;
    use GuzzleTestClientBehaviour;

    private const FRESH = 'ExampleFreshService';

    private const CONVERTED = 'ExampleConvertedService';

    private const GRANTED = ['active' => true, 'granted' => ['category:read', 'product:read'], 'requested' => [], 'serverActive' => true, 'api' => ['category' => 200, 'order' => 403, 'product' => 200], 'dataWebhook' => true];

    private const WITHOUT_CONSENT = ['active' => true, 'granted' => [], 'requested' => ['category:read', 'product:read'], 'serverActive' => true, 'api' => ['category' => 403, 'order' => 403, 'product' => 403], 'dataWebhook' => false];

    private const SWITCHED_OFF = ['active' => false, 'granted' => ['category:read', 'product:read'], 'requested' => [], 'serverActive' => false, 'api' => ['category' => 401, 'order' => 401, 'product' => 401], 'dataWebhook' => false];

    private const APP = ['active' => true, 'granted' => ['category:read', 'order:read'], 'requested' => [], 'serverActive' => true, 'api' => ['category' => 200, 'order' => 200, 'product' => 403], 'dataWebhook' => true];

    private Context $context;

    private LifecycleManager $manager;

    private ServiceLifecycle $lifecycle;

    private PermissionsService $permissions;

    /**
     * @var EntityRepository<AppCollection>
     */
    private EntityRepository $appRepository;

    private FakeAppServer $appServer;

    private FakeAppServer $freshServer;

    private FakeAppServer $convertedServer;

    protected function setUp(): void
    {
        $this->setEnvVars(['ENABLE_SERVICES' => 'true']);
        KernelLifecycleManager::bootKernel();
        $registry = new FakeServiceRegistry();
        $registry->publish(self::FRESH, '2.0.0', ['service_consent']);
        $registry->publish(self::CONVERTED, '2.0.0', ['service_consent']);
        $registry->replaceIn(static::getContainer());
        $this->fakeAppServers();

        $container = static::getContainer();
        $this->context = Context::createDefaultContext();
        $this->manager = $container->get(LifecycleManager::class);
        $this->lifecycle = $container->get(ServiceLifecycle::class);
        $this->permissions = $container->get(PermissionsService::class);
        $this->appRepository = $container->get('app.repository');
    }

    /**
     * Steps:
     * 1. Install the app, give the services consent, reconcile.
     * 2. Withdraw the consent.
     *
     * Expected:
     * - The converted service matches the fresh one after both steps.
     * - The key the app had can't read anything any more.
     */
    public function testConvertedServiceMatchesAFreshOneWithConsent(): void
    {
        $this->installApp();
        static::assertSame(self::APP, $this->state(self::CONVERTED, $this->appServer));
        $this->grantConsent();

        static::assertSame([self::FRESH, self::CONVERTED], $this->manager->reconcile($this->context));

        $this->assertBothServicesAre(self::GRANTED);
        static::assertSame(['category' => 403, 'order' => 403, 'product' => 403], $this->readableThroughApi($this->appServer));

        $this->permissions->revoke($this->context);
        $this->assertBothServicesAre(self::WITHOUT_CONSENT);
    }

    /**
     * Steps:
     * 1. Install the app, reconcile without the services consent.
     * 2. Give the consent, reconcile again.
     *
     * Expected:
     * - Without the consent, the app works as before and the service never hears from the shop.
     * - With it, the app is converted and matches the fresh service.
     */
    public function testTheAppIsOnlyConvertedOnceTheConsentIsGiven(): void
    {
        $this->installApp();

        static::assertSame([self::FRESH], $this->manager->reconcile($this->context));

        static::assertFalse($this->fetchApp(self::CONVERTED)->isSelfManaged());
        static::assertSame(self::APP, $this->state(self::CONVERTED, $this->appServer));
        static::assertSame('', $this->convertedServer->apiKey);

        $this->grantConsent();

        static::assertSame([self::CONVERTED], $this->manager->reconcile($this->context));
        $this->assertBothServicesAre(self::GRANTED);
    }

    /**
     * Steps:
     * 1. Install the app, give the services consent, reconcile.
     * 2. Switch both services off, then on again.
     *
     * Expected:
     * - Both servers learn about it, and the converted service matches the fresh one after both steps.
     */
    public function testConvertedServiceIsSwitchedOffAndOnLikeAFreshOne(): void
    {
        $this->installApp();
        $this->grantConsent();
        $this->manager->reconcile($this->context);

        $this->lifecycle->deactivate(self::FRESH, $this->context);
        $this->lifecycle->deactivate(self::CONVERTED, $this->context);
        $this->assertBothServicesAre(self::SWITCHED_OFF);

        $this->lifecycle->activate(self::FRESH, $this->context);
        $this->lifecycle->activate(self::CONVERTED, $this->context);
        $this->assertBothServicesAre(self::GRANTED);
    }

    /**
     * Steps:
     * 1. Install the app, switch it off.
     * 2. Give the consent, reconcile.
     *
     * Expected:
     * - The converted service is off, and its server was never told otherwise.
     */
    public function testAnAppThatIsOffStaysOffWhenItIsConverted(): void
    {
        $this->installApp();
        static::getContainer()->get(AppManager::class)->deactivate($this->fetchApp(self::CONVERTED), $this->context);
        $this->grantConsent();

        $this->manager->reconcile($this->context);

        static::assertTrue($this->fetchApp(self::CONVERTED)->isSelfManaged());
        static::assertSame(self::SWITCHED_OFF, $this->state(self::CONVERTED, $this->convertedServer));
        static::assertSame(['app.updated'], $this->convertedServer->events);
    }

    /**
     * Steps:
     * 1. Install the app, give the consent.
     * 2. Reconcile while the service refuses the registration.
     * 3. Reconcile again once the service accepts it.
     *
     * Expected:
     * - The app works as before until the service accepts it.
     * - Then it is converted.
     */
    public function testARefusedRegistrationLeavesTheAppWorkingUntilTheNextRun(): void
    {
        $this->installApp();
        $this->grantConsent();
        $this->convertedServer->registerStatus = 401;

        static::assertSame([self::FRESH], $this->manager->reconcile($this->context));

        static::assertFalse($this->fetchApp(self::CONVERTED)->isSelfManaged());
        static::assertSame(self::APP, $this->state(self::CONVERTED, $this->appServer));

        $this->convertedServer->registerStatus = 200;

        static::assertSame([self::CONVERTED], $this->manager->reconcile($this->context));
        $this->assertBothServicesAre(self::GRANTED);
    }

    /**
     * Steps:
     * 1. Install the app, give the consent.
     * 2. Reconcile while the service stores its credentials but its answer gets lost.
     * 3. Reconcile again.
     *
     * Expected:
     * - The app is not converted by the first run.
     * - The second run converts it, with credentials both sides agree on.
     */
    public function testALostConfirmationIsRepairedByTheNextRun(): void
    {
        $this->installApp();
        $this->grantConsent();
        $this->convertedServer->confirmStatus = 500;

        static::assertSame([self::FRESH], $this->manager->reconcile($this->context));
        static::assertFalse($this->fetchApp(self::CONVERTED)->isSelfManaged());

        $this->convertedServer->confirmStatus = 200;

        static::assertSame([self::CONVERTED], $this->manager->reconcile($this->context));
        $this->assertBothServicesAre(self::GRANTED);
    }

    /**
     * Steps:
     * 1. Install an app that has no server, give the consent.
     * 2. Reconcile while the service refuses the registration.
     * 3. Reconcile again once the service accepts it.
     *
     * Expected:
     * - The app is still there after the refusal, with its permissions.
     * - Then it is converted and matches the fresh service, with a key it can use.
     */
    public function testAnAppWithoutAServerIsConvertedOnceTheServiceAcceptsIt(): void
    {
        $this->installApp('app-without-setup');
        static::assertNull($this->fetchApp(self::CONVERTED)->getAppSecret());
        $this->grantConsent();
        $this->convertedServer->registerStatus = 401;

        static::assertSame([self::FRESH], $this->manager->reconcile($this->context));

        $app = $this->fetchApp(self::CONVERTED);
        static::assertFalse($app->isSelfManaged());
        static::assertSame('1.0.0', $app->getVersion());
        static::assertEqualsCanonicalizing(self::APP['granted'], array_values($app->getAclRole()?->getPrivileges() ?? []));

        $this->convertedServer->registerStatus = 200;

        static::assertSame([self::CONVERTED], $this->manager->reconcile($this->context));
        $this->assertBothServicesAre(self::GRANTED);
    }

    /**
     * @param array<string, mixed> $expected
     */
    private function assertBothServicesAre(array $expected): void
    {
        static::assertSame($expected, $this->state(self::FRESH, $this->freshServer), 'fresh service');
        static::assertSame($expected, $this->state(self::CONVERTED, $this->convertedServer), 'converted service');
    }

    /**
     * @return array<string, mixed>
     */
    private function state(string $name, FakeAppServer $server): array
    {
        $app = $this->fetchApp($name);
        $granted = $app->getAclRole()?->getPrivileges() ?? [];
        $requested = $app->getRequestedPrivileges();
        sort($granted);
        sort($requested);

        $server->events = array_values(array_diff($server->events, ['category.written']));
        static::getContainer()->get('category.repository')->create([['id' => Uuid::randomHex(), 'name' => 'test']], $this->context);

        return [
            'active' => $app->isActive(),
            'granted' => $granted,
            'requested' => $requested,
            'serverActive' => $server->active,
            'api' => $this->readableThroughApi($server),
            'dataWebhook' => \in_array('category.written', $server->events, true),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function readableThroughApi(FakeAppServer $server): array
    {
        $browser = $this->createClient(authorized: false);
        $browser->jsonRequest('POST', '/api/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $server->apiKey,
            'client_secret' => $server->secretKey,
        ]);
        $login = $browser->getResponse();
        $entities = ['category', 'order', 'product'];
        if ($login->getStatusCode() !== 200) {
            return array_fill_keys($entities, $login->getStatusCode());
        }

        $token = json_decode((string) $login->getContent(), true, 512, \JSON_THROW_ON_ERROR)['access_token'];
        $browser->setServerParameter('HTTP_Authorization', 'Bearer ' . $token);

        $result = [];
        foreach ($entities as $entity) {
            $browser->jsonRequest('POST', '/api/search/' . $entity, ['limit' => 1]);
            $result[$entity] = $browser->getResponse()->getStatusCode();
        }

        return $result;
    }

    private function installApp(string $fixture = 'app'): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/_fixtures/' . $fixture . '/' . self::CONVERTED . '/manifest.xml');

        static::getContainer()->get(AppManager::class)->install($manifest, new AppInstallParameters(), $this->context);
    }

    private function fetchApp(string $name): AppEntity
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('name', $name))->addAssociation('aclRole');
        $app = $this->appRepository->search($criteria, $this->context)->getEntities()->first();
        static::assertNotNull($app);

        return $app;
    }

    private function grantConsent(): void
    {
        $this->permissions->grant('2026-09-09', Context::createDefaultContext(new AdminApiSource('test-user')));
    }

    private function fakeAppServers(): void
    {
        $this->appServer = new FakeAppServer(self::CONVERTED);
        $this->freshServer = new FakeAppServer(self::FRESH);
        $this->convertedServer = new FakeAppServer(self::CONVERTED);

        $this->serveApps([
            'app.example.com' => $this->appServer,
            'fresh.services.example.com' => $this->freshServer,
            'converted.services.example.com' => $this->convertedServer,
        ]);
    }
}
