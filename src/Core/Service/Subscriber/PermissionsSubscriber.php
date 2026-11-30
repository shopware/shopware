<?php declare(strict_types=1);

namespace Shopware\Core\Service\Subscriber;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Service\AllServiceInstaller;
use Shopware\Core\Service\Event\PermissionsGrantedEvent;
use Shopware\Core\Service\Event\PermissionsRevokedEvent;
use Shopware\Core\Service\ServiceLifecycle;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 */
#[Package('framework')]
readonly class PermissionsSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private ServiceLifecycle $serviceLifecycle,
        private AllServiceInstaller $serviceInstaller,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            PermissionsGrantedEvent::class => 'onGranted',
            PermissionsRevokedEvent::class => 'reevaluateServices',
        ];
    }

    /**
     * Apps with a service counterpart are only converted once the service's privilege requirements are met,
     * so a grant schedules an install run instead of leaving the conversion to the next daily one.
     */
    public function onGranted(PermissionsGrantedEvent $event): void
    {
        $this->reevaluateServices($event);
        $this->serviceInstaller->scheduleInstall();
    }

    public function reevaluateServices(PermissionsGrantedEvent|PermissionsRevokedEvent $event): void
    {
        $this->serviceLifecycle->reevaluateInstalled($event->getContext());
    }
}
