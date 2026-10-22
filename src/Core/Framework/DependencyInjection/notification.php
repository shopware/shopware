<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DependencyInjection;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\Notification\Api\NotificationController;
use Shopware\Core\Framework\Notification\NotificationBulkEntityExtension;
use Shopware\Core\Framework\Notification\NotificationDefinition;
use Shopware\Core\Framework\Notification\NotificationService;
use Shopware\Core\Framework\Notification\ScheduledTask\CleanupNotificationTask;
use Shopware\Core\Framework\Notification\ScheduledTask\CleanupNotificationTaskHandler;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();

    $services->set(NotificationBulkEntityExtension::class)
        ->tag('shopware.bulk.entity.extension');

    $services->set(NotificationService::class)
        ->public()
        ->args([
            service('notification.repository'),
        ]);

    $services->set(NotificationController::class)
        ->public()
        ->args([
            service('shopware.rate_limiter'),
            service(NotificationService::class),
        ])
        ->call('setContainer', [service('service_container')]);

    $services->set(NotificationDefinition::class)
        ->tag('shopware.entity.definition');

    $services->set(CleanupNotificationTask::class)
        ->tag('shopware.scheduled.task');

    $services->set(CleanupNotificationTaskHandler::class)
        ->args([
            service('scheduled_task.repository'),
            service('logger'),
            service(SystemConfigService::class),
            service(Connection::class),
            service(ClockInterface::class),
        ])
        ->tag('messenger.message_handler');
};
