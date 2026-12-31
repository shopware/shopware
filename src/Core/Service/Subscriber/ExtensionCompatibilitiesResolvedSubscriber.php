<?php declare(strict_types=1);

namespace Shopware\Core\Service\Subscriber;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Update\Event\ExtensionCompatibilitiesResolvedEvent;
use Shopware\Core\Framework\Update\Services\ExtensionCompatibility;
use Shopware\Core\Service\LifecycleManager;
use Shopware\Core\Service\ServiceLifecycle;
use Shopware\Core\Service\ServiceRegistry\Client;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 */
#[Package('framework')]
class ExtensionCompatibilitiesResolvedSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Client $serviceRegistryClient,
        private readonly ServiceLifecycle $serviceLifecycle,
        private readonly LifecycleManager $lifecycleManager,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ExtensionCompatibilitiesResolvedEvent::class => 'markAppsWithServiceAsCompatible',
        ];
    }

    public function markAppsWithServiceAsCompatible(ExtensionCompatibilitiesResolvedEvent $event): void
    {
        if (!$this->lifecycleManager->enabled()) {
            return;
        }

        $services = [];
        foreach ($this->serviceRegistryClient->getActive() as $entry) {
            $services[$entry->name] = $entry;
        }

        $compatibilities = [];
        foreach ($event->compatibilities as $compatibility) {
            $service = $services[$compatibility['name']] ?? null;

            // The update wizard deactivates the app by default. The conversion into the service does not activate it again.
            if ($service !== null && $this->serviceLifecycle->convertsAppOnInstall($service, $event->update->version)) {
                $compatibility['statusName'] = ExtensionCompatibility::PLUGIN_COMPATIBILITY_UPDATABLE_FUTURE;
                $compatibility['statusMessage'] = 'With new Shopware version';
                $compatibility['statusColor'] = 'yellow';
                $compatibility['statusVariant'] = null;
            }

            $compatibilities[] = $compatibility;
        }

        $event->compatibilities = $compatibilities;
    }
}
