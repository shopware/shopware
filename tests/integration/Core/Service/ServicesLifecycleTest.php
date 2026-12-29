<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Service;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\App\Event\AppPermissionsUpdated;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Service\DTO\Service;
use Shopware\Core\Service\LifecycleManager;
use Shopware\Core\Service\Permission\PermissionsConsent;
use Shopware\Core\Service\Permission\PermissionsService;
use Shopware\Core\Service\ServiceStorage;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * @internal
 */
#[Package('framework')]
class ServicesLifecycleTest extends TestCase
{
    use EnvTestBehaviour;
    use IntegrationTestBehaviour;

    private const ONE = 'ExampleOneService';

    private const TWO = 'ExampleTwoService';

    private const CONFIG_KEY_CONSENT = 'core.services.permissionsConsent';

    private LifecycleManager $manager;

    private ServiceStorage $storage;

    private PermissionsService $permissions;

    private SystemConfigService $config;

    private Connection $connection;

    private Context $context;

    private FakeServiceRegistry $registry;

    protected function setUp(): void
    {
        $this->bootKernelWithServicesEnabled();
        $this->registry = new FakeServiceRegistry();
        $this->registry->publish(self::ONE, '1.0.0', ['shopware_account']);
        $this->registry->publish(self::TWO, '1.2.0', ['service_consent']);
        $this->registry->replaceIn(static::getContainer());

        $container = static::getContainer();
        $this->manager = $container->get(LifecycleManager::class);
        $this->storage = $container->get(ServiceStorage::class);
        $this->permissions = $container->get(PermissionsService::class);
        $this->config = $container->get(SystemConfigService::class);
        $this->connection = $container->get(Connection::class);
        $this->context = Context::createDefaultContext();
    }

    /**
     * Steps:
     * 1. Log into the account, grant consent.
     * 2. Reconcile against a registry listing both services.
     *
     * Expected:
     * - Both are installed active at the published revision.
     * - Each holds its manifest privileges; nothing is left requested.
     */
    public function testReconcileInstallsListedServicesActiveWithTheirPrivilegesGranted(): void
    {
        $this->logIntoShopwareAccount();
        $this->grantConsent();

        static::assertSame([self::ONE, self::TWO], $this->manager->reconcile($this->context));

        $one = $this->assertInstalled(self::ONE, '1.0.0');
        static::assertTrue($one->active);
        static::assertSame(['order:read'], $one->privileges);
        static::assertSame([], $one->requestedPrivileges);
        static::assertSame(['shopware_account'], $one->requirements);

        $two = $this->assertInstalled(self::TWO, '1.2.0');
        static::assertTrue($two->active);
        static::assertEqualsCanonicalizing(['product:read', 'order:read'], $two->privileges);
        static::assertSame([], $two->requestedPrivileges);
        static::assertSame(['service_consent'], $two->requirements);
    }

    /**
     * Steps:
     * 1. Registry lists one service that requires services to be enabled.
     * 2. Disable services, reconcile.
     *
     * Expected:
     * - Nothing is installed.
     */
    public function testReconcileSkipsInstallationWhileServicesAreDisabled(): void
    {
        $this->registry->unlist(self::ONE);
        $this->registry->publish(self::TWO, '1.2.0', ['services_enabled']);
        $this->manager->disable($this->context);

        static::assertSame([], $this->manager->reconcile($this->context));
        static::assertNull($this->storage->findByName(self::TWO, $this->context));
    }

    /**
     * Steps:
     * 1. Registry lists one service with a requirement this shop does not know.
     * 2. Reconcile.
     *
     * Expected:
     * - Nothing is installed.
     */
    public function testReconcileSkipsInstallationForAnUnknownRequirement(): void
    {
        $this->registry->unlist(self::ONE);
        $this->registry->publish(self::TWO, '1.2.0', ['example_unknown_requirement']);

        static::assertSame([], $this->manager->reconcile($this->context));
        static::assertNull($this->storage->findByName(self::TWO, $this->context));
    }

    /**
     * Steps:
     * 1. Install both services.
     * 2. Registry publishes a new revision of the consent-bound service, requirements unchanged.
     * 3. Reconcile.
     *
     * Expected:
     * - Same app row at the new revision, privileges still granted.
     * - The other service is untouched.
     */
    public function testReconcileUpdatesACompatibleRevisionInPlace(): void
    {
        $this->logIntoShopwareAccount();
        $this->grantConsent();
        $this->manager->reconcile($this->context);
        $two = $this->assertInstalled(self::TWO, '1.2.0');

        $this->registry->publish(self::TWO, '1.3.0', ['service_consent']);

        $this->manager->reconcile($this->context);

        $updated = $this->assertInstalled(self::TWO, '1.3.0');
        static::assertSame($two->id, $updated->id);
        static::assertEqualsCanonicalizing(['product:read', 'order:read'], $updated->privileges);
        static::assertSame([], $updated->requestedPrivileges);

        $one = $this->assertInstalled(self::ONE, '1.0.0');
        static::assertSame(['order:read'], $one->privileges);
    }

    /**
     * Steps:
     * 1. Install both services.
     * 2. Registry publishes a revision of the consent-bound service that requires services enabled.
     * 3. Disable services, reconcile.
     *
     * Expected:
     * - The consent-bound service is uninstalled.
     * - The account-bound service keeps its privileges.
     */
    public function testReconcileUninstallsWhenThePublishedRevisionClosesTheInstallationGate(): void
    {
        $this->logIntoShopwareAccount();
        $this->grantConsent();
        $this->manager->reconcile($this->context);
        $this->assertInstalled(self::TWO, '1.2.0');

        $this->registry->publish(self::TWO, '1.3.0', ['services_enabled']);
        $this->manager->disable($this->context);

        $this->manager->reconcile($this->context);

        static::assertNull($this->storage->findByName(self::TWO, $this->context));
        $one = $this->assertInstalled(self::ONE, '1.0.0');
        static::assertSame(['order:read'], $one->privileges);
    }

    /**
     * Steps:
     * 1. Install both services.
     * 2. Registry publishes a revision of the consent-bound service with a requirement this shop does not know.
     * 3. Reconcile.
     *
     * Expected:
     * - The consent-bound service is uninstalled.
     * - The account-bound service keeps its privileges.
     */
    public function testReconcileUninstallsWhenThePublishedRevisionRequiresSomethingUnknown(): void
    {
        $this->logIntoShopwareAccount();
        $this->grantConsent();
        $this->manager->reconcile($this->context);
        $this->assertInstalled(self::TWO, '1.2.0');

        $this->registry->publish(self::TWO, '1.3.0', ['example_unknown_requirement']);

        $this->manager->reconcile($this->context);

        static::assertNull($this->storage->findByName(self::TWO, $this->context));
        $one = $this->assertInstalled(self::ONE, '1.0.0');
        static::assertSame(['order:read'], $one->privileges);
    }

    /**
     * Steps:
     * 1. Registry lists the second service as requiring services enabled; log in, reconcile.
     * 2. Disable services.
     *
     * Expected:
     * - The service requiring services enabled is uninstalled without a reconcile.
     * - The account-bound service stays installed with its privileges.
     */
    public function testDisablingServicesUninstallsTheServicesThatRequireThem(): void
    {
        $this->registry->publish(self::TWO, '1.2.0', ['services_enabled']);
        $this->logIntoShopwareAccount();
        $this->manager->reconcile($this->context);
        $this->assertInstalled(self::TWO, '1.2.0');

        $this->manager->disable($this->context);

        static::assertNull($this->storage->findByName(self::TWO, $this->context));
        $one = $this->assertInstalled(self::ONE, '1.0.0');
        static::assertSame(['order:read'], $one->privileges);
    }

    /**
     * Steps:
     * 1. Install both services.
     * 2. Log out without the logout event, reconcile.
     * 3. Log back in without the login event, reconcile.
     *
     * Expected:
     * - Logged out: privileges revoked and requested again; the service stays active.
     * - Logged in: privileges granted again.
     */
    public function testReconcileRepairsMissedAccountChangesWithoutARevisionChange(): void
    {
        $this->logIntoShopwareAccount();
        $this->grantConsent();
        $this->manager->reconcile($this->context);
        $installed = $this->assertInstalled(self::ONE, '1.0.0');
        static::assertSame(['order:read'], $installed->privileges);

        $this->logOutOfShopwareAccount();
        $this->manager->reconcile($this->context);

        $drifted = $this->assertInstalled(self::ONE, '1.0.0');
        static::assertSame([], $drifted->privileges);
        static::assertEqualsCanonicalizing($installed->privileges, $drifted->requestedPrivileges);
        static::assertTrue($drifted->active);

        $this->logIntoShopwareAccount();
        $this->manager->reconcile($this->context);

        $repaired = $this->assertInstalled(self::ONE, '1.0.0');
        static::assertEqualsCanonicalizing($installed->privileges, $repaired->privileges);
        static::assertSame([], $repaired->requestedPrivileges);
        static::assertTrue($repaired->active);
    }

    /**
     * Steps:
     * 1. Install both services.
     * 2. Drop consent without the revoke event, reconcile.
     * 3. Restore consent without the grant event, reconcile.
     *
     * Expected:
     * - Dropped: privileges revoked and requested again.
     * - Restored: privileges granted again.
     */
    public function testReconcileRepairsMissedConsentChangesWithoutARevisionChange(): void
    {
        $this->logIntoShopwareAccount();
        $this->grantConsent();
        $this->manager->reconcile($this->context);
        $installed = $this->assertInstalled(self::TWO, '1.2.0');
        static::assertEqualsCanonicalizing(['product:read', 'order:read'], $installed->privileges);

        $this->dropConsentWithoutEvents();
        $this->manager->reconcile($this->context);

        $drifted = $this->assertInstalled(self::TWO, '1.2.0');
        static::assertSame([], $drifted->privileges);
        static::assertEqualsCanonicalizing($installed->privileges, $drifted->requestedPrivileges);

        $this->restoreConsentWithoutEvents();
        $this->manager->reconcile($this->context);

        $repaired = $this->assertInstalled(self::TWO, '1.2.0');
        static::assertEqualsCanonicalizing($installed->privileges, $repaired->privileges);
        static::assertSame([], $repaired->requestedPrivileges);
    }

    /**
     * Steps:
     * 1. Log into the account, grant consent.
     * 2. Registry lists the unsupported service first; its app info answers 422.
     * 3. Reconcile twice.
     *
     * Expected:
     * - The supported service is installed with its privileges on the first pass.
     * - The unsupported one is not installed and is asked for again on the second pass.
     */
    public function testAnUnsupportedServiceDoesNotBlockTheNextServiceAndIsRetried(): void
    {
        $this->logIntoShopwareAccount();
        $this->grantConsent();
        // lists the unsupported service first
        $this->registry->unlist(self::ONE);
        $this->registry->publish(self::ONE, '1.0.0', ['shopware_account']);
        $attempts = 0;
        $this->registry->answerAppInfo(self::TWO, static function () use (&$attempts): JsonMockResponse {
            ++$attempts;

            return new JsonMockResponse([
                'errors' => [
                    'type' => 'unsupported_platform_version',
                    'detail' => 'No supported app version for Shopware platform version "6.7.0.0"',
                    'available_versions' => ['6.8.0.0'],
                ],
            ], ['http_code' => 422]);
        });

        static::assertSame([self::ONE], $this->manager->reconcile($this->context));

        $one = $this->assertInstalled(self::ONE, '1.0.0');
        static::assertSame(['order:read'], $one->privileges);
        static::assertNull($this->storage->findByName(self::TWO, $this->context));

        $this->manager->reconcile($this->context);

        static::assertSame(2, $attempts);
    }

    /**
     * Steps:
     * 1. Install both services.
     * 2. Reconcile again while counting permission updates.
     *
     * Expected:
     * - Nothing is reported installed, no permission update fires.
     * - Both services are unchanged: id, active, version, privileges.
     */
    public function testAConvergedReconcileIsANoOp(): void
    {
        $this->logIntoShopwareAccount();
        $this->grantConsent();
        $this->manager->reconcile($this->context);
        $one = $this->assertInstalled(self::ONE, '1.0.0');
        $two = $this->assertInstalled(self::TWO, '1.2.0');

        $permissionEvents = 0;
        EventHookDispatcher::fromContainer(static::getContainer())->on(AppPermissionsUpdated::class, static function () use (&$permissionEvents): void {
            ++$permissionEvents;
        });

        static::assertSame([], $this->manager->reconcile($this->context));
        static::assertSame(0, $permissionEvents);

        foreach ([$one, $two] as $before) {
            $after = $this->storage->findByName($before->name, $this->context);
            static::assertNotNull($after);
            static::assertSame($before->id, $after->id);
            static::assertSame($before->active, $after->active);
            static::assertSame($before->version, $after->version);
            static::assertSame($before->privileges, $after->privileges);
            static::assertSame($before->requestedPrivileges, $after->requestedPrivileges);
        }
    }

    /**
     * ENABLE_SERVICES defaults to "auto", which is off outside prod, and a booted container keeps the
     * value it resolved.
     */
    private function bootKernelWithServicesEnabled(): void
    {
        $this->setEnvVars(['ENABLE_SERVICES' => 'true']);
        KernelLifecycleManager::bootKernel();
    }

    private function grantConsent(): void
    {
        $this->permissions->grant('2026-09-09', Context::createDefaultContext(new AdminApiSource('test-user')));
    }

    /**
     * Writes the config directly so no PermissionsRevokedEvent fires: the drift has to survive until
     * reconcile runs.
     */
    private function dropConsentWithoutEvents(): void
    {
        $this->config->delete(self::CONFIG_KEY_CONSENT);
    }

    private function restoreConsentWithoutEvents(): void
    {
        $consent = new PermissionsConsent(
            identifier: 'test-consent',
            revision: '2026-09-09',
            consentingUserId: 'test-user',
            grantedAt: new \DateTimeImmutable('2026-09-09T00:00:00+00:00'),
        );
        $this->config->set(self::CONFIG_KEY_CONSENT, json_encode($consent, \JSON_THROW_ON_ERROR));
    }

    /**
     * Writes the token directly: there is no domain login without the store API, and no login/logout
     * event fires, which the account drift test relies on.
     */
    private function logIntoShopwareAccount(): void
    {
        $this->connection->executeStatement('UPDATE `user` SET store_token = :token', ['token' => 'test-token']);
    }

    private function logOutOfShopwareAccount(): void
    {
        $this->connection->executeStatement('UPDATE `user` SET store_token = NULL');
    }

    private function assertInstalled(string $name, string $version): Service
    {
        $service = $this->storage->findByName($name, $this->context);
        static::assertNotNull($service, \sprintf('Expected service "%s" to be installed', $name));
        static::assertSame(\sprintf('%s-%s', $version, FakeServiceRegistry::REVISION_HASH), $service->version);

        return $service;
    }
}
