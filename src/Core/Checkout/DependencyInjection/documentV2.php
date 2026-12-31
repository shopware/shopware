<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\DependencyInjection;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver;
use Shopware\Core\Checkout\Customer\Service\GuestAuthenticator;
use Shopware\Core\Checkout\Document\Service\DocumentGenerator as LegacyDocumentGenerator;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigDefinition;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfigSalesChannel\DocumentBaseConfigSalesChannelDefinition;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentFile\DocumentFileDefinition;
use Shopware\Core\Checkout\DocumentV2\App\DocumentAppFeatureDefinition;
use Shopware\Core\Checkout\DocumentV2\Config\DocumentConfigLoader;
use Shopware\Core\Checkout\DocumentV2\Config\DocumentNumberGenerator;
use Shopware\Core\Checkout\DocumentV2\Controller\DocumentV2Controller;
use Shopware\Core\Checkout\DocumentV2\DocumentDefinition;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentArchiveGenerator;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentDependencyResolver;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentGenerationRequestResolver;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentGenerator;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentPersister;
use Shopware\Core\Checkout\DocumentV2\Generation\ReferencedDocumentResolver;
use Shopware\Core\Checkout\DocumentV2\Provider\CancellationInvoiceDataProvider;
use Shopware\Core\Checkout\DocumentV2\Provider\CreditNoteDataProvider;
use Shopware\Core\Checkout\DocumentV2\Provider\DeliveryNoteDataProvider;
use Shopware\Core\Checkout\DocumentV2\Provider\DocumentDataProviderRegistry;
use Shopware\Core\Checkout\DocumentV2\Provider\DocumentMetaProvider;
use Shopware\Core\Checkout\DocumentV2\Provider\InvoiceDataProvider;
use Shopware\Core\Checkout\DocumentV2\Renderer\DocumentRendererRegistry;
use Shopware\Core\Checkout\DocumentV2\Renderer\HtmlRenderer;
use Shopware\Core\Checkout\DocumentV2\Renderer\PdfRenderer;
use Shopware\Core\Checkout\DocumentV2\Renderer\ZugferdEmbeddedPdfRenderer;
use Shopware\Core\Checkout\DocumentV2\Renderer\ZugferdXmlRenderer;
use Shopware\Core\Checkout\DocumentV2\SalesChannel\DocumentRoute;
use Shopware\Core\Checkout\DocumentV2\Service\CreditItemResolver;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentFileNameBuilder;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentFileResolver;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentMediaGuard;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentReader;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentUploader;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentUploadRequestResolver;
use Shopware\Core\Checkout\DocumentV2\Service\ReferenceInvoiceLoader;
use Shopware\Core\Checkout\DocumentV2\Subscriber\DocumentBaseConfigSyncSubscriber;
use Shopware\Core\Checkout\DocumentV2\Subscriber\DocumentTypeNameSyncSubscriber;
use Shopware\Core\Checkout\DocumentV2\Template\DocumentTemplateRenderer;
use Shopware\Core\Checkout\DocumentV2\Template\ZugferdTwigExtension;
use Shopware\Core\Checkout\DocumentV2\Type\CancellationInvoiceDocumentType;
use Shopware\Core\Checkout\DocumentV2\Type\CreditNoteDocumentType;
use Shopware\Core\Checkout\DocumentV2\Type\DeliveryNoteDocumentType;
use Shopware\Core\Checkout\DocumentV2\Type\DocumentTypeRegistry;
use Shopware\Core\Checkout\DocumentV2\Type\InvoiceDocumentType;
use Shopware\Core\Checkout\DocumentV2\Xml\XmlFormatter;
use Shopware\Core\Content\Media\File\FileNameProvider;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Framework\Adapter\Translation\Translator;
use Shopware\Core\Framework\Adapter\Twig\TemplateFinder;
use Shopware\Core\Framework\App\Feature\AppFeatureStorage;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Script\Execution\ScriptExecutor;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\System\NumberRange\ValueGenerator\NumberRangeValueGeneratorInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->parameters()
        ->set('shopware.dompdf.default_font_dir', '%kernel.project_dir%/var/dompdf/fonts');

    $services = $containerConfigurator->services();

    $services->set(DocumentDefinition::class)
        ->tag('shopware.entity.definition')
        ->tag('shopware.entity.hookable');

    $services->set(DocumentBaseConfigDefinition::class)
        ->tag('shopware.entity.definition');

    $services->set(DocumentBaseConfigSalesChannelDefinition::class)
        ->tag('shopware.entity.definition');

    $services->set(DocumentFileDefinition::class)
        ->tag('shopware.entity.definition');

    $services->set(DocumentNumberGenerator::class)
        ->args([
            service(NumberRangeValueGeneratorInterface::class),
        ]);

    $services->set(DocumentFileResolver::class);

    $services->set(DocumentMediaGuard::class)
        ->args([
            service('media_folder.repository'),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(DocumentConfigLoader::class)
        ->args([
            service('document_base_config.repository'),
            service('country.repository'),
            service('media.repository'),
            service(SystemConfigService::class),
            service(DocumentTypeRegistry::class),
        ])
        ->tag('kernel.event_subscriber')
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(DocumentBaseConfigSyncSubscriber::class)
        ->args([
            service(Connection::class),
        ])
        ->tag('kernel.event_subscriber')
        ->tag('shopware.inactiveFeature', ['flag' => 'v6.9.0.0']);

    $services->set(DocumentTypeNameSyncSubscriber::class)
        ->args([
            service(Connection::class),
        ])
        ->tag('kernel.event_subscriber')
        ->tag('shopware.inactiveFeature', ['flag' => 'v6.9.0.0']);

    $services->set(DocumentMetaProvider::class)
        ->args([
            service(DocumentConfigLoader::class),
        ])
        ->tag('shopware.document_v2.provider');

    $services->set(InvoiceDataProvider::class)
        ->public()
        ->args([
            service(DocumentConfigLoader::class),
            service(DocumentTypeRegistry::class),
            service(IntraCommunityTaxResolver::class),
        ])
        ->tag('shopware.document_v2.provider');

    $services->set(DeliveryNoteDataProvider::class)
        ->public()
        ->tag('shopware.document_v2.provider');

    $services->set(CreditItemResolver::class)
        ->args([
            service(Connection::class),
        ]);

    $services->set(CancellationInvoiceDataProvider::class)
        ->public()
        ->args([
            service(InvoiceDataProvider::class),
        ])
        ->tag('shopware.document_v2.provider');

    $services->set(CreditNoteDataProvider::class)
        ->public()
        ->args([
            service(InvoiceDataProvider::class),
            service(CreditItemResolver::class),
        ])
        ->tag('shopware.document_v2.provider');

    $services->set(DocumentDataProviderRegistry::class)
        ->args([
            tagged_iterator('shopware.document_v2.provider'),
        ]);

    $services->set(InvoiceDocumentType::class)
        ->tag('shopware.document_v2.type');

    $services->set(CancellationInvoiceDocumentType::class)
        ->tag('shopware.document_v2.type');

    $services->set(DeliveryNoteDocumentType::class)
        ->tag('shopware.document_v2.type');

    $services->set(CreditNoteDocumentType::class)
        ->tag('shopware.document_v2.type');

    $services->set(DocumentAppFeatureDefinition::class)
        ->args([
            service(Connection::class),
            service('number_range_type.repository'),
            service('number_range.repository'),
        ])
        ->tag('shopware.app_feature.definition');

    $services->set(DocumentTypeRegistry::class)
        ->args([
            tagged_iterator('shopware.document_v2.type'),
            service(AppFeatureStorage::class),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(DocumentTemplateRenderer::class)
        ->public()
        ->args([
            service(TemplateFinder::class),
            service('twig'),
            service(Translator::class),
            service(SalesChannelContextFactory::class),
            service('event_dispatcher'),
            param('kernel.project_dir'),
        ]);

    $services->set(ZugferdTwigExtension::class)
        ->tag('twig.extension');

    $services->set(HtmlRenderer::class)
        ->public()
        ->args([
            service(DocumentTemplateRenderer::class),
        ])
        ->tag('shopware.document_v2.renderer');

    $services->set(XmlFormatter::class);

    $services->set(ZugferdXmlRenderer::class)
        ->public()
        ->args([
            service(DocumentTemplateRenderer::class),
            service(XmlFormatter::class),
        ])
        ->tag('shopware.document_v2.renderer');

    $services->set(PdfRenderer::class)
        ->public()
        ->args([
            param('shopware.dompdf.options'),
            service(Filesystem::class),
            param('shopware.dompdf.default_font_dir'),
        ])
        ->tag('shopware.document_v2.renderer');

    $services->set(ZugferdEmbeddedPdfRenderer::class)
        ->public()
        ->args([
            param('kernel.shopware_version'),
        ])
        ->tag('shopware.document_v2.renderer');

    $services->set(DocumentRendererRegistry::class)
        ->args([
            tagged_iterator('shopware.document_v2.renderer'),
        ]);

    $services->set(DocumentDependencyResolver::class)
        ->args([
            service(DocumentRendererRegistry::class),
        ]);

    $services->set(DocumentArchiveGenerator::class)
        ->args([
            service(MediaService::class),
            service(Filesystem::class),
            service(DocumentRendererRegistry::class),
            service(DocumentFileNameBuilder::class),
            service(DocumentMediaGuard::class),
        ]);

    $services->set(DocumentFileNameBuilder::class)
        ->args([
            service(ClockInterface::class),
        ]);

    $services->set(DocumentPersister::class)
        ->args([
            service('document.repository'),
            service('document_file.repository'),
            service('document_type.repository'),
            service(MediaService::class),
            service(DocumentTypeRegistry::class),
            service(FileNameProvider::class),
            service('event_dispatcher'),
        ]);

    $services->set(DocumentUploader::class)
        ->args([
            service(DocumentPersister::class),
            service(DocumentConfigLoader::class),
            service('order.repository'),
            service('document.repository'),
            service('media.repository'),
            service(DocumentMediaGuard::class),
        ]);

    $services->set(DocumentReader::class)
        ->args([
            service('document.repository'),
            service(MediaService::class),
            service(DocumentRendererRegistry::class),
            service(DocumentFileResolver::class),
            service(DocumentMediaGuard::class),
        ]);

    $services->set(ReferenceInvoiceLoader::class)
        ->args([
            service(Connection::class),
        ]);

    $services->set(ReferencedDocumentResolver::class)
        ->args([
            service(ReferenceInvoiceLoader::class),
            service(Connection::class),
        ]);

    $services->set(DocumentGenerator::class)
        ->public()
        ->args([
            service(DocumentDataProviderRegistry::class),
            service(DocumentRendererRegistry::class),
            service(DocumentNumberGenerator::class),
            service(DocumentPersister::class),
            service(DocumentDependencyResolver::class),
            service(ReferencedDocumentResolver::class),
            service('order.repository'),
            service(ScriptExecutor::class),
            service(DocumentConfigLoader::class),
        ]);

    $services->set(DocumentRoute::class)
        ->public()
        ->args([
            service(LegacyDocumentGenerator::class),
            service(DocumentReader::class),
            service('document.repository'),
            service('shopware.rate_limiter'),
            service(GuestAuthenticator::class),
            tagged_iterator('document_type.renderer', 'key'),
            service(ExtensionDispatcher::class),
        ]);

    $services->set(DocumentGenerationRequestResolver::class)
        ->args([
            service(DataValidator::class),
            service(DocumentTypeRegistry::class),
        ])
        ->tag('controller.argument_value_resolver');

    $services->set(DocumentUploadRequestResolver::class)
        ->args([
            service(DataValidator::class),
            service(DocumentTypeRegistry::class),
        ])
        ->tag('controller.argument_value_resolver');

    $services->set(DocumentV2Controller::class)
        ->public()
        ->args([
            service(DocumentGenerator::class),
            service(DocumentReader::class),
            service(DocumentTypeRegistry::class),
            service(DocumentArchiveGenerator::class),
            service('document.repository'),
            service(DocumentUploader::class),
            service(MediaService::class),
            service('number_range.repository'),
        ])
        ->call('setContainer', [
            service('service_container'),
        ]);
};
