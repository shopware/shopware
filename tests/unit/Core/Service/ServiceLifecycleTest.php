<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleEntity;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Exception\AppXmlParsingException;
use Shopware\Core\Framework\App\Lifecycle\AppManager;
use Shopware\Core\Framework\App\Lifecycle\Parameters\AppInstallParameters;
use Shopware\Core\Framework\App\Lifecycle\Parameters\AppUpdateParameters;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\App\Manifest\ManifestFactory;
use Shopware\Core\Framework\App\Privileges\Privileges;
use Shopware\Core\Framework\App\Validation\Error\IncompatibleAppError;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Service\AppInfo;
use Shopware\Core\Service\Event\ServiceInstalledEvent;
use Shopware\Core\Service\Event\ServiceUpdatedEvent;
use Shopware\Core\Service\Requirement\Gate;
use Shopware\Core\Service\Requirement\RequirementsValidator;
use Shopware\Core\Service\ServiceClient;
use Shopware\Core\Service\ServiceClientFactory;
use Shopware\Core\Service\ServiceException;
use Shopware\Core\Service\ServiceLifecycle;
use Shopware\Core\Service\ServiceRegistry\Client;
use Shopware\Core\Service\ServiceRegistry\ServiceEntry;
use Shopware\Core\Service\ServiceRegistry\ServiceStatus;
use Shopware\Core\Service\ServiceSourceResolver;
use Shopware\Core\Service\ServiceStorage;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\Framework\Util\StaticFilesystem;
use Shopware\Tests\Unit\Core\Framework\App\AppFixture;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ServiceLifecycle::class)]
class ServiceLifecycleTest extends TestCase
{
    private AppManager&MockObject $appManager;

    private ServiceEntry $entry;

    private LoggerInterface&MockObject $logger;

    private ManifestFactory&MockObject $manifestFactory;

    private ServiceSourceResolver&MockObject $sourceResolver;

    private AppInfo $appInfo;

    private EventDispatcherInterface&MockObject $eventDispatcher;

    private RequirementsValidator&MockObject $requirementsValidator;

    private Client&Stub $registryClient;

    private ServiceClient&Stub $serviceClient;

    private ServiceClientFactory&Stub $serviceClientFactory;

    private Privileges $privileges;

    protected function setUp(): void
    {
        $this->appManager = $this->createMock(AppManager::class);
        $this->entry = new ServiceEntry('MyCoolService', 'MyCoolService', 'https://example.com', '/service/lifecycle/choose-app', true, ServiceStatus::ACTIVE);
        $this->appInfo = new AppInfo('MyCoolService', '6.6.0.0', 'a1bcd', '6.6.0.0-a1bcd', 'https://example.com/service/lifecycle/app-zip/6.6.0.0', ['service_consent'], 'sha256', '6.6.0.0');
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->manifestFactory = $this->createMock(ManifestFactory::class);
        $this->sourceResolver = $this->createMock(ServiceSourceResolver::class);
        $this->eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $this->requirementsValidator = $this->createMock(RequirementsValidator::class);
        $this->registryClient = static::createStub(Client::class);
        $this->serviceClient = static::createStub(ServiceClient::class);
        $this->serviceClientFactory = static::createStub(ServiceClientFactory::class);
        $this->privileges = static::createStub(Privileges::class);
    }

    public function testInstallInstallsWhenInstallationRequirementsAreMet(): void
    {
        $this->fetchReturnsAppInfo();
        $this->requirementsMet(true);

        $this->sourceResolver->expects($this->once())
            ->method('filesystemForVersion')
            ->with($this->appInfo)
            ->willReturn(new StaticFilesystem());

        $this->manifestFactory
            ->expects($this->once())
            ->method('createFromXmlFile')
            ->with('/app-root/manifest.xml')
            ->willReturn($this->createManifest());

        $installParameters = null;
        $this->appManager->expects($this->once())
            ->method('install')
            ->willReturnCallback(static function (Manifest $manifest, AppInstallParameters $parameters) use (&$installParameters): void {
                $installParameters = $parameters;
                static::assertSame('https://example.com', $manifest->getPath());
                static::assertSame([
                    'version' => '6.6.0.0',
                    'hash' => 'a1bcd',
                    'revision' => '6.6.0.0-a1bcd',
                    'zip-url' => 'https://example.com/service/lifecycle/app-zip/6.6.0.0',
                    'hash-algorithm' => 'sha256',
                    'min-shop-supported-version' => '6.6.0.0',
                    'requirements' => ['service_consent'],
                ], $manifest->getSourceConfig());
                static::assertTrue($manifest->getMetadata()->isSelfManaged());
                static::assertSame('6.6.0.0-a1bcd', $manifest->getMetadata()->getVersion());
            });

        $this->eventDispatcher
            ->expects($this->once())
            ->method('dispatch')
            ->with(static::callback(static fn ($event) => $event instanceof ServiceInstalledEvent && $event->service === 'MyCoolService'));

        $this->logger->expects($this->once())->method('debug');

        static::assertTrue($this->createLifecycle($this->buildAppRepository())->install($this->entry, Context::createDefaultContext()));
        static::assertInstanceOf(AppInstallParameters::class, $installParameters);
        static::assertTrue($installParameters->acceptPermissions);
    }

    public function testInstallSkipsWhenInstallationRequirementsAreNotMet(): void
    {
        $this->fetchReturnsAppInfo();
        $this->requirementsMet(false);

        $this->appManager->expects($this->never())->method('install');
        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->logger->expects($this->never())->method('warning');
        $this->manifestFactory->expects($this->never())->method('createFromXmlFile');
        $this->sourceResolver->expects($this->never())->method('filesystemForVersion');

        static::assertFalse($this->createLifecycle($this->buildAppRepository())->install($this->entry, Context::createDefaultContext()));
    }

    public function testInstallReturnsFalseWhenAppInfoCannotBeFetched(): void
    {
        $client = static::createStub(ServiceClient::class);
        $client->method('latestAppInfo')->willThrowException(ServiceException::missingAppVersionInformation('app-version'));
        $factory = static::createStub(ServiceClientFactory::class);
        $factory->method('newFor')->willReturn($client);

        $this->requirementsValidator->expects($this->never())->method('isSatisfied');
        $this->appManager->expects($this->never())->method('install');
        $this->expectInstallMachineryIsNotUsed();

        static::assertFalse($this->createLifecycle($this->buildAppRepository(), $factory)->install($this->entry, Context::createDefaultContext()));
    }

    public function testInstallLogsErrorIfAppCannotBeInstalled(): void
    {
        $this->fetchReturnsAppInfo();
        $this->requirementsMet(true);

        $this->sourceResolver->expects($this->once())
            ->method('filesystemForVersion')
            ->with($this->appInfo)
            ->willReturn(new StaticFilesystem());

        $this->manifestFactory
            ->expects($this->once())
            ->method('createFromXmlFile')
            ->with('/app-root/manifest.xml')
            ->willReturn($this->createManifest());

        $this->appManager->expects($this->once())
            ->method('install')
            ->willThrowException(AppException::validationFailedFromErrors([new IncompatibleAppError('MyCoolService')]));

        $this->logger
            ->expects($this->once())
            ->method('warning')
            ->with('Cannot install service "MyCoolService" because of error: "App MyCoolService is not compatible with this Shopware version"');

        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->appManager->expects($this->never())->method('uninstall');

        static::assertFalse($this->createLifecycle($this->buildAppRepository([], []))->install($this->entry, Context::createDefaultContext()));
    }

    public function testInstallRollsBackTheServiceWhenTheInstallFailedAfterActivation(): void
    {
        $context = Context::createDefaultContext();
        $app = AppFixture::createAppEntity(name: 'MyCoolService', active: true);

        $this->fetchReturnsAppInfo();
        $this->requirementsMet(true);

        $this->sourceResolver->expects($this->once())
            ->method('filesystemForVersion')
            ->willReturn(new StaticFilesystem());

        $this->manifestFactory->expects($this->once())
            ->method('createFromXmlFile')
            ->willReturn($this->createManifest());

        $this->appManager->expects($this->once())
            ->method('install')
            ->willThrowException(AppException::validationFailedFromErrors([new IncompatibleAppError('MyCoolService')]));

        $this->appManager->expects($this->once())
            ->method('uninstall')
            ->with($app, static::callback($this->isSystemScope()), true);

        $this->logger->expects($this->once())->method('warning');
        $this->eventDispatcher->expects($this->never())->method('dispatch');

        static::assertFalse($this->createLifecycle($this->buildAppRepository([], [$app], [$app]))->install($this->entry, $context));
    }

    public function testInstallDoesNotRollBackAServiceAnotherRunInstalled(): void
    {
        $app = AppFixture::createAppEntity(name: 'MyCoolService', active: true);

        $this->fetchReturnsAppInfo();
        $this->requirementsMet(true);

        $this->sourceResolver->expects($this->once())
            ->method('filesystemForVersion')
            ->willReturn(new StaticFilesystem());

        $this->manifestFactory->expects($this->once())
            ->method('createFromXmlFile')
            ->willReturn($this->createManifest());

        $this->appManager->expects($this->once())
            ->method('install')
            ->willThrowException(AppException::alreadyInstalled('MyCoolService'));

        $this->appManager->expects($this->never())->method('uninstall');

        $this->logger->expects($this->once())->method('warning');
        $this->eventDispatcher->expects($this->never())->method('dispatch');

        static::assertFalse($this->createLifecycle($this->buildAppRepository([], [$app], [$app]))->install($this->entry, Context::createDefaultContext()));
    }

    public function testInstallLeavesAnInactiveAppAloneWhenTheInstallFailed(): void
    {
        $app = AppFixture::createAppEntity(name: 'MyCoolService', active: false);

        $this->fetchReturnsAppInfo();
        $this->requirementsMet(true);

        $this->sourceResolver->expects($this->once())
            ->method('filesystemForVersion')
            ->willReturn(new StaticFilesystem());

        $this->manifestFactory->expects($this->once())
            ->method('createFromXmlFile')
            ->willReturn($this->createManifest());

        $this->appManager->expects($this->once())
            ->method('install')
            ->willThrowException(AppException::validationFailedFromErrors([new IncompatibleAppError('MyCoolService')]));

        $this->appManager->expects($this->never())->method('uninstall');

        $this->logger->expects($this->once())->method('warning');
        $this->eventDispatcher->expects($this->never())->method('dispatch');

        static::assertFalse($this->createLifecycle($this->buildAppRepository([], [$app]))->install($this->entry, Context::createDefaultContext()));
    }

    public function testInstallLogsWhenTheFailedInstallCannotBeRolledBack(): void
    {
        $app = AppFixture::createAppEntity(name: 'MyCoolService', active: true);

        $this->fetchReturnsAppInfo();
        $this->requirementsMet(true);

        $this->sourceResolver->expects($this->once())
            ->method('filesystemForVersion')
            ->willReturn(new StaticFilesystem());

        $this->manifestFactory->expects($this->once())
            ->method('createFromXmlFile')
            ->willReturn($this->createManifest());

        $this->appManager->expects($this->once())
            ->method('install')
            ->willThrowException(AppException::validationFailedFromErrors([new IncompatibleAppError('MyCoolService')]));

        $this->appManager->expects($this->once())
            ->method('uninstall')
            ->willThrowException(AppException::cannotDeleteManaged('MyCoolService'));

        $this->logger->expects($this->exactly(2))
            ->method('warning')
            ->with(static::callback(static fn (string $message): bool => str_contains($message, 'MyCoolService')));

        $this->eventDispatcher->expects($this->never())->method('dispatch');

        static::assertFalse($this->createLifecycle($this->buildAppRepository([], [$app], [$app]))->install($this->entry, Context::createDefaultContext()));
    }

    public function testInstallReturnsFalseWhenManifestCannotBeParsed(): void
    {
        $this->fetchReturnsAppInfo();
        $this->requirementsMet(true);

        $this->sourceResolver->expects($this->once())
            ->method('filesystemForVersion')
            ->with($this->appInfo)
            ->willReturn(new StaticFilesystem());

        $exception = AppXmlParsingException::cannotParseFile('/app-root/manifest.xml', 'Invalid manifest');
        $this->manifestFactory
            ->expects($this->once())
            ->method('createFromXmlFile')
            ->with('/app-root/manifest.xml')
            ->willThrowException($exception);

        $this->appManager->expects($this->never())->method('install');

        $this->logger
            ->expects($this->once())
            ->method('warning')
            ->with(\sprintf('Cannot install service "MyCoolService" because of invalid manifest: "%s"', $exception->getMessage()));

        $this->eventDispatcher->expects($this->never())->method('dispatch');

        static::assertFalse($this->createLifecycle($this->buildAppRepository())->install($this->entry, Context::createDefaultContext()));
    }

    public function testInstallUpgradesAppToService(): void
    {
        $context = Context::createDefaultContext();
        $this->fetchReturnsAppInfo();
        $this->requirementsMet(true);
        // the re-activation during the upgrade is requirement-driven, so it must succeed even for
        // services whose state may not be changed manually (the policy may or may not be consulted)
        $this->requirementsValidator->method('permitsStateChange')->willReturn(false);

        $app = AppFixture::createAppEntity(name: 'MyCoolService');
        $update = null;
        $appRepo = StaticEntityRepository::of(AppCollection::class, [
            static function (Criteria $criteria) use ($app) {
                static::assertCount(2, $criteria->getFilters());

                $filters = $criteria->getFilters();
                static::assertInstanceOf(EqualsFilter::class, $filters[0]);
                static::assertInstanceOf(EqualsFilter::class, $filters[1]);

                static::assertSame('name', $filters[0]->getField());
                static::assertSame('MyCoolService', $filters[0]->getValue());

                static::assertSame('selfManaged', $filters[1]->getField());
                static::assertFalse($filters[1]->getValue());

                return [$app];
            },
            static function (Criteria $criteria) use ($app) { // load service for activation
                $app->setSelfManaged(true);

                return [$app];
            },
            static function (Criteria $criteria) use ($app) { // load service during update
                $app->setSelfManaged(true);

                return [$app];
            },
        ]);

        $this->sourceResolver->expects($this->once())
            ->method('filesystemForVersion')
            ->with($this->appInfo)
            ->willReturn(new StaticFilesystem());

        $this->manifestFactory
            ->expects($this->once())
            ->method('createFromXmlFile')
            ->with('/app-root/manifest.xml')
            ->willReturn($this->createManifest());

        $this->appManager->expects($this->once())->method('activate')->with($app, $context);

        $this->appManager->expects($this->once())
            ->method('update')
            ->willReturnCallback(static function (Manifest $manifest, AppUpdateParameters $parameters, AppEntity $service) use (&$update): void {
                $update = ['manifest' => $manifest, 'parameters' => $parameters, 'service' => $service];
            });

        $this->eventDispatcher
            ->expects($this->once())
            ->method('dispatch')
            ->with(static::callback(static fn ($event) => $event instanceof ServiceUpdatedEvent && $event->service === 'MyCoolService'));

        $this->logger->expects($this->once())->method('debug');

        static::assertTrue($this->createLifecycle($appRepo)->install($this->entry, $context));
        static::assertSame([[['id' => $app->getId(), 'selfManaged' => true]]], $appRepo->updates);
        static::assertIsArray($update);
        static::assertSame($app, $update['service']);
        static::assertSame('https://example.com', $update['manifest']->getPath());
        static::assertSame('6.6.0.0-a1bcd', $update['manifest']->getMetadata()->getVersion());
        static::assertTrue($update['parameters']->acceptPermissions);
    }

    public function testInstallDoesNotUpgradeAppToServiceWhenPrivilegeRequirementsAreNotMet(): void
    {
        $this->fetchReturnsAppInfo();
        $this->requirementsValidator->expects($this->exactly(2))
            ->method('isSatisfied')
            ->willReturnCallback(static fn (array $requirements, Gate $gate): bool => $gate === Gate::INSTALLATION);

        $app = AppFixture::createAppEntity(name: 'MyCoolService');
        $appRepo = $this->buildAppRepository([$app]);

        $this->expectInstallMachineryIsNotUsed();
        $this->appManager->expects($this->never())->method('activate');
        $this->appManager->expects($this->never())->method('update');
        $this->appManager->expects($this->never())->method('install');
        $this->logger->expects($this->once())
            ->method('debug')
            ->with('Not converting app "MyCoolService" into a service: its privilege requirements are not met');

        static::assertFalse($this->createLifecycle($appRepo)->install($this->entry, Context::createDefaultContext()));
        static::assertSame([], $appRepo->updates);
    }

    public function testInstallInstallsFreshServiceWithItsPrivilegesWithheldWhenPrivilegeRequirementsAreNotMet(): void
    {
        $this->fetchReturnsAppInfo();
        $this->requirementsValidator->expects($this->atLeastOnce())
            ->method('isSatisfied')
            ->willReturnMap([
                [$this->appInfo->requirements, Gate::INSTALLATION, true],
                [$this->appInfo->requirements, Gate::PRIVILEGES, false],
            ]);
        $installParameters = null;

        $this->sourceResolver->expects($this->once())
            ->method('filesystemForVersion')
            ->willReturn(new StaticFilesystem());
        $this->manifestFactory->expects($this->once())
            ->method('createFromXmlFile')
            ->willReturn($this->createManifest());
        $this->appManager->expects($this->once())
            ->method('install')
            ->willReturnCallback(static function (Manifest $manifest, AppInstallParameters $parameters) use (&$installParameters): void {
                $installParameters = $parameters;
            });
        $this->eventDispatcher->expects($this->once())
            ->method('dispatch')
            ->with(static::callback(static fn ($event) => $event instanceof ServiceInstalledEvent && $event->service === 'MyCoolService'));
        $this->logger->expects($this->once())->method('debug')->with('Installed service "MyCoolService"');

        static::assertTrue($this->createLifecycle($this->buildAppRepository())->install($this->entry, Context::createDefaultContext()));
        static::assertInstanceOf(AppInstallParameters::class, $installParameters);
        static::assertFalse($installParameters->acceptPermissions);
    }

    /**
     * @param list<Gate> $satisfiedGates
     */
    #[TestWith([[Gate::INSTALLATION, Gate::PRIVILEGES], true])]
    #[TestWith([[Gate::INSTALLATION], false])]
    #[TestWith([[Gate::PRIVILEGES], false])]
    #[TestWith([[], false])]
    public function testConvertsAppOnInstallOnlyWhenInstallationAndPrivilegeRequirementsAreMet(array $satisfiedGates, bool $converts): void
    {
        $this->fetchReturnsAppInfo();
        $this->requirementsValidator->expects($this->atLeastOnce())
            ->method('isSatisfied')
            ->willReturnCallback(static fn (array $requirements, Gate $gate): bool => \in_array($gate, $satisfiedGates, true));
        $this->expectNothingIsInstalled();

        static::assertSame($converts, $this->createLifecycle($this->buildAppRepository())->convertsAppOnInstall($this->entry));
    }

    public function testConvertsAppOnInstallIsFalseWhenAppInfoCannotBeFetched(): void
    {
        $client = static::createStub(ServiceClient::class);
        $client->method('latestAppInfo')->willThrowException(ServiceException::missingAppVersionInformation('app-version'));
        $factory = static::createStub(ServiceClientFactory::class);
        $factory->method('newFor')->willReturn($client);

        $this->requirementsValidator->expects($this->never())->method('isSatisfied');
        $this->expectNothingIsInstalled();

        static::assertFalse($this->createLifecycle($this->buildAppRepository(), $factory)->convertsAppOnInstall($this->entry));
    }

    public function testConvertsAppOnInstallAsksForTheGivenShopwareVersion(): void
    {
        $client = $this->createMock(ServiceClient::class);
        $client->expects($this->once())->method('latestAppInfo')->with('6.7.0.0')->willReturn($this->appInfo);
        $factory = static::createStub(ServiceClientFactory::class);
        $factory->method('newFor')->willReturn($client);

        $this->requirementsMet(true);
        $this->expectNothingIsInstalled();

        static::assertTrue($this->createLifecycle($this->buildAppRepository(), $factory)->convertsAppOnInstall($this->entry, '6.7.0.0'));
    }

    public function testInstallDoesNotActivateIfRegistryEntrySpecifiesNotTo(): void
    {
        $entry = new ServiceEntry('MyCoolService', 'MyCoolService', 'https://example.com', '/service/lifecycle/choose-app', false, ServiceStatus::ACTIVE);
        $this->fetchReturnsAppInfo();
        $this->requirementsMet(true);

        $this->sourceResolver->expects($this->once())
            ->method('filesystemForVersion')
            ->with($this->appInfo)
            ->willReturn(new StaticFilesystem());

        $this->manifestFactory
            ->expects($this->once())
            ->method('createFromXmlFile')
            ->with('/app-root/manifest.xml')
            ->willReturn($this->createManifest());

        $this->appManager->expects($this->once())
            ->method('install')
            ->willReturnCallback(static function (Manifest $manifest, AppInstallParameters $options): void {
                static::assertFalse($options->activate);
            });

        $this->eventDispatcher->expects($this->once())->method('dispatch');
        $this->logger->expects($this->once())->method('debug');

        static::assertTrue($this->createLifecycle($this->buildAppRepository())->install($entry, Context::createDefaultContext()));
    }

    #[TestWith([true], 'privilege requirements met')]
    #[TestWith([false], 'privilege requirements not met')]
    public function testUpdateAcceptsPermissionsOnlyWhenPrivilegeRequirementsAreMet(bool $privilegeRequirementsMet): void
    {
        $app = AppFixture::createAppEntity(name: 'MyCoolService')->assign([
            'version' => '6.0.0',
            'sourceConfig' => ['requirements' => ['shopware_account']],
        ]);
        $this->registryReturnsEntry();
        $this->fetchReturnsAppInfo();
        $this->requirementsValidator->expects($this->atLeastOnce())
            ->method('isSatisfied')
            ->willReturnMap([
                [$this->appInfo->requirements, Gate::INSTALLATION, true],
                [$this->appInfo->requirements, Gate::PRIVILEGES, $privilegeRequirementsMet],
            ]);
        $update = null;

        $this->sourceResolver->expects($this->once())
            ->method('filesystemForVersion')
            ->with($this->appInfo)
            ->willReturn(new StaticFilesystem());

        $this->manifestFactory
            ->expects($this->once())
            ->method('createFromXmlFile')
            ->with('/app-root/manifest.xml')
            ->willReturn($this->createManifest());

        $this->appManager->expects($this->once())
            ->method('update')
            ->willReturnCallback(static function (Manifest $manifest, AppUpdateParameters $parameters, AppEntity $service) use (&$update): void {
                $update = ['manifest' => $manifest, 'parameters' => $parameters, 'service' => $service];
            });

        $this->eventDispatcher
            ->expects($this->once())
            ->method('dispatch')
            ->with(static::callback(static fn ($event) => $event instanceof ServiceUpdatedEvent && $event->service === 'MyCoolService'));

        $this->logger->expects($this->once())->method('debug');

        $this->createLifecycle($this->buildAppRepository([$app]))->update('MyCoolService', Context::createDefaultContext());

        static::assertIsArray($update);
        static::assertSame($app, $update['service']);
        static::assertSame('6.6.0.0-a1bcd', $update['manifest']->getMetadata()->getVersion());
        static::assertSame($privilegeRequirementsMet, $update['parameters']->acceptPermissions);
    }

    public function testUpdateUninstallsWhenInstallationRequirementsAreNotMet(): void
    {
        $app = AppFixture::createAppEntity(name: 'MyCoolService');
        $context = Context::createDefaultContext();
        $this->registryReturnsEntry();
        $this->fetchReturnsAppInfo();
        $this->requirementsMet(false);
        $this->expectInstallMachineryIsNotUsed();

        $this->appManager->expects($this->never())->method('update');
        $this->appManager->expects($this->once())->method('uninstall')->with($app, $context);

        // update() looks the service up, then uninstall() looks it up again by name
        $appRepo = new StaticEntityRepository([new AppCollection([$app]), new AppCollection([$app])]);

        $this->createLifecycle($appRepo)->update('MyCoolService', $context);
    }

    public function testUpdateDoesNothingWhenTheServiceCannotBeFetched(): void
    {
        $this->registryClient->method('get')->willThrowException(ServiceException::notFound('name', 'MyCoolService'));

        $this->requirementsValidator->expects($this->never())->method('isSatisfied');
        $this->appManager->expects($this->never())->method('update');
        $this->appManager->expects($this->never())->method('uninstall');
        $this->expectInstallMachineryIsNotUsed();

        $this->createLifecycle($this->buildAppRepository())->update('MyCoolService', Context::createDefaultContext());
    }

    #[DataProvider('notActiveStatusProvider')]
    public function testUpdateDoesNothingForAServiceThatIsNotActive(?ServiceStatus $status): void
    {
        $this->registryClient->method('get')->willReturn(
            new ServiceEntry('MyCoolService', 'MyCoolService', 'https://example.com', '/service/lifecycle/choose-app', true, $status)
        );

        $serviceClientFactory = $this->createMock(ServiceClientFactory::class);
        $serviceClientFactory->expects($this->never())->method('newFor');
        $this->requirementsValidator->expects($this->never())->method('isSatisfied');
        $this->appManager->expects($this->never())->method('update');
        $this->appManager->expects($this->never())->method('uninstall');
        $this->expectInstallMachineryIsNotUsed();

        $this->createLifecycle($this->buildAppRepository(), $serviceClientFactory)->update('MyCoolService', Context::createDefaultContext());
    }

    public static function notActiveStatusProvider(): \Generator
    {
        yield 'retired' => [ServiceStatus::RETIRED];
        yield 'unknown' => [null];
    }

    public function testUpdateDoesNotPerformUpdateIfNoNewVersionIsAvailable(): void
    {
        $app = AppFixture::createAppEntity(name: 'MyCoolService')->assign(['version' => '6.6.0.0-a1bcd']);
        $this->registryReturnsEntry();
        $this->fetchReturnsAppInfo();

        $this->requirementsValidator->expects($this->never())->method('isSatisfied');
        $this->manifestFactory->expects($this->never())->method('createFromXmlFile');
        $this->appManager->expects($this->never())->method('update');
        $this->appManager->expects($this->never())->method('uninstall');
        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->sourceResolver->expects($this->never())->method('filesystemForVersion');
        $this->logger->expects($this->never())->method('warning');

        $this->createLifecycle($this->buildAppRepository([$app]))->update('MyCoolService', Context::createDefaultContext());
    }

    public function testUpdateLogsErrorIfAppCannotBeDownloaded(): void
    {
        $app = AppFixture::createAppEntity(name: 'MyCoolService')->assign(['version' => '6.0.0']);
        $this->registryReturnsEntry();
        $this->fetchReturnsAppInfo();
        $this->requirementsMet(true);

        $this->sourceResolver->expects($this->once())
            ->method('filesystemForVersion')
            ->with($this->appInfo)
            ->willThrowException(AppException::validationFailedFromErrors([new IncompatibleAppError('MyCoolService')]));

        $this->manifestFactory->expects($this->never())->method('createFromXmlFile');
        $this->appManager->expects($this->never())->method('update');
        $this->eventDispatcher->expects($this->never())->method('dispatch');

        $this->logger
            ->expects($this->once())
            ->method('debug')
            ->with('Cannot update service "MyCoolService" because of error: "App MyCoolService is not compatible with this Shopware version"');

        $this->createLifecycle($this->buildAppRepository([$app]))->update('MyCoolService', Context::createDefaultContext());
    }

    public function testUpdateLogsErrorIfAppCannotBeUpdated(): void
    {
        $app = AppFixture::createAppEntity(name: 'MyCoolService')->assign(['version' => '8.0.0']);
        $this->registryReturnsEntry();
        $this->fetchReturnsAppInfo();
        $this->requirementsMet(true);

        $this->sourceResolver->expects($this->once())
            ->method('filesystemForVersion')
            ->with($this->appInfo)
            ->willReturn(new StaticFilesystem());

        $this->manifestFactory
            ->expects($this->once())
            ->method('createFromXmlFile')
            ->with('/app-root/manifest.xml')
            ->willReturn($this->createManifest());

        $this->appManager->expects($this->once())
            ->method('update')
            ->willThrowException(AppException::validationFailedFromErrors([new IncompatibleAppError('MyCoolService')]));

        $this->eventDispatcher->expects($this->never())->method('dispatch');

        $this->logger
            ->expects($this->once())
            ->method('debug')
            ->with('Cannot update service "MyCoolService" because of error: "App MyCoolService is not compatible with this Shopware version"');

        $this->createLifecycle($this->buildAppRepository([$app]))->update('MyCoolService', Context::createDefaultContext());
    }

    public function testUpdateLogsErrorWhenManifestCannotBeParsed(): void
    {
        $app = AppFixture::createAppEntity(name: 'MyCoolService')->assign(['version' => '8.0.0']);
        $this->registryReturnsEntry();
        $this->fetchReturnsAppInfo();
        $this->requirementsMet(true);

        $this->sourceResolver->expects($this->once())
            ->method('filesystemForVersion')
            ->with($this->appInfo)
            ->willReturn(new StaticFilesystem());

        $exception = AppXmlParsingException::cannotParseFile('/app-root/manifest.xml', 'Invalid manifest');
        $this->manifestFactory
            ->expects($this->once())
            ->method('createFromXmlFile')
            ->with('/app-root/manifest.xml')
            ->willThrowException($exception);

        $this->appManager->expects($this->never())->method('update');

        $this->logger
            ->expects($this->once())
            ->method('warning')
            ->with(\sprintf('Cannot update service "MyCoolService" because of invalid manifest: "%s"', $exception->getMessage()));

        $this->eventDispatcher->expects($this->never())->method('dispatch');

        $this->createLifecycle($this->buildAppRepository([$app]))->update('MyCoolService', Context::createDefaultContext());
    }

    public function testReevaluateInstalledUninstallsServicesWhoseInstallationRequirementsAreNoLongerMet(): void
    {
        $app = AppFixture::createAppEntity(name: 'MyCoolService');
        $context = Context::createDefaultContext();
        $this->requirementsMet(false);
        $this->expectInstallMachineryIsNotUsed();

        $this->appManager->expects($this->once())->method('uninstall')->with($app, $context);

        // findAll() walks the installed services, then uninstall() looks the service up again by name
        $appRepo = StaticEntityRepository::of(AppCollection::class, [new AppCollection([$app]), new AppCollection([$app])]);

        $this->createLifecycle($appRepo)->reevaluateInstalled($context);
    }

    public function testReevaluateInstalledLeavesServicesWhoseInstallationRequirementsAreStillMet(): void
    {
        $app = AppFixture::createAppEntity(name: 'MyCoolService');
        $this->requirementsMet(true);
        $this->expectInstallMachineryIsNotUsed();

        $this->appManager->expects($this->never())->method('uninstall');
        $this->appManager->expects($this->never())->method('activate');
        $this->requirementsValidator->expects($this->never())->method('permitsStateChange');

        $this->createLifecycle($this->buildAppRepository([$app]))->reevaluateInstalled(Context::createDefaultContext());
    }

    #[DataProvider('inactiveServiceProvider')]
    public function testReevaluateInstalledActivatesInactiveServicesOnlyWhenTheirStateMayNotBeChanged(bool $permitted): void
    {
        $app = AppFixture::createAppEntity(name: 'MyCoolService', active: false);
        $context = new Context(new AdminApiSource(Uuid::randomHex()));
        $this->requirementsMet(met: true);
        $this->stateChangePermitted(allowed: $permitted);
        $this->expectInstallMachineryIsNotUsed();

        $this->appManager->expects($this->never())->method('uninstall');
        $this->appManager->expects($permitted ? $this->never() : $this->once())
            ->method('activate')
            ->with($app, static::callback($this->isSystemScope()));

        $this->createLifecycle($this->buildAppRepository([$app]))->reevaluateInstalled($context);
    }

    public static function inactiveServiceProvider(): \Generator
    {
        yield 'always-on service is activated' => [false];
        yield 'deactivated service stays inactive' => [true];
    }

    #[DataProvider('privilegeDriftProvider')]
    public function testReevaluateInstalledRepairsPrivilegeDrift(bool $satisfied, bool $granted): void
    {
        $app = AppFixture::createAppEntity(name: 'MyCoolService');
        $role = new AclRoleEntity();
        $role->setPrivileges($granted ? ['product:read'] : []);
        $app->setAclRole($role);
        $app->setRequestedPrivileges($granted ? [] : ['product:read']);
        $this->requirementsValidator->expects($this->atLeastOnce())->method('isSatisfied')
            ->willReturnCallback(static fn (array $names, Gate $gate): bool => $gate === Gate::INSTALLATION || $satisfied);
        $privileges = $this->createMock(Privileges::class);
        $privileges->expects($satisfied && !$granted ? $this->once() : $this->never())
            ->method('acceptAllForApps')->with([$app->getId()]);
        $privileges->expects(!$satisfied && $granted ? $this->once() : $this->never())
            ->method('revokeAllForApps')->with([$app->getId()]);
        $this->privileges = $privileges;

        $this->appManager->expects($this->never())->method('activate');
        $this->appManager->expects($this->never())->method('uninstall');
        $this->expectInstallMachineryIsNotUsed();

        $this->createLifecycle($this->buildAppRepository([$app]))->reevaluateInstalled(Context::createDefaultContext());
    }

    public static function privilegeDriftProvider(): \Generator
    {
        yield 'missed grant is repaired' => [true, false];
        yield 'missed revocation is repaired' => [false, true];
        yield 'granted privileges already match' => [true, true];
        yield 'revoked privileges already match' => [false, false];
    }

    public function testReevaluateInstalledContinuesAfterPrivilegesFail(): void
    {
        $broken = AppFixture::createAppEntity(name: 'BrokenService');
        $valid = AppFixture::createAppEntity(name: 'ValidService');
        $broken->setRequestedPrivileges(['product:read']);
        $valid->setRequestedPrivileges(['product:read']);
        $this->requirementsMet(true);
        $this->appManager->expects($this->never())->method('activate');
        $this->manifestFactory->expects($this->never())->method('createFromXmlFile');
        $this->sourceResolver->expects($this->never())->method('filesystemForVersion');
        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $exception = AppException::notFoundByField($broken->getId(), 'id');
        $privileges = $this->createMock(Privileges::class);
        $privileges->expects($this->exactly(2))->method('acceptAllForApps')
            ->willReturnCallback(static function (array $ids) use ($broken, $valid, $exception): void {
                if ($ids === [$broken->getId()]) {
                    throw $exception;
                }

                static::assertSame([$valid->getId()], $ids);
            });
        $this->privileges = $privileges;
        $this->logger->expects($this->once())->method('warning')
            ->with('Cannot reconcile service state', ['service' => 'BrokenService', 'exception' => $exception]);

        $this->createLifecycle($this->buildAppRepository([$broken, $valid]))->reevaluateInstalled(Context::createDefaultContext());
    }

    public function testActivate(): void
    {
        $context = Context::createDefaultContext();
        $app = AppFixture::createAppEntity(name: 'MyCoolService');
        $this->stateChangePermitted(true);
        $this->expectInstallMachineryIsNotUsed();

        $this->appManager->expects($this->once())->method('activate')->with($app, $context);

        $this->createLifecycle($this->buildAppRepository([$app]))->activate('MyCoolService', $context);
    }

    public function testActivateRunsAppWriteInSystemScope(): void
    {
        // A service is a self-managed app; the app write must be elevated to the system scope even
        // when the caller's context is not, otherwise the service write protection rejects it.
        $context = new Context(new AdminApiSource(Uuid::randomHex()));
        $app = AppFixture::createAppEntity(name: 'MyCoolService');
        $this->stateChangePermitted(true);
        $this->expectInstallMachineryIsNotUsed();

        $this->appManager->expects($this->once())
            ->method('activate')
            ->with($app, static::callback($this->isSystemScope()));

        $this->createLifecycle($this->buildAppRepository([$app]))->activate('MyCoolService', $context);
    }

    public function testActivateThrowsExceptionWhenServiceDoesNotExist(): void
    {
        static::expectExceptionObject(ServiceException::notFound('name', 'MyCoolService'));

        $this->appManager->expects($this->never())->method('activate');
        $this->requirementsValidator->expects($this->never())->method('permitsStateChange');
        $this->expectInstallMachineryIsNotUsed();

        $this->createLifecycle($this->buildAppRepository())->activate('MyCoolService', Context::createDefaultContext());
    }

    public function testActivateThrowsExceptionWhenStateChangeIsNotPermitted(): void
    {
        static::expectExceptionObject(ServiceException::stateChangeNotPermitted('MyCoolService'));

        $app = AppFixture::createAppEntity(name: 'MyCoolService');
        $this->stateChangePermitted(false);
        $this->expectInstallMachineryIsNotUsed();

        $this->appManager->expects($this->never())->method('activate');

        $this->createLifecycle($this->buildAppRepository([$app]))->activate('MyCoolService', Context::createDefaultContext());
    }

    public function testDeactivate(): void
    {
        $context = Context::createDefaultContext();
        $app = AppFixture::createAppEntity(name: 'MyCoolService');
        $this->stateChangePermitted(true);
        $this->expectInstallMachineryIsNotUsed();

        $this->appManager->expects($this->once())->method('deactivate')->with($app, $context);

        $this->createLifecycle($this->buildAppRepository([$app]))->deactivate('MyCoolService', $context);
    }

    public function testDeactivateRunsAppWriteInSystemScope(): void
    {
        $context = new Context(new AdminApiSource(Uuid::randomHex()));
        $app = AppFixture::createAppEntity(name: 'MyCoolService');
        $this->stateChangePermitted(true);
        $this->expectInstallMachineryIsNotUsed();

        $this->appManager->expects($this->once())
            ->method('deactivate')
            ->with($app, static::callback($this->isSystemScope()));

        $this->createLifecycle($this->buildAppRepository([$app]))->deactivate('MyCoolService', $context);
    }

    public function testDeactivateThrowsExceptionWhenServiceDoesNotExist(): void
    {
        static::expectExceptionObject(ServiceException::notFound('name', 'MyCoolService'));

        $this->appManager->expects($this->never())->method('deactivate');
        $this->requirementsValidator->expects($this->never())->method('permitsStateChange');
        $this->expectInstallMachineryIsNotUsed();

        $this->createLifecycle($this->buildAppRepository())->deactivate('MyCoolService', Context::createDefaultContext());
    }

    public function testDeactivateThrowsExceptionWhenStateChangeIsNotPermitted(): void
    {
        static::expectExceptionObject(ServiceException::stateChangeNotPermitted('MyCoolService'));

        $app = AppFixture::createAppEntity(name: 'MyCoolService');
        $this->stateChangePermitted(false);
        $this->expectInstallMachineryIsNotUsed();

        $this->appManager->expects($this->never())->method('deactivate');

        $this->createLifecycle($this->buildAppRepository([$app]))->deactivate('MyCoolService', Context::createDefaultContext());
    }

    public function testUninstall(): void
    {
        $context = Context::createDefaultContext();
        $app = AppFixture::createAppEntity(name: 'MyCoolService');
        $this->requirementsValidator->expects($this->never())->method('permitsStateChange');
        $this->expectInstallMachineryIsNotUsed();

        $this->appManager->expects($this->once())
            ->method('uninstall')
            ->with($app, $context, true);

        $this->createLifecycle($this->buildAppRepository([$app]))->uninstall('MyCoolService', $context);
    }

    public function testUninstallRunsAppWriteInSystemScope(): void
    {
        $context = new Context(new AdminApiSource(Uuid::randomHex()));
        $app = AppFixture::createAppEntity(name: 'MyCoolService');
        $this->requirementsValidator->expects($this->never())->method('permitsStateChange');
        $this->expectInstallMachineryIsNotUsed();

        $this->appManager->expects($this->once())
            ->method('uninstall')
            ->with($app, static::callback($this->isSystemScope()), true);

        $this->createLifecycle($this->buildAppRepository([$app]))->uninstall('MyCoolService', $context);
    }

    public function testUninstallThrowsExceptionWhenServiceDoesNotExist(): void
    {
        static::expectExceptionObject(ServiceException::notFound('name', 'MyCoolService'));

        $this->appManager->expects($this->never())->method('uninstall');
        $this->requirementsValidator->expects($this->never())->method('permitsStateChange');
        $this->expectInstallMachineryIsNotUsed();

        $this->createLifecycle($this->buildAppRepository())->uninstall('MyCoolService', Context::createDefaultContext());
    }

    private function fetchReturnsAppInfo(): void
    {
        $this->serviceClient->method('latestAppInfo')->willReturn($this->appInfo);
        $this->serviceClientFactory->method('newFor')->willReturn($this->serviceClient);
    }

    private function registryReturnsEntry(): void
    {
        $this->registryClient->method('get')->willReturn($this->entry);
    }

    private function requirementsMet(bool $met): void
    {
        $this->requirementsValidator->expects($this->atLeastOnce())->method('isSatisfied')->willReturn($met);
    }

    private function stateChangePermitted(bool $allowed): void
    {
        $this->requirementsValidator->expects($this->atLeastOnce())->method('permitsStateChange')->willReturn($allowed);
    }

    /**
     * The scenario must bail out (or operate on state only) before any manifest is fetched,
     * parsed, logged about, or announced via an event.
     */
    private function expectNothingIsInstalled(): void
    {
        $this->expectInstallMachineryIsNotUsed();
        $this->appManager->expects($this->never())->method('install');
    }

    private function expectInstallMachineryIsNotUsed(): void
    {
        $this->logger->expects($this->never())->method('warning');
        $this->manifestFactory->expects($this->never())->method('createFromXmlFile');
        $this->sourceResolver->expects($this->never())->method('filesystemForVersion');
        $this->eventDispatcher->expects($this->never())->method('dispatch');
    }

    private function isSystemScope(): \Closure
    {
        return static fn (Context $context): bool => $context->getScope() === Context::SYSTEM_SCOPE;
    }

    /**
     * @param list<AppEntity> ...$searches one result set per search the code under test performs
     *
     * @return StaticEntityRepository<AppCollection>
     */
    private function buildAppRepository(array ...$searches): StaticEntityRepository
    {
        if ($searches === []) {
            $searches = [[]];
        }

        return new StaticEntityRepository(array_map(
            static fn (array $apps) => new AppCollection($apps),
            $searches
        ));
    }

    /**
     * @param StaticEntityRepository<AppCollection> $appRepository
     */
    private function createLifecycle(StaticEntityRepository $appRepository, ?ServiceClientFactory $serviceClientFactory = null): ServiceLifecycle
    {
        return new ServiceLifecycle(
            $this->appManager,
            $appRepository,
            new ServiceStorage($appRepository),
            $this->logger,
            $this->manifestFactory,
            $this->sourceResolver,
            $this->eventDispatcher,
            $this->requirementsValidator,
            $this->registryClient,
            $serviceClientFactory ?? $this->serviceClientFactory,
            $this->privileges,
        );
    }

    private function createManifest(): Manifest
    {
        return Manifest::createFromXml(<<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<manifest xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="https://raw.githubusercontent.com/shopware/platform/trunk/src/Core/Framework/App/Manifest/Schema/manifest-3.0.xsd">
    <meta>
        <name>MyCoolService</name>
        <label>My Cool Service</label>
        <description>My Cool Service</description>
        <author>Shopware</author>
        <copyright>(c) by Your Company Ltd.</copyright>
        <license>proprietary</license>
        <version>6.6.6.0</version>
    </meta>
</manifest>
XML);
    }
}
