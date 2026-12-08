<?php declare(strict_types=1);

use Shopware\Administration\Controller\AdministrationController;
use Shopware\Administration\Framework\Routing\AdministrationRouteScope;
use Shopware\Core\Framework\Feature;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * @codeCoverageIgnore
 */
return static function (RoutingConfigurator $routes): void {
    $routes->import('../../Controller/*Controller.php', 'attribute');

    /**
     * @deprecated tag:v6.8.0 - Move both routes back to attributes on AdministrationController with the fixed /admin path.
     */
    $adminPath = Feature::isActive('v6.8.0.0')
        ? '/' . AdministrationRouteScope::ALLOWED_PATH
        : '/%shopware_administration.path_name%';
    $defaults = [
        PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [AdministrationRouteScope::ID],
        'auth_required' => false,
    ];

    $routes->add('administration.index', $adminPath)
        ->controller(AdministrationController::class . '::index')
        ->defaults($defaults)
        ->methods([Request::METHOD_GET]);

    $routes->add('administration.plugin.index', $adminPath . '/{pluginName}/index.html')
        ->controller(AdministrationController::class . '::pluginIndex')
        ->defaults($defaults)
        ->methods([Request::METHOD_GET]);
};
