<?php declare(strict_types=1);

namespace Shopware\Core\Service;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Exception\AppAlreadyInstalledException;
use Shopware\Core\Framework\App\Exception\AppXmlParsingException;
use Shopware\Core\Framework\App\Lifecycle\AppManager;
use Shopware\Core\Framework\App\Lifecycle\Parameters\AppInstallParameters;
use Shopware\Core\Framework\App\Lifecycle\Parameters\AppUpdateParameters;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\App\Manifest\ManifestFactory;
use Shopware\Core\Framework\App\Privileges\Privileges;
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

        if ($this->isUpToDate($service, $appInfo)) {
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
        if ($this->isUpToDate($service, $appInfo)) {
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
                new AppUpdateParameters(activateOnInstall: $entry->activateOnInstall),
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

    /**
     * The version is saved before the app registers, so it also matches after a registration that failed.
     */
    private function isUpToDate(ServiceDto $service, AppInfo $appInfo): bool
    {
        return $service->version === $appInfo->revision
            && !$this->appManager->hasUnfinishedInstallation($service->app);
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
        $this->appRepository->update(
            [
                [
                    'id' => $appId,
                    'selfManaged' => true,
                ],
            ],
            $context
        );

        // it was possibly disabled during the update process; this is a requirement-driven
        // activation, so it must not be subject to the manual state change policy
        $service = $this->serviceStorage->findByName($entry->name, $context);

        if (!$service) {
            throw ServiceException::notFound('name', $entry->name);
        }

        $this->appManager->activate($service->app, $context);

        $service = $this->serviceStorage->findByName($entry->name, $context);

        if (!$service) {
            throw ServiceException::notFound('name', $entry->name);
        }

        $result = $this->performUpdate($entry, $appInfo, $service, $context);

        if ($result) {
            return true;
        }

        // reset it back to a normal app
        $this->appRepository->update(
            [
                [
                    'id' => $appId,
                    'selfManaged' => false,
                ],
            ],
            $context
        );

        return false;
    }
}
