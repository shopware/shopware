<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Adapter\Cache\CacheClearer;
use Shopware\Core\Framework\App\AppStorage;
use Shopware\Core\Framework\App\Source\SourceResolver;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Plugin\PluginManagementService;
use Shopware\Core\Framework\Store\Services\ExtensionLifecycleService;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Mcp\Theme\ThemeAppPublisher;
use Shopware\Storefront\Mcp\Tool\ThemeAppTool;
use Shopware\Storefront\Mcp\Tool\ThemeConfigTool;
use Shopware\Storefront\Mcp\Tool\ThemeTemplateTool;
use Shopware\Storefront\Theme\ThemeService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(ThemeConfigTool::class)
        ->args([
            service(ThemeService::class),
            service(McpContextProvider::class),
            service(Connection::class),
        ])
        ->tag('mcp.tool');

    $services->set(ThemeAppPublisher::class)
        ->args([
            service(PluginManagementService::class),
            service(ExtensionLifecycleService::class),
            service(AppStorage::class),
            service(SourceResolver::class),
            service(ThemeService::class),
            service(SystemConfigService::class),
            service(Connection::class),
            service('lock.factory'),
            service(CacheClearer::class),
            param('kernel.environment'),
            service('twig'),
        ]);

    $services->set(ThemeAppTool::class)
        ->args([
            service(McpContextProvider::class),
            service(Connection::class),
            service(ThemeAppPublisher::class),
            param('shopware.deployment.runtime_extension_management'),
        ])
        ->tag('mcp.tool');

    $services->set(ThemeTemplateTool::class)
        ->args([service(McpContextProvider::class)])
        ->tag('mcp.tool');
};
