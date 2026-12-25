<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Shopware\Core\Content\Flow\Api\FlowActionCollector;
use Shopware\Core\Content\Media\Upload\MediaUploadService;
use Shopware\Core\Framework\Api\Acl\AclCriteriaValidator;
use Shopware\Core\Framework\Api\ApiDefinition\FieldConstraintResolver;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiEntitySchemaProvider;
use Shopware\Core\Framework\Api\OAuth\ClientRepository;
use Shopware\Core\Framework\Api\Serializer\JsonEntityEncoder;
use Shopware\Core\Framework\Api\Sync\SyncFkResolver;
use Shopware\Core\Framework\Api\Sync\SyncService;
use Shopware\Core\Framework\App\AppSecretResolver;
use Shopware\Core\Framework\App\Feature\AppFeatureStorage;
use Shopware\Core\Framework\App\Mcp\Feature\McpPromptFeatureDefinition;
use Shopware\Core\Framework\App\Mcp\Feature\McpResourceFeatureDefinition;
use Shopware\Core\Framework\App\Mcp\Feature\McpToolFeatureDefinition;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\McpServerBuilderCompilerPass;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\McpToolDiscoveryCompilerPass;
use Shopware\Core\Framework\Event\BusinessEventCollector;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistFilter;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistListRequestHandler;
use Shopware\Core\Framework\Mcp\AllowList\McpAllowlistProvider;
use Shopware\Core\Framework\Mcp\Authentication\McpAuthenticationListener;
use Shopware\Core\Framework\Mcp\Authentication\McpExceptionListener;
use Shopware\Core\Framework\Mcp\Authentication\McpOAuthMetadata;
use Shopware\Core\Framework\Mcp\Authentication\McpPrincipalResolver;
use Shopware\Core\Framework\Mcp\Command\DebugMcpCommand;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Context\StoreApiMcpContextProvider;
use Shopware\Core\Framework\Mcp\Controller\IntegrationMcpAllowlistController;
use Shopware\Core\Framework\Mcp\Controller\McpOAuthMetadataController;
use Shopware\Core\Framework\Mcp\Controller\McpOAuthMetadataRouteScopeWhitelist;
use Shopware\Core\Framework\Mcp\Controller\McpServerController;
use Shopware\Core\Framework\Mcp\Controller\McpToolListController;
use Shopware\Core\Framework\Mcp\Controller\StoreApiMcpServerController;
use Shopware\Core\Framework\Mcp\Controller\UserMcpAllowlistController;
use Shopware\Core\Framework\Mcp\Feedback\McpFeedbackEnvironment;
use Shopware\Core\Framework\Mcp\Feedback\McpFeedbackFormLink;
use Shopware\Core\Framework\Mcp\Feedback\McpFeedbackScrubber;
use Shopware\Core\Framework\Mcp\Http\McpHttpTransportFactory;
use Shopware\Core\Framework\Mcp\Loader\AppMcpCapabilityExecutor;
use Shopware\Core\Framework\Mcp\Loader\AppMcpPrivilegeProvider;
use Shopware\Core\Framework\Mcp\Loader\AppMcpPromptLoader;
use Shopware\Core\Framework\Mcp\Loader\AppMcpResourceLoader;
use Shopware\Core\Framework\Mcp\Loader\AppMcpToolLoader;
use Shopware\Core\Framework\Mcp\McpAllowedHostsProvider;
use Shopware\Core\Framework\Mcp\McpCapabilityCatalog;
use Shopware\Core\Framework\Mcp\McpRequestedToolsetResolver;
use Shopware\Core\Framework\Mcp\McpToolsetRegistry;
use Shopware\Core\Framework\Mcp\McpToolsetSessionStorage;
use Shopware\Core\Framework\Mcp\Notification\AppMcpCapabilityDetector;
use Shopware\Core\Framework\Mcp\Notification\AppMcpCapabilityLifecycleSubscriber;
use Shopware\Core\Framework\Mcp\Notification\McpAllowlistChangeSubscriber;
use Shopware\Core\Framework\Mcp\Notification\McpHandshakeListChangedSubscriber;
use Shopware\Core\Framework\Mcp\Notification\McpListChangedNotifier;
use Shopware\Core\Framework\Mcp\Notification\McpListVersions;
use Shopware\Core\Framework\Mcp\Privilege\McpToolPrivilegeEnforcer;
use Shopware\Core\Framework\Mcp\Prompt\ShopwareContextPrompt;
use Shopware\Core\Framework\Mcp\RateLimit\McpListenStreamLimiter;
use Shopware\Core\Framework\Mcp\RateLimit\McpRateLimiter;
use Shopware\Core\Framework\Mcp\Resource\BusinessEventsResource;
use Shopware\Core\Framework\Mcp\Resource\CurrencyListResource;
use Shopware\Core\Framework\Mcp\Resource\EntityListResource;
use Shopware\Core\Framework\Mcp\Resource\ExtensionsResource;
use Shopware\Core\Framework\Mcp\Resource\FlowActionsResource;
use Shopware\Core\Framework\Mcp\Resource\LanguageListResource;
use Shopware\Core\Framework\Mcp\Resource\OpenApiEntityCompletionProvider;
use Shopware\Core\Framework\Mcp\Resource\OpenApiEntityResource;
use Shopware\Core\Framework\Mcp\Resource\SalesChannelListResource;
use Shopware\Core\Framework\Mcp\Resource\StateMachineResource;
use Shopware\Core\Framework\Mcp\Resource\ToolResultResource;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\Result\McpToolResultParser;
use Shopware\Core\Framework\Mcp\Result\McpToolResultPointerSigner;
use Shopware\Core\Framework\Mcp\Result\McpToolResultRenderer;
use Shopware\Core\Framework\Mcp\ScheduledTask\McpToolResultCacheCleanupTask;
use Shopware\Core\Framework\Mcp\ScheduledTask\McpToolResultCacheCleanupTaskHandler;
use Shopware\Core\Framework\Mcp\ScheduledTask\McpToolsetSessionCleanupTask;
use Shopware\Core\Framework\Mcp\ScheduledTask\McpToolsetSessionCleanupTaskHandler;
use Shopware\Core\Framework\Mcp\Session\McpSessionCleanupSubscriber;
use Shopware\Core\Framework\Mcp\Session\McpSessionIdValidator;
use Shopware\Core\Framework\Mcp\Session\McpSessionPrincipalBinding;
use Shopware\Core\Framework\Mcp\StateTransition\McpStateTransitionService;
use Shopware\Core\Framework\Mcp\Tool\EntityAggregateTool;
use Shopware\Core\Framework\Mcp\Tool\EntityDeleteTool;
use Shopware\Core\Framework\Mcp\Tool\EntityReadTool;
use Shopware\Core\Framework\Mcp\Tool\EntitySchemaTool;
use Shopware\Core\Framework\Mcp\Tool\EntitySearchTool;
use Shopware\Core\Framework\Mcp\Tool\EntitySyncTool;
use Shopware\Core\Framework\Mcp\Tool\EntityUpsertTool;
use Shopware\Core\Framework\Mcp\Tool\FeedbackTool;
use Shopware\Core\Framework\Mcp\Tool\MediaUploadTool;
use Shopware\Core\Framework\Mcp\Tool\OrderStateTool;
use Shopware\Core\Framework\Mcp\Tool\Search\ToolSearch;
use Shopware\Core\Framework\Mcp\Tool\StateTransitionTool;
use Shopware\Core\Framework\Mcp\Tool\SystemConfigReadTool;
use Shopware\Core\Framework\Mcp\Tool\SystemConfigWriteTool;
use Shopware\Core\Framework\Mcp\Tool\ToolSearchTool;
use Shopware\Core\Framework\Mcp\Tool\ToolsetEnableTool;
use Shopware\Core\Framework\Mcp\Tool\ToolsetsListTool;
use Shopware\Core\Framework\Mcp\ToolResultCacheStorage;
use Shopware\Core\Framework\Plugin\KernelPluginCollection;
use Shopware\Core\Framework\Mcp\Validation\McpWritePayloadValidator;
use Shopware\Core\Framework\Mcp\Write\McpRecordExistence;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\System\Locale\LanguageLocaleCodeProvider;
use Shopware\Core\System\SalesChannel\Mcp\Resource\StoreApiOpenApiEntityCompletionProvider;
use Shopware\Core\System\SalesChannel\Mcp\Resource\StoreApiOpenApiEntityResource;
use Shopware\Core\System\SalesChannel\Mcp\Resource\StoreApiToolResultResource;
use Shopware\Core\System\SalesChannel\Mcp\Tool\StoreApiContextTool;
use Shopware\Core\System\SalesChannel\Mcp\Tool\StoreApiToolSearchTool;
use Shopware\Core\System\SalesChannel\Mcp\Tool\StoreApiToolsetEnableTool;
use Shopware\Core\System\SalesChannel\Mcp\Tool\StoreApiToolsetsListTool;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\env;
use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    // The bundle dropped the flat "mcp.pagination_limit" parameter when it gained multiple servers:
    // the limit became a per-server builder value. Keep one Shopware-owned parameter as the single
    // source of truth — McpServerBuilderCompilerPass applies it to every server builder, and the
    // allowlist request handlers page with the same number.
    $container->parameters()->set('shopware.mcp.pagination_limit', 50);

    $services->set(McpListVersions::class)
        ->args([service(Connection::class), service(ClockInterface::class)]);

    $services->set(McpListChangedNotifier::class)
        ->args([
            service('mcp.server.admin.session.store')->nullOnInvalid(),
            service(McpListVersions::class),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'mcp']);

    $services->set(AppMcpCapabilityDetector::class)
        ->args([service(AppFeatureStorage::class)]);

    $services->set(McpAllowlistChangeSubscriber::class)
        ->args([service(McpListChangedNotifier::class)])
        ->tag('kernel.event_subscriber');

    $services->set(AppMcpCapabilityLifecycleSubscriber::class)
        ->args([
            service(AppMcpCapabilityDetector::class),
            service(McpListChangedNotifier::class),
        ])
        ->tag('kernel.event_subscriber')
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(McpHandshakeListChangedSubscriber::class)
        ->args([service('request_stack')])
        ->tag('kernel.event_subscriber');

    $services->set(McpContextProvider::class)
        ->args([service('request_stack')]);

    $services->set(StoreApiMcpContextProvider::class)
        ->args([service('request_stack')]);

    $services->set(McpAllowlistFilter::class);

    $services->set(McpAllowlistProvider::class)
        ->args([
            service(Connection::class),
            service('request_stack'),
            param('shopware.mcp.tool_dependencies'),
        ]);

    $services->set(McpAllowlistListRequestHandler::class)
        ->args([
            service('mcp.server.admin.registry'),
            service(McpAllowlistProvider::class),
            param('shopware.mcp.pagination_limit'),
            param('shopware.mcp.advertised_tools'),
            service(McpToolsetRegistry::class)->nullOnInvalid(),
            service(McpToolsetSessionStorage::class)->nullOnInvalid(),
            service('request_stack'),
            service(McpRequestedToolsetResolver::class),
        ])
        ->tag('mcp.admin.request_handler');

    $services->set(McpAuthenticationListener::class)
        ->args([
            service(ClientRepository::class),
            service(RateLimiter::class),
        ])
        ->tag('kernel.event_subscriber');

    $services->set(McpExceptionListener::class)
        ->args([
            service(McpOAuthMetadata::class),
            param('kernel.debug'),
        ])
        ->tag('kernel.event_subscriber');

    $services->set(McpOAuthMetadata::class)
        ->args([
            service(McpAllowedHostsProvider::class),
            env('APP_URL'),
        ]);

    $services->set(McpOAuthMetadataController::class)
        ->public()
        ->args([service(McpOAuthMetadata::class)])
        ->tag('controller.service_arguments');

    $services->set(McpOAuthMetadataRouteScopeWhitelist::class)
        ->tag('shopware.route_scope_whitelist');

    $services->set(McpSessionIdValidator::class);

    $services->set(McpPrincipalResolver::class);

    $services->set(McpSessionPrincipalBinding::class)
        ->args([
            service('mcp.server.admin.session.store')->nullOnInvalid(),
            service(McpPrincipalResolver::class),
        ]);

    $services->set(McpRateLimiter::class)
        ->args([
            service(RateLimiter::class),
            service(McpPrincipalResolver::class),
        ]);

    $services->set(McpListenStreamLimiter::class)
        ->args([
            service('lock.factory'),
            param('shopware.mcp.listen_streams_per_principal'),
            service(McpPrincipalResolver::class),
        ]);

    $services->set(McpAllowedHostsProvider::class)
        ->args([
            service(Connection::class),
            env('APP_URL'),
            param('shopware.mcp.allowed_origins'),
        ]);

    $services->set(McpHttpTransportFactory::class)
        ->args([
            service('mcp.psr_http_factory')->nullOnInvalid(),
            service('mcp.psr17_factory')->nullOnInvalid(),
            service('mcp.psr17_factory')->nullOnInvalid(),
            service('mcp.http_foundation_factory')->nullOnInvalid(),
            service(McpAllowedHostsProvider::class),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'mcp']);

    $services->set(McpServerController::class)
        ->public()
        ->args([
            service('mcp.server.admin')->nullOnInvalid(),
            service(McpHttpTransportFactory::class),
            service(McpRateLimiter::class),
            service(McpSessionIdValidator::class),
            service(McpAllowlistProvider::class),
            service('logger'),
            service(McpAllowlistFilter::class),
            service(McpListChangedNotifier::class),
            service(McpSessionPrincipalBinding::class),
            service(McpListenStreamLimiter::class),
        ])
        ->tag('controller.service_arguments')
        ->tag('monolog.logger', ['channel' => 'mcp']);

    // Store-api-scoped discovery stack: second instances of the scope-neutral discovery classes,
    // pointed at the store-api registry and params, so enabling an admin toolset never notifies
    // store-api sessions and vice versa. App capabilities only reach the Admin API server, so
    // store-api lists change per session only (toolset enable) and need no shared list versions.
    $services->set('mcp.store_api.list_changed_notifier', McpListChangedNotifier::class)
        ->args([
            service('mcp.server.store_api.session.store')->nullOnInvalid(),
            null,
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'mcp']);

    $services->set('mcp.store_api.capability_catalog', McpCapabilityCatalog::class)
        ->args([
            service('mcp.server.store_api.registry')->nullOnInvalid(),
            service(AppMcpPrivilegeProvider::class),
            param('shopware.store_api_mcp.tool_dependencies'),
            param('shopware.store_api_mcp.tool_privileges'),
            param('shopware.store_api_mcp.tool_groups'),
        ]);

    $services->set('mcp.store_api.toolset_registry', McpToolsetRegistry::class)
        ->args([
            service('mcp.store_api.capability_catalog'),
            null,
            param('shopware.store_api_mcp.tool_group_descriptions'),
        ]);

    $services->set('mcp.store_api.list_request_handler', McpAllowlistListRequestHandler::class)
        ->args([
            service('mcp.server.store_api.registry'),
            null,
            param('shopware.mcp.pagination_limit'),
            param('shopware.store_api_mcp.advertised_tools'),
            service('mcp.store_api.toolset_registry'),
            service(McpToolsetSessionStorage::class),
            service('request_stack'),
            service(McpRequestedToolsetResolver::class),
        ])
        ->tag('mcp.store_api.request_handler');

    $services->set(StoreApiMcpServerController::class)
        ->public()
        ->args([
            service('mcp.server.store_api')->nullOnInvalid(),
            service(McpHttpTransportFactory::class),
            service(McpRateLimiter::class),
            service(McpSessionIdValidator::class),
            service(SystemConfigService::class),
            service('logger'),
            service('mcp.store_api.list_changed_notifier'),
            service('mcp.server.store_api.session.store')->nullOnInvalid(),
        ])
        ->tag('controller.service_arguments')
        ->tag('monolog.logger', ['channel' => 'mcp']);

    $services->set(AppMcpPrivilegeProvider::class)
        ->args([service(AppFeatureStorage::class)]);

    $services->set(McpToolPrivilegeEnforcer::class)
        ->args([
            param('shopware.mcp.tool_privilege_rules'),
            param('shopware.mcp.tool_names'),
            service(AppMcpPrivilegeProvider::class),
            service(DefinitionInstanceRegistry::class),
            service(McpRecordExistence::class),
            param('shopware.mcp.tool_argument_defaults'),
            service(SyncFkResolver::class),
        ]);

    $services->set(McpRecordExistence::class)
        ->args([
            service(DefinitionInstanceRegistry::class),
            service(Connection::class),
        ]);

    $services->set(McpCapabilityCatalog::class)
        ->args([
            service('mcp.server.admin.registry')->nullOnInvalid(),
            service(AppMcpPrivilegeProvider::class),
            param('shopware.mcp.tool_dependencies'),
            param('shopware.mcp.tool_privileges'),
            param('shopware.mcp.tool_groups'),
        ]);

    $services->set(McpToolsetRegistry::class)
        ->args([
            service(McpCapabilityCatalog::class),
            service(McpAllowlistProvider::class),
            param('shopware.mcp.tool_group_descriptions'),
        ]);

    $services->set(McpToolListController::class)
        ->public()
        ->args([
            service('mcp.server.admin.builder')->nullOnInvalid(),
            service(McpCapabilityCatalog::class)->nullOnInvalid(),
        ])
        ->tag('controller.service_arguments');

    $services->set(IntegrationMcpAllowlistController::class)
        ->public()
        ->args([service('integration.repository')])
        ->tag('controller.service_arguments');

    $services->set(UserMcpAllowlistController::class)
        ->public()
        ->args([service('user.repository')])
        ->tag('controller.service_arguments');

    $services->set(DebugMcpCommand::class)
        ->args([
            service('mcp.server.admin.builder')->nullOnInvalid(),
            service('mcp.server.admin.registry')->nullOnInvalid(),
            service(McpAllowlistProvider::class),
            service(McpCapabilityCatalog::class),
            service('mcp.server.store_api.builder')->nullOnInvalid(),
            service('mcp.server.store_api.registry')->nullOnInvalid(),
            service('mcp.store_api.capability_catalog')->nullOnInvalid(),
            param('mcp.servers.unassigned'),
            param(McpToolDiscoveryCompilerPass::DEMOTED_DISCOVERY_TOOLS_PARAMETER),
            param(McpServerBuilderCompilerPass::PROTOCOL_ERA_PARAMETER),
        ])
        ->tag('console.command');

    $services->set(McpToolResultRenderer::class)
        ->args([
            service(ClockInterface::class),
            service(ToolResultCacheStorage::class),
            service('request_stack'),
            service('logger'),
        ])
        ->tag('monolog.logger', ['channel' => 'mcp']);

    $services->set(McpToolResultParser::class);

    $services->set(McpToolErrorMapper::class)
        ->args([service('logger'), service(DefinitionInstanceRegistry::class)])
        ->tag('monolog.logger', ['channel' => 'mcp']);

    $services->set(McpWritePayloadValidator::class)
        ->args([service(McpToolErrorMapper::class), service(McpRecordExistence::class)]);

    $services->set(McpToolResultPointerSigner::class)
        ->args([param('kernel.secret'), service(ClockInterface::class)]);

    $services->set(ToolResultCacheStorage::class)
        ->args([service(Connection::class), service(ClockInterface::class), service(McpToolResultPointerSigner::class)]);

    $services->set(ToolSearch::class);

    $services->set(McpToolsetSessionStorage::class)
        ->args([service(Connection::class), service(ClockInterface::class)]);

    $services->set(McpToolsetSessionCleanupTask::class)
        ->tag('shopware.scheduled.task');

    $services->set(McpToolsetSessionCleanupTaskHandler::class)
        ->args([
            service('scheduled_task.repository'),
            service('logger'),
            service(McpToolsetSessionStorage::class),
            service('mcp.server.admin.session.store')->nullOnInvalid(),
            service('mcp.server.store_api.session.store')->nullOnInvalid(),
        ])
        ->tag('messenger.message_handler');

    $services->set(McpToolResultCacheCleanupTask::class)
        ->tag('shopware.scheduled.task');

    // The monolog.logger tag puts both logger arguments on the mcp channel: the parent's exception
    // logger and the one the handler reports the cleanup outcome on.
    $services->set(McpToolResultCacheCleanupTaskHandler::class)
        ->args([
            service('scheduled_task.repository'),
            service('logger'),
            service(ToolResultCacheStorage::class),
            service(ClockInterface::class),
            service('logger'),
            param('shopware.mcp.tool_result_cache_ttl'),
        ])
        ->tag('messenger.message_handler')
        ->tag('monolog.logger', ['channel' => 'mcp']);

    $services->set(McpSessionCleanupSubscriber::class)
        ->args([
            service(ToolResultCacheStorage::class),
            service(McpToolsetSessionStorage::class),
        ])
        ->tag('kernel.event_subscriber');

    // Tools
    $services->set(ToolSearchTool::class)
        ->args([
            service('mcp.server.admin.registry')->nullOnInvalid(),
            service(ToolSearch::class),
            service(McpAllowlistProvider::class),
            service(McpToolsetRegistry::class)->nullOnInvalid(),
            service('request_stack'),
            service(DefinitionInstanceRegistry::class),
            service(McpContextProvider::class),
            param('shopware.mcp.tool_privileges'),
            param('shopware.mcp.tool_entity_params_without_privilege'),
        ])
        ->tag('mcp.tool');

    $services->set(EntitySchemaTool::class)
        ->args([
            service(DefinitionInstanceRegistry::class),
            service(FieldConstraintResolver::class),
            service(McpContextProvider::class),
        ])
        ->tag('mcp.tool');

    $services->set(EntitySearchTool::class)
        ->args([
            service(DefinitionInstanceRegistry::class),
            service('api.request_criteria_builder'),
            service(McpContextProvider::class),
            service(JsonEntityEncoder::class),
            service(AclCriteriaValidator::class),
        ])
        ->tag('mcp.tool');

    $services->set(EntityAggregateTool::class)
        ->args([
            service(DefinitionInstanceRegistry::class),
            service('api.request_criteria_builder'),
            service(McpContextProvider::class),
            service(AclCriteriaValidator::class),
        ])
        ->tag('mcp.tool');

    $services->set(EntityReadTool::class)
        ->args([
            service(DefinitionInstanceRegistry::class),
            service('api.request_criteria_builder'),
            service(McpContextProvider::class),
            service(JsonEntityEncoder::class),
            service(AclCriteriaValidator::class),
        ])
        ->tag('mcp.tool');

    $services->set(SystemConfigReadTool::class)
        ->args([
            service(SystemConfigService::class),
        ])
        ->tag('mcp.tool');

    $services->set(EntityUpsertTool::class)
        ->args([
            service(DefinitionInstanceRegistry::class),
            service(McpContextProvider::class),
            service(Connection::class),
            service(McpWritePayloadValidator::class),
            service(McpRecordExistence::class),
            service('event_dispatcher'),
        ])
        ->tag('mcp.tool');

    $services->set(EntityDeleteTool::class)
        ->args([
            service(DefinitionInstanceRegistry::class),
            service(McpContextProvider::class),
            service(Connection::class),
        ])
        ->tag('mcp.tool');

    $services->set(EntitySyncTool::class)
        ->args([
            service(SyncService::class),
            service(DefinitionInstanceRegistry::class),
            service(McpContextProvider::class),
            service(Connection::class),
            service(McpWritePayloadValidator::class),
            service(McpToolErrorMapper::class),
        ])
        ->tag('mcp.tool');

    $services->set(SystemConfigWriteTool::class)
        ->args([
            service(SystemConfigService::class),
        ])
        ->tag('mcp.tool');

    $services->set(McpStateTransitionService::class)
        ->args([
            service(StateMachineRegistry::class),
        ]);

    $services->set(OrderStateTool::class)
        ->args([
            service(DefinitionInstanceRegistry::class),
            service(McpContextProvider::class),
            service(McpStateTransitionService::class),
            service(McpToolErrorMapper::class),
        ])
        ->tag('mcp.tool')
        ->tag('shopware.inactiveFeature', ['flag' => 'v6.8.0.0']);

    $services->set(StateTransitionTool::class)
        ->args([
            service(DefinitionInstanceRegistry::class),
            service(McpContextProvider::class),
            service(McpStateTransitionService::class),
            service(McpToolErrorMapper::class),
        ])
        ->tag('mcp.tool');

    $services->set(MediaUploadTool::class)
        ->args([
            service(MediaUploadService::class),
            service(McpContextProvider::class),
            service(DefinitionInstanceRegistry::class),
            service(McpToolErrorMapper::class),
        ])
        ->tag('mcp.tool');

    $services->set(StoreApiContextTool::class)
        ->args([service(StoreApiMcpContextProvider::class)])
        ->tag('shopware.store_api_mcp.tool');

    $services->set(StoreApiToolSearchTool::class)
        ->args([
            service('mcp.server.store_api.registry')->nullOnInvalid(),
            service(ToolSearch::class),
            null,
            service('mcp.store_api.toolset_registry'),
            service('request_stack'),
        ])
        ->tag('shopware.store_api_mcp.tool');

    $services->set(StoreApiToolsetsListTool::class)
        ->args([
            service('mcp.store_api.toolset_registry'),
            service(McpToolsetSessionStorage::class),
            service('request_stack'),
            service(McpRequestedToolsetResolver::class),
        ])
        ->tag('shopware.store_api_mcp.tool');

    $services->set(StoreApiToolsetEnableTool::class)
        ->args([
            service('mcp.store_api.toolset_registry'),
            service(McpToolsetSessionStorage::class),
            service('request_stack'),
        ])
        ->tag('shopware.store_api_mcp.tool');

    $services->set(McpRequestedToolsetResolver::class)
        ->args([service('request_stack')]);

    $services->set(ToolsetsListTool::class)
        ->args([
            service(McpToolsetRegistry::class),
            service(McpToolsetSessionStorage::class),
            service('request_stack'),
            service(McpRequestedToolsetResolver::class),
        ])
        ->tag('mcp.tool');

    $services->set(ToolsetEnableTool::class)
        ->args([
            service(McpToolsetRegistry::class),
            service(McpToolsetSessionStorage::class),
            service('request_stack'),
        ])
        ->tag('mcp.tool');

    $services->set(McpFeedbackScrubber::class);

    $services->set(McpFeedbackFormLink::class);

    $services->set(McpFeedbackEnvironment::class)
        ->args([
            param('kernel.shopware_version'),
            service('mcp.server.admin.registry')->nullOnInvalid(),
            service(McpAllowlistProvider::class),
            service(KernelPluginCollection::class),
            service(AppMcpPrivilegeProvider::class),
            service(McpToolsetRegistry::class),
            service(McpRequestedToolsetResolver::class),
            service(McpToolsetSessionStorage::class),
            service('request_stack'),
            service(McpAllowedHostsProvider::class),
        ]);

    $services->set(FeedbackTool::class)
        ->args([
            service(McpFeedbackScrubber::class),
            service(McpFeedbackEnvironment::class),
            service(McpFeedbackFormLink::class),
        ])
        ->tag('mcp.tool');

    // Prompt
    $services->set(ShopwareContextPrompt::class)
        ->args([service('request_stack')])
        ->tag('mcp.prompt');

    // Resources
    $services->set(EntityListResource::class)
        ->args([service(DefinitionInstanceRegistry::class)])
        ->tag('mcp.resource');

    $services->set(BusinessEventsResource::class)
        ->args([
            service(BusinessEventCollector::class),
            service(McpContextProvider::class),
        ])
        ->tag('mcp.resource');

    $services->set(FlowActionsResource::class)
        ->args([
            service(FlowActionCollector::class),
            service(McpContextProvider::class),
        ])
        ->tag('mcp.resource');

    $services->set(SalesChannelListResource::class)
        ->args([
            service('sales_channel.repository'),
            service(McpContextProvider::class),
        ])
        ->tag('mcp.resource');

    $services->set(CurrencyListResource::class)
        ->args([
            service('currency.repository'),
            service(McpContextProvider::class),
        ])
        ->tag('mcp.resource');

    $services->set(LanguageListResource::class)
        ->args([
            service('language.repository'),
            service(McpContextProvider::class),
        ])
        ->tag('mcp.resource');

    $services->set(StateMachineResource::class)
        ->args([
            service('state_machine.repository'),
            service(McpContextProvider::class),
        ])
        ->tag('mcp.resource');

    $services->set(ExtensionsResource::class)
        ->args([
            service(Connection::class),
            service('kernel'),
        ])
        ->tag('mcp.resource');

    $services->set(ToolResultResource::class)
        ->args([service(ToolResultCacheStorage::class), service('request_stack')])
        ->tag('mcp.resource_template');

    $services->set(StoreApiToolResultResource::class)
        ->args([service(ToolResultCacheStorage::class), service('request_stack')])
        ->tag('shopware.store_api_mcp.resource_template');

    $services->set(OpenApiEntityResource::class)
        ->args([service(OpenApiEntitySchemaProvider::class), service(McpContextProvider::class)])
        ->tag('mcp.resource_template');

    $services->set(OpenApiEntityCompletionProvider::class)
        ->public()
        ->args([service(OpenApiEntitySchemaProvider::class), service(McpContextProvider::class), service(McpAllowlistProvider::class)]);

    $services->set(StoreApiOpenApiEntityResource::class)
        ->args([service(OpenApiEntitySchemaProvider::class)])
        ->tag('shopware.store_api_mcp.resource_template');

    $services->set(StoreApiOpenApiEntityCompletionProvider::class)
        ->public()
        ->args([service(OpenApiEntitySchemaProvider::class)]);

    // App MCP Tool pipeline
    $services->set(AppMcpCapabilityExecutor::class)
        ->args([
            service('shopware.app_system.guzzle'),
            env('APP_URL'),
            service(ShopIdProvider::class),
            param('shopware.mcp.app_tool_timeout'),
            service('logger'),
            service('kernel'),
            service('request_stack'),
            service('router'),
            service(AppSecretResolver::class),
        ])
        ->tag('monolog.logger', ['channel' => 'mcp']);

    $services->set(AppMcpToolLoader::class)
        ->args([
            service(AppFeatureStorage::class),
            service(AppMcpCapabilityExecutor::class),
            service(LanguageLocaleCodeProvider::class),
            service('logger'),
            param('shopware.mcp.allowed_tools'),
        ])
        ->tag('mcp.loader');

    $services->set(AppMcpPromptLoader::class)
        ->args([
            service(AppFeatureStorage::class),
            service(AppMcpCapabilityExecutor::class),
            service(LanguageLocaleCodeProvider::class),
            service('logger'),
        ])
        ->tag('mcp.loader')
        ->tag('monolog.logger', ['channel' => 'mcp']);

    $services->set(AppMcpResourceLoader::class)
        ->args([
            service(AppFeatureStorage::class),
            service(AppMcpCapabilityExecutor::class),
            service(LanguageLocaleCodeProvider::class),
            service('logger'),
        ])
        ->tag('mcp.loader')
        ->tag('monolog.logger', ['channel' => 'mcp']);

    $services->set(McpToolFeatureDefinition::class)
        ->tag('shopware.app_feature.definition');

    $services->set(McpPromptFeatureDefinition::class)
        ->tag('shopware.app_feature.definition');

    $services->set(McpResourceFeatureDefinition::class)
        ->tag('shopware.app_feature.definition');
};
