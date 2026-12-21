<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Storefront\Mcp\Tool\ThemeAppTool;
use Shopware\Storefront\Mcp\Tool\ThemeConfigTool;
use Shopware\Storefront\Mcp\Tool\ThemeTemplateTool;
use Shopware\Storefront\Theme\ThemeService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(ThemeConfigTool::class)
        ->args([
            service(ThemeService::class),
            service(McpContextProvider::class),
            service(Connection::class),
            service(McpToolErrorMapper::class),
        ])
        ->tag('mcp.tool');

    $services->set(ThemeAppTool::class)
        ->args([service(Filesystem::class)])
        ->tag('mcp.tool');

    $services->set(ThemeTemplateTool::class)
        ->tag('mcp.tool');
};
