<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Update\Subscriber;

use Shopware\Core\Framework\Event\SystemInstallCompletedEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Event\PluginPostUpdateEvent;
use Shopware\Core\Framework\Update\Event\UpdatePostFinishEvent;
use Shopware\Core\Framework\Update\Services\VersionHistory;
use Shopware\Core\Framework\Update\Services\VersionHistoryEntryType;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 */
#[Package('framework')]
final readonly class VersionHistorySubscriber implements EventSubscriberInterface
{
    public function __construct(
        private VersionHistory $versionHistory,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            SystemInstallCompletedEvent::class => 'onInstallCompleted',
            UpdatePostFinishEvent::class => 'onUpdateFinished',
            PluginPostUpdateEvent::class => 'onPluginUpdated',
        ];
    }

    public function onInstallCompleted(): void
    {
        $this->versionHistory->recordShopwareVersion(VersionHistoryEntryType::INSTALL);
    }

    public function onUpdateFinished(): void
    {
        $this->versionHistory->recordShopwareVersion(VersionHistoryEntryType::UPDATE);
    }

    public function onPluginUpdated(PluginPostUpdateEvent $event): void
    {
        $updateContext = $event->getContext();

        $this->versionHistory->recordPluginUpdate(
            $event->getPlugin()->getName(),
            $updateContext->getCurrentPluginVersion(),
            $updateContext->getUpdatePluginVersion(),
        );
    }
}
