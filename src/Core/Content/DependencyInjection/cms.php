<?php declare(strict_types=1);

namespace Shopware\Core\Content\DependencyInjection;

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Cms\Aggregate\CmsBlock\CmsBlockDefinition;
use Shopware\Core\Content\Cms\Aggregate\CmsPageTranslation\CmsPageTranslationDefinition;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionDefinition;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotDefinition;
use Shopware\Core\Content\Cms\Aggregate\CmsSlotTranslation\CmsSlotTranslationDefinition;
use Shopware\Core\Content\Cms\CmsPageDefinition;
use Shopware\Core\Content\Cms\DataAbstractionLayer\FieldSerializer\SlotConfigFieldSerializer;
use Shopware\Core\Content\Cms\DataResolver\CmsSlotsDataResolver;
use Shopware\Core\Content\Cms\DataResolver\Element\FormCmsElementResolver;
use Shopware\Core\Content\Cms\DataResolver\Element\HtmlCmsElementResolver;
use Shopware\Core\Content\Cms\DataResolver\Element\TextCmsElementResolver;
use Shopware\Core\Content\Cms\Migration\App\AppCmsMigrationMappingDefinition;
use Shopware\Core\Content\Cms\Migration\App\CmsMigrationMappingAppValidator;
use Shopware\Core\Content\Cms\Migration\App\CmsMigrationMappingLifecycleHandler;
use Shopware\Core\Content\Cms\Migration\App\CmsMigrationMappingPersister;
use Shopware\Core\Content\Cms\Migration\CmsElementConverter;
use Shopware\Core\Content\Cms\Migration\CmsLayoutStructureConverter;
use Shopware\Core\Content\Cms\Migration\CmsMigratedLayoutAdmission;
use Shopware\Core\Content\Cms\Migration\CmsMigrationNodeFactory;
use Shopware\Core\Content\Cms\Migration\CmsPageMigrator;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingRegistry;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingValidator;
use Shopware\Core\Content\Cms\Migration\Mapping\DatabaseCmsMigrationMappingLoader;
use Shopware\Core\Content\Cms\Migration\Mapping\YamlCmsMigrationMappingLoader;
use Shopware\Core\Content\Cms\Migration\MigrateCmsPageCommand;
use Shopware\Core\Content\Cms\SalesChannel\CmsRoute;
use Shopware\Core\Content\Cms\SalesChannel\SalesChannelCmsPageLoader;
use Shopware\Core\Content\Cms\Service\CmsFormSlotConfigResolver;
use Shopware\Core\Content\Cms\Service\EntityCmsSlotConfigInheritanceBuilder;
use Shopware\Core\Content\Cms\Subscriber\CmsPageDefaultChangeSubscriber;
use Shopware\Core\Content\Cms\Subscriber\CmsVersionMergeSubscriber;
use Shopware\Core\Content\Cms\Subscriber\UnusedMediaSubscriber;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\App\Source\SourceResolver;
use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\ContentSystem\Api\DraftLayoutDecoder;
use Shopware\Core\Framework\ContentSystem\Binding\BindingApplicator;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\ContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\ContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\ContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mapping\StoredMappingInspector;
use Shopware\Core\Framework\ContentSystem\Mutation\MutationPipeline;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Util\HtmlSanitizer;
use Shopware\Core\System\Salutation\AbstractSalutationsSorter;
use Shopware\Core\System\Salutation\SalesChannel\SalutationRoute;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $services = $containerConfigurator->services();

    $services->set(CmsPageDefinition::class)
        ->tag('shopware.entity.definition');

    $services->set(CmsPageTranslationDefinition::class)
        ->tag('shopware.entity.definition');

    $services->set(CmsSectionDefinition::class)
        ->tag('shopware.entity.definition');

    $services->set(CmsBlockDefinition::class)
        ->tag('shopware.entity.definition');

    $services->set(CmsSlotDefinition::class)
        ->tag('shopware.entity.definition');

    $services->set(CmsSlotTranslationDefinition::class)
        ->tag('shopware.entity.definition');

    $services->set(CmsSlotsDataResolver::class)
        ->public()
        ->args([
            tagged_iterator('shopware.cms.data_resolver'),
            ['product' => service('sales_channel.product.repository')],
            service(DefinitionInstanceRegistry::class),
            service(ExtensionDispatcher::class),
        ]);

    $services->set(TextCmsElementResolver::class)
        ->args([
            service(HtmlSanitizer::class),
        ])
        ->tag('shopware.cms.data_resolver');

    $services->set(HtmlCmsElementResolver::class)
        ->tag('shopware.cms.data_resolver');

    $services->set(FormCmsElementResolver::class)
        ->args([
            service(SalutationRoute::class),
            service(AbstractSalutationsSorter::class),
        ])
        ->tag('shopware.cms.data_resolver');

    $services->set(SlotConfigFieldSerializer::class)
        ->args([
            service('validator'),
            service(DefinitionInstanceRegistry::class),
        ])
        ->tag('shopware.field_serializer');

    $services->set(SalesChannelCmsPageLoader::class)
        ->args([
            service('cms_page.repository'),
            service(CmsSlotsDataResolver::class),
            service('event_dispatcher'),
            service(CacheTagCollector::class),
        ]);

    $services->set(CmsFormSlotConfigResolver::class)
        ->args([
            service('category.repository'),
            service('landing_page.repository'),
            service('product.repository'),
            service('cms_slot.repository'),
            service(SystemConfigService::class),
        ]);

    $services->set(EntityCmsSlotConfigInheritanceBuilder::class)
        ->args([
            service(Connection::class),
        ]);

    $services->set(CmsRoute::class)
        ->public()
        ->args([
            service(SalesChannelCmsPageLoader::class),
            service(ExtensionDispatcher::class),
        ]);

    $services->set(CmsPageDefaultChangeSubscriber::class)
        ->args([
            service(Connection::class),
        ])
        ->tag('kernel.event_subscriber');

    $services->set(UnusedMediaSubscriber::class)
        ->args([
            service(Connection::class),
        ])
        ->tag('kernel.event_subscriber');

    $services->set(CmsVersionMergeSubscriber::class)
        ->tag('kernel.event_subscriber');

    // Migration of old CMS layouts to content-system layouts, removed together with the old CMS.
    $services->set(CmsMigrationMappingValidator::class);

    // Loader priority is precedence, as for content-system types and presets: a later loader replaces a mapping of the same type.
    $services->set(YamlCmsMigrationMappingLoader::class)
        ->args([
            service(CmsMigrationMappingValidator::class),
            service('app.repository'),
            service(SourceResolver::class),
            '%kernel.bundles_metadata%',
            '%kernel.environment%',
        ])
        ->tag('cms_migration.mapping_loader', ['priority' => 100]);

    $services->set(DatabaseCmsMigrationMappingLoader::class)
        ->args([
            service(CmsMigrationMappingValidator::class),
            service('app_cms_migration_mapping.repository'),
            '%kernel.environment%',
        ])
        ->tag('cms_migration.mapping_loader', ['priority' => 0]);

    $services->set(CmsMigrationMappingRegistry::class)
        ->args([tagged_iterator('cms_migration.mapping_loader')])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(CmsMigrationNodeFactory::class);

    $services->set(CmsElementConverter::class)
        ->args([
            service(CmsMigrationMappingRegistry::class),
            service(ContentSystemLayoutPresetRegistry::class),
            service(CmsMigrationNodeFactory::class),
            service(ContentSystemElementTypeRegistry::class),
            service(StoredMappingInspector::class),
        ]);

    $services->set(CmsLayoutStructureConverter::class)
        ->args([
            service(CmsMigrationMappingRegistry::class),
            service(CmsElementConverter::class),
            service(CmsMigrationNodeFactory::class),
        ]);

    $services->set(CmsMigratedLayoutAdmission::class)
        ->args([
            service(DraftLayoutDecoder::class),
            service(MutationPipeline::class),
            service(ContentSystemElementTypeRegistry::class),
            service(ContentSystemBindingSpecificationRegistry::class),
            service(BindingApplicator::class),
            service(RootSourceRegistry::class),
            service(CmsMigrationNodeFactory::class),
        ]);

    $services->set(CmsPageMigrator::class)
        ->args([
            service('cms_page.repository'),
            service(CmsLayoutStructureConverter::class),
            service(CmsMigratedLayoutAdmission::class),
            service(LayoutRevisionService::class),
            service(Connection::class),
        ]);

    $services->set(MigrateCmsPageCommand::class)
        ->args([
            service(CmsPageMigrator::class),
            service('cms_page.repository'),
        ])
        ->tag('console.command');

    $services->set(AppCmsMigrationMappingDefinition::class)
        ->tag('shopware.entity.definition');

    $services->set(CmsMigrationMappingPersister::class)
        ->args([
            service('app_cms_migration_mapping.repository'),
            service(YamlCmsMigrationMappingLoader::class),
            service(CmsMigrationMappingRegistry::class),
            service(Connection::class),
            service('lock.factory'),
        ]);

    $services->set(CmsMigrationMappingLifecycleHandler::class)
        ->args([service(CmsMigrationMappingPersister::class)])
        ->tag('shopware.app_lifecycle.handler', ['priority' => -1404]);

    $services->set(CmsMigrationMappingAppValidator::class)
        ->args([service(YamlCmsMigrationMappingLoader::class)])
        ->tag('shopware.app_manifest.validator');
};
