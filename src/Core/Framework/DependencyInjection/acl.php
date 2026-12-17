<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DependencyInjection;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Api\Acl\AclAnnotationValidator;
use Shopware\Core\Framework\Api\Acl\AclCriteriaValidator;
use Shopware\Core\Framework\Api\Acl\AclRoleLoader;
use Shopware\Core\Framework\Api\Acl\AclVersionMergeValidator;
use Shopware\Core\Framework\Api\Acl\AclWriteValidator;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleDefinition;
use Shopware\Core\Framework\Api\Acl\Role\AclUserRoleDefinition;
use Shopware\Core\Framework\Api\Acl\UserRoleAssignmentService;
use Shopware\Core\Framework\Api\Controller\AclController;
use Shopware\Core\Framework\Api\EventListener\Acl\CreditOrderLineItemListener;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\System\User\Service\UserValidationService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();

    $services->set(AclRoleDefinition::class)
        ->tag('shopware.entity.definition');

    $services->set(AclUserRoleDefinition::class)
        ->tag('shopware.entity.definition');

    $services->set(AclWriteValidator::class)
        ->args([
            service('event_dispatcher'),
            service(DefinitionInstanceRegistry::class),
        ])
        ->tag('kernel.event_subscriber');

    $services->set(AclAnnotationValidator::class)
        ->args([
            service(Connection::class),
        ])
        ->tag('kernel.event_subscriber');

    $services->set(AclRoleLoader::class)
        ->args([
            service(Connection::class),
        ]);

    $services->set(AclCriteriaValidator::class)
        ->public()
        ->args([
            service(DefinitionInstanceRegistry::class),
        ]);

    $services->set(AclVersionMergeValidator::class)
        ->args([
            service(DefinitionInstanceRegistry::class),
        ]);

    $services->set(UserRoleAssignmentService::class)
        ->args([
            service(AclRoleLoader::class),
            service(UserValidationService::class),
        ]);

    $services->set(CreditOrderLineItemListener::class)
        ->tag('kernel.event_subscriber');

    $services->set(AclController::class)
        ->public()
        ->args([
            service(DefinitionInstanceRegistry::class),
            service('event_dispatcher'),
            service('router'),
        ])
        ->call('setContainer', [service('service_container')]);
};
