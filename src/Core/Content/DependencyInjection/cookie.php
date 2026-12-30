<?php declare(strict_types=1);

namespace Shopware\Core\Content\DependencyInjection;

use Shopware\Core\Content\Cookie\SalesChannel\CookieRoute;
use Shopware\Core\Content\Cookie\Service\CookieDefinitionMerger;
use Shopware\Core\Content\Cookie\Service\CookieProvider;
use Shopware\Core\Content\Cookie\Xml\XmlCookieCollectListener;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Script\Execution\ScriptExecutor;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Framework\Cookie\CookieProviderInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();

    $services->set(CookieProvider::class)
        ->args([
            service(EventDispatcherInterface::class),
            service('translator'),
            service(ScriptExecutor::class),
            service(SystemConfigService::class),
            param('session.storage.options'),
            service(CookieProviderInterface::class)->nullOnInvalid(),
        ]);

    $services->set(CookieDefinitionMerger::class)
        ->args([
            service(SystemConfigService::class),
        ]);

    $services->set(XmlCookieCollectListener::class)
        ->args([
            service(CookieDefinitionMerger::class),
        ])
        ->tag('kernel.event_listener');

    $services->set(CookieRoute::class)
        ->public()
        ->args([
            service(CookieProvider::class),
            service(ExtensionDispatcher::class),
        ]);
};
