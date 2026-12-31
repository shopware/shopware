<?php declare(strict_types=1);

namespace Shopware\Core\Service;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Event\AppActivatedEvent;
use Shopware\Core\Framework\App\Exception\AppAlreadyInstalledException;
use Shopware\Core\Framework\App\Exception\AppXmlParsingException;
use Shopware\Core\Framework\App\Lifecycle\AppManager;
use Shopware\Core\Framework\App\Lifecycle\AppSecretRotationService;
use Shopware\Core\Framework\App\Lifecycle\Parameters\AppInstallParameters;
use Shopware\Core\Framework\App\Lifecycle\Parameters\AppUpdateParameters;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\App\Manifest\ManifestFactory;
use Shopware\Core\Framework\App\Privileges\Privileges;
use Shopware\Core\Framework\App\Source\SourceResolver;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Service\DTO\Service as ServiceDto;
use Shopware\Core\Service\Event\ServiceInstalledEvent;
use Shopware\Core\Service\Event\ServiceUpdatedEvent;
use Shopware\Core\Service\Requirement\Gate;
use Shopware\Core\Service\Requirement\RequirementsValidator;
use Shopware\Core\Service\ServiceRegistry\Client;
use Shopware\Core\Service\ServiceRegistry\ServiceEntry;
use Shopware\Core\Service\ServiceRegistry\ServiceStatus;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Installs, updates and uninstalls self-managed service apps.
 *
 * A service is a self-managed app whose app row may only be mutated internally; the
 * {@see \Shopware\Core\Service\Subscriber\ServiceWriteProtectionSubscriber} rejects any such write
 * outside the system scope. The state-changing operations therefore elevate to the system scope
 * themselves, so every caller (controllers, subscribers, handlers) is safe regardless of its context.
 *
 * @internal
 */
#[Package('framework')]
class ServiceLifecycle
{
    /**
     * @param EntityRepository<AppCollection> $appRepository
     */
    public function __construct(
        private readonly AppManager $appManager,
        private readonly EntityRepository $appRepository,
        private readonly ServiceStorage $serviceStorage,
        private readonly LoggerInterface $logger,
        private readonly ManifestFactory $manifestFactory,
        private readonly ServiceSourceResolver $sourceResolver,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly RequirementsValidator $requirementsValidator,
        private readonly Client $serviceRegistryClient,
        private readonly ServiceClientFactory $serviceClientFactory,
        private readonly Privileges $privileges,
        private readonly LockFactory $lockFactory,
        private readonly SourceResolver $appSourceResolver,
        private readonly AppSecretRotationService $appSecretRotationService,
    ) {
    }

    /**
     * A service was discovered in the registry and is not yet installed: install it if its
     * installation-gating requirements are met. Returns true if it ended up installed.
     */
    public function install(ServiceEntry $entry, Context $context): bool
    {
        try {
            $appInfo = $this->serviceClientFactory->newFor($entry)->latestAppInfo();
        } catch (ServiceException $e) {
            // noop - errors will be recorded in the service

            return false;
        }

        if (!$this->requirementsValidator->isSatisfied($appInfo->requirements, Gate::INSTALLATION)) {
            return false;
        }

        return $this->performInstall($entry, $appInfo, $context);
    }

    /**
     * Whether {@see install()} would convert an installed app of the same name into this service.
     */
    public function convertsAppOnInstall(ServiceEntry $entry, ?string $shopwareVersion = null): bool
    {
        try {
            $appInfo = $this->serviceClientFactory->newFor($entry)->latestAppInfo($shopwareVersion);
        } catch (ServiceException) {
            return false;
        }

        return $this->requirementsValidator->isSatisfied($appInfo->requirements, Gate::INSTALLATION)
            && $this->privilegeRequirementsMet($appInfo);
    }

    /**
     * A new version of an installed service was published: update it in place if the new version's
     * installation-gating requirements are met, otherwise uninstall it (the new version may no longer
     * be allowed to exist here).
     */
    public function update(string $name, Context $context): void
    {
        try {
            $entry = $this->serviceRegistryClient->get($name);
            // only an active service is updated; a retired one is uninstalled by the reconcile instead
            if ($entry->status !== ServiceStatus::ACTIVE) {
                return;
            }

            $appInfo = $this->serviceClientFactory->newFor($entry)->latestAppInfo();
        } catch (ServiceException $e) {
            // registry unavailable or no longer lists the service; nothing to do, the service retries later
            return;
        }

        $service = $this->serviceStorage->findByName($entry->name, $context);

        if (!$service) {
            throw ServiceException::notFound('name', $entry->name);
        }

        if ($service->version === $appInfo->revision) {
            return;
        }

        if (!$this->requirementsValidator->isSatisfied($appInfo->requirements, Gate::INSTALLATION)) {
            $this->uninstall($entry->name, $context);

            return;
        }

        $this->performUpdate($entry, $appInfo, $service, $context);
    }

    /**
     * Repair installed state independently of registry availability or revision changes.
     */
    public function reevaluateInstalled(Context $context): void
    {
        foreach ($this->serviceStorage->findAll($context) as $service) {
            try {
                $this->reevaluate($service, $context);
            } catch (\Throwable $exception) {
                $this->logger->warning('Cannot reconcile service state', [
                    'service' => $service->name,
                    'exception' => $exception,
                ]);
            }
        }
    }

    public function activate(string $serviceName, Context $context): void
    {
        $service = $this->serviceStorage->findByName($serviceName, $context);

        if (!$service) {
            throw ServiceException::notFound('name', $serviceName);
        }

        if (!$this->requirementsValidator->permitsStateChange($service->requirements)) {
            throw ServiceException::stateChangeNotPermitted($serviceName);
        }

        $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($service): void {
            $this->appManager->activate($service->app, $context);
        });
    }

    public function deactivate(string $serviceName, Context $context): void
    {
        $service = $this->serviceStorage->findByName($serviceName, $context);

        if (!$service) {
            throw ServiceException::notFound('name', $serviceName);
        }

        if (!$this->requirementsValidator->permitsStateChange($service->requirements)) {
            throw ServiceException::stateChangeNotPermitted($serviceName);
        }

        $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($service): void {
            $this->appManager->deactivate($service->app, $context);
        });
    }

    public function uninstall(string $serviceName, Context $context): void
    {
        $service = $this->serviceStorage->findByName($serviceName, $context);

        if (!$service) {
            throw ServiceException::notFound('name', $serviceName);
        }

        $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($service): void {
            $this->appManager->uninstall($service->app, $context, true);
        });
    }

    /**
     * If a non-service app exists with the same name as the service, return its ID.
     */
    public function getAppIdForAppWithSameNameAsService(ServiceEntry $serviceEntry, Context $context): ?string
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('name', $serviceEntry->name));
        $criteria->addFilter(new EqualsFilter('selfManaged', false));
        $criteria->setLimit(1);

        return $this->appRepository->searchIds($criteria, $context)->firstId();
    }

    private function reevaluate(ServiceDto $service, Context $context): void
    {
        if (!$this->requirementsValidator->isSatisfied($service->requirements, Gate::INSTALLATION)) {
            $this->uninstall($service->name, $context);

            return;
        }

        if ($this->requirementsValidator->isSatisfied($service->requirements, Gate::PRIVILEGES)) {
            if ($service->requestedPrivileges !== []) {
                $this->privileges->acceptAllForApps([$service->id], $context);
            }
        } elseif ($service->privileges !== []) {
            $this->privileges->revokeAllForApps([$service->id], $context);
        }

        if (!$service->active && !$this->requirementsValidator->permitsStateChange($service->requirements)) {
            $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($service): void {
                $this->appManager->activate($service->app, $context);
            });
        }
    }

    private function performInstall(ServiceEntry $entry, AppInfo $appInfo, Context $context): bool
    {
        $appId = $this->getAppIdForAppWithSameNameAsService($entry, $context);

        if ($appId) {
            // Converting without the privilege requirements met revokes all privileges and breaks a working app;
            // keep the app until a later install run finds them met.
            if (!$this->privilegeRequirementsMet($appInfo)) {
                $this->logger->debug(\sprintf('Not converting app "%s" into a service: its privilege requirements are not met', $entry->name));

                return false;
            }

            return $this->upgradeAppToService($appId, $entry, $appInfo, $context);
        }

        try {
            $fs = $this->sourceResolver->filesystemForVersion($appInfo);
        } catch (AppException $e) {
            $this->logger->debug(\sprintf('Cannot install service "%s" because of error: "%s"', $entry->name, $e->getMessage()));

            return false;
        }

        try {
            $manifest = $this->createManifest($fs->path('manifest.xml'), $entry->host, $appInfo);
        } catch (AppXmlParsingException $e) {
            $this->logger->warning(\sprintf('Cannot install service "%s" because of invalid manifest: "%s"', $entry->name, $e->getMessage()));

            return false;
        }

        try {
            $this->appManager->install(
                $manifest,
                new AppInstallParameters(activate: $entry->activateOnInstall),
                Context::createDefaultContext()
            );

            $this->logger->debug(\sprintf('Installed service "%s"', $entry->name));

            $this->eventDispatcher->dispatch(new ServiceInstalledEvent($entry->name, $context));

            return true;
        } catch (AppAlreadyInstalledException $e) {
            $this->logger->warning(\sprintf('Cannot install service "%s" because of error: "%s"', $entry->name, $e->getMessage()));

            return false;
        } catch (\Exception $e) {
            $this->logger->warning(\sprintf('Cannot install service "%s" because of error: "%s"', $entry->name, $e->getMessage()));

            $this->rollBackFailedInstall($entry->name, $context);

            return false;
        }
    }

    private function rollBackFailedInstall(string $serviceName, Context $context): void
    {
        try {
            $service = $this->serviceStorage->findByName($serviceName, $context);

            if (!$service || !$service->app->isActive()) {
                return;
            }

            $this->uninstall($serviceName, $context);
        } catch (\Exception $e) {
            $this->logger->warning(\sprintf(
                'Cannot roll back the failed installation of service "%s" because of error: "%s"',
                $serviceName,
                $e->getMessage()
            ));
        }
    }

    private function performUpdate(ServiceEntry $entry, AppInfo $appInfo, ServiceDto $service, Context $context): bool
    {
        if ($service->version === $appInfo->revision) {
            return true;
        }

        try {
            $fs = $this->sourceResolver->filesystemForVersion($appInfo);
        } catch (AppException $e) {
            $this->logger->debug(\sprintf('Cannot update service "%s" because of error: "%s"', $entry->name, $e->getMessage()));

            return false;
        }

        try {
            $manifest = $this->createManifest($fs->path('manifest.xml'), $entry->host, $appInfo);
        } catch (AppXmlParsingException $e) {
            $this->logger->warning(\sprintf('Cannot update service "%s" because of invalid manifest: "%s"', $entry->name, $e->getMessage()));

            return false;
        }

        try {
            $this->appManager->update(
                $manifest,
                new AppUpdateParameters(),
                $service->app,
                $context
            );
            $this->logger->debug(\sprintf('Updated service "%s"', $entry->name));

            $this->eventDispatcher->dispatch(new ServiceUpdatedEvent($entry->name, $context));

            return true;
        } catch (\Exception $e) {
            $this->logger->debug(\sprintf('Cannot update service "%s" because of error: "%s"', $entry->name, $e->getMessage()));

            return false;
        }
    }

    private function createManifest(string $manifestPath, string $host, AppInfo $appInfo): Manifest
    {
        $manifest = $this->manifestFactory->createFromXmlFile($manifestPath);
        $manifest->setPath($host);
        $manifest->setSourceConfig($appInfo->toArray());
        $manifest->getMetadata()->setVersion($appInfo->revision);
        $manifest->getMetadata()->setSelfManaged(true);

        return $manifest;
    }

    private function privilegeRequirementsMet(AppInfo $appInfo): bool
    {
        return $this->requirementsValidator->isSatisfied($appInfo->requirements, Gate::PRIVILEGES);
    }

    private function upgradeAppToService(string $appId, ServiceEntry $entry, AppInfo $appInfo, Context $context): bool
    {
        // two runs would rotate against each other and leave the app server with a key that is cleaned up a day later
        $lock = $this->lockFactory->createLock('convert-app-' . $appId, 120);
        if (!$lock->acquire()) {
            return false;
        }

        $app = $this->appRepository->search(new Criteria([$appId]), $context)->getEntities()->first();
        if (!$app || $app->isSelfManaged()) {
            return false;
        }

        if (!$this->registerAsService($app, $entry, $appInfo, $context)) {
            return false;
        }

        $this->appRepository->update(
            [
                [
                    'id' => $appId,
                    'selfManaged' => true,
                ],
            ],
            $context
        );

        $service = $this->serviceStorage->findByName($entry->name, $context);

        if (!$service) {
            throw ServiceException::notFound('name', $entry->name);
        }

        $result = $this->performUpdate($entry, $appInfo, $service, $context);

        if ($result) {
            $converted = $this->serviceStorage->findByName($entry->name, $context);
            // registering left the shop inactive at the service; the app itself did not change state, so no script hook
            if ($converted?->active) {
                $this->eventDispatcher->dispatch(new AppActivatedEvent($converted->app, $context));
            }

            return true;
        }

        // reset it back to a normal app; with the service's version, the next run would skip the update
        $this->appRepository->update(
            [
                [
                    'id' => $appId,
                    'selfManaged' => false,
                    'version' => $app->getVersion(),
                ],
            ],
            $context
        );

        return false;
    }

    /**
     * Registers the app as the service before anything else about it changes, so a refused handshake leaves the
     * working app as it was. When the answer to the confirmation is lost, the service may already use the new secret
     * while the shop still signs with the old one, until the next install run retries with both.
     */
    private function registerAsService(AppEntity $app, ServiceEntry $entry, AppInfo $appInfo, Context $context): bool
    {
        try {
            $this->appSourceResolver->reset();
            $fs = $this->sourceResolver->filesystemForVersion($appInfo);

            // the resolver caches by name and version: under the installed version, the refresh finds the service's manifest
            $manifest = $this->createManifest($fs->path('manifest.xml'), $entry->host, $appInfo);
            $manifest->getMetadata()->setVersion($app->getVersion());
            $this->appSourceResolver->filesystemForManifest($manifest);

            if ($app->getAppSecret()) {
                $this->appManager->refreshRegistration($app, $context);
            } elseif ($manifest->getSetup()) {
                // the update would register it too, but deletes the app when refused; only a recovery accepts a missing secret
                $this->appSecretRotationService->rotateNow($app->getId(), $context, AppSecretRotationService::TRIGGER_RECOVERY);
            }

            return true;
        } catch (\Exception $e) {
            $this->logger->warning(\sprintf('Cannot register app "%s" as a service because of error: "%s"', $entry->name, $e->getMessage()));

            return false;
        } finally {
            $this->appSourceResolver->reset();
        }
    }
}
