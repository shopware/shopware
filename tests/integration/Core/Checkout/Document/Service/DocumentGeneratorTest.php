<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Document\Service;

use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Shopware\Core\Checkout\Document\Aggregate\DocumentType\DocumentTypeEntity;
use Shopware\Core\Checkout\Document\DocumentConfiguration;
use Shopware\Core\Checkout\Document\DocumentConfigurationFactory;
use Shopware\Core\Checkout\Document\DocumentException;
use Shopware\Core\Checkout\Document\DocumentIdStruct;
use Shopware\Core\Checkout\Document\Event\InvoiceOrdersEvent;
use Shopware\Core\Checkout\Document\Renderer\DeliveryNoteRenderer;
use Shopware\Core\Checkout\Document\Renderer\InvoiceRenderer;
use Shopware\Core\Checkout\Document\Renderer\StornoRenderer;
use Shopware\Core\Checkout\Document\Service\DocumentGenerator;
use Shopware\Core\Checkout\Document\Service\HtmlRenderer;
use Shopware\Core\Checkout\Document\Service\PdfRenderer;
use Shopware\Core\Checkout\Document\Struct\DocumentGenerateOperation;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigEntity;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentEntity;
use Shopware\Core\Checkout\DocumentV2\Event\DocumentGeneratedEvent;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentPersister;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderedDocument;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Media\File\FileLoader;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Content\Media\MediaType\BinaryType;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\TestDefaults;
use Shopware\Tests\Integration\Core\Checkout\Document\DocumentTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('after-sales')]
class DocumentGeneratorTest extends TestCase
{
    use DocumentTrait;

    private SalesChannelContext $salesChannelContext;

    private Context $context;

    private DocumentGenerator $documentGenerator;

    /**
     * @var EntityRepository<DocumentCollection>
     */
    private EntityRepository $documentRepository;

    private string $documentTypeId;

    private string $orderId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = Context::createDefaultContext();

        $customerId = $this->createCustomer();

        $this->salesChannelContext = static::getContainer()->get(SalesChannelContextFactory::class)->create(
            Uuid::randomHex(),
            TestDefaults::SALES_CHANNEL,
            [
                SalesChannelContextService::CUSTOMER_ID => $customerId,
            ]
        );

        $this->documentGenerator = static::getContainer()->get(DocumentGenerator::class);

        $documentTypeRepository = static::getContainer()->get('document_type.repository');

        $this->documentTypeId = $documentTypeRepository->searchIds(
            (new Criteria())->addFilter(new EqualsFilter('technicalName', InvoiceRenderer::TYPE)),
            Context::createDefaultContext()
        )->firstId() ?? '';

        $cart = $this->generateDemoCart(2);
        $this->orderId = $this->persistCart($cart);

        $this->documentRepository = static::getContainer()->get('document.repository');
    }

    public function testCreateDeliveryNotePdf(): void
    {
        $operation = new DocumentGenerateOperation($this->orderId);

        $documentStruct = $this->documentGenerator->generate(DeliveryNoteRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();
        static::assertNotNull($documentStruct);
        static::assertTrue(Uuid::isValid($documentStruct->getId()));

        $criteria = new Criteria([$documentStruct->getId()]);
        $criteria->addAssociation('documentType')
            ->addAssociation('documentMediaFile');

        $document = $this->documentRepository
            ->search($criteria, $this->context)->getEntities()
            ->get($documentStruct->getId());

        static::assertNotNull($document);
        static::assertSame($this->orderId, $document->getOrderId());

        static::assertNotNull($document->getDocumentType());
        static::assertNotSame(Defaults::LIVE_VERSION, $document->getOrderVersionId(), 'Document should refer to a versioned order');
        static::assertSame(DeliveryNoteRenderer::TYPE, $document->getDocumentType()->getTechnicalName());
        static::assertNotNull($document->getDocumentMediaFile());
        static::assertSame(PdfRenderer::FILE_EXTENSION, $document->getDocumentMediaFile()->getFileExtension());
    }

    public function testGenerateEmpty(): void
    {
        $documentStruct = $this->documentGenerator->generate(DeliveryNoteRenderer::TYPE, [], $this->context)->getSuccess();

        static::assertCount(0, $documentStruct);

        $invalidOrderId = Uuid::randomHex();

        $documentStruct = $this->documentGenerator->generate(DeliveryNoteRenderer::TYPE, [
            $invalidOrderId => new DocumentGenerateOperation($invalidOrderId),
        ], $this->context)->getSuccess();

        static::assertCount(0, $documentStruct);
    }

    public function testPreviewWithIncorrectDeepLinkCode(): void
    {
        /** @var OrderEntity $order */
        $order = static::getContainer()->get('order.repository')->search(new Criteria([$this->orderId]), $this->context)->getEntities()->first();

        $operation = new DocumentGenerateOperation($this->orderId);
        $operation->assign([
            'preview' => true,
        ]);
        $documentStruct = $this->documentGenerator->preview(InvoiceRenderer::TYPE, $operation, $order->getDeepLinkCode() ?? '', $this->context);

        static::assertNotSame('', $documentStruct->getContent());

        $operation = new DocumentGenerateOperation(Uuid::randomHex());

        $this->expectExceptionObject(DocumentException::generationError());

        $this->documentGenerator->preview(InvoiceRenderer::TYPE, $operation, '', $this->context);
    }

    public function testPreviewInvoice(): void
    {
        $order = static::getContainer()->get('order.repository')->search(new Criteria([$this->orderId]), $this->context)->getEntities()->first();
        static::assertNotNull($order);
        static::assertInstanceOf(OrderEntity::class, $order);

        $operation = new DocumentGenerateOperation($this->orderId);

        $documentStruct = $this->documentGenerator->preview(InvoiceRenderer::TYPE, $operation, (string) $order->getDeepLinkCode(), $this->context);

        static::assertNotSame('', $documentStruct->getContent());
    }

    public function testPreviewStorno(): void
    {
        $order = static::getContainer()->get('order.repository')->search(new Criteria([$this->orderId]), $this->context)->getEntities()->first();
        static::assertNotNull($order);
        static::assertInstanceOf(OrderEntity::class, $order);
        $orderCustomer = $order->getOrderCustomer();
        static::assertNotNull($orderCustomer);
        $customerNo = (string) $orderCustomer->getCustomerNumber();

        $invoiceNumber = '9998';
        $invoiceConfig1 = new DocumentConfiguration();
        $invoiceConfig1->setDocumentNumber($invoiceNumber);

        $invoiceConfig2 = new DocumentConfiguration();
        $invoiceConfig2->setDocumentNumber('9999');

        $operation1 = new DocumentGenerateOperation($this->orderId, HtmlRenderer::FILE_EXTENSION, $invoiceConfig1->jsonSerialize());
        $operation2 = new DocumentGenerateOperation($this->orderId, HtmlRenderer::FILE_EXTENSION, $invoiceConfig2->jsonSerialize());

        $this->documentGenerator->generate(InvoiceRenderer::TYPE, [
            $this->orderId => $operation1,
        ], $this->context);

        $this->documentGenerator->generate(InvoiceRenderer::TYPE, [
            $this->orderId => $operation2,
        ], $this->context);

        $stornoConfiguration = new DocumentConfiguration();
        $stornoConfiguration->assign([
            'custom' => [
                'invoiceNumber' => $invoiceNumber,
            ],
            'fileTypes' => [HtmlRenderer::FILE_EXTENSION, PdfRenderer::FILE_EXTENSION],
        ]);

        $operation = new DocumentGenerateOperation(
            $this->orderId,
            HtmlRenderer::FILE_EXTENSION,
            $stornoConfiguration->jsonSerialize(),
            null,
            false,
            true
        );

        $stornoStruct = $this->documentGenerator->preview(StornoRenderer::TYPE, $operation, (string) $order->getDeepLinkCode(), $this->context);

        static::assertNotSame('', $stornoStruct->getContent());
        static::assertStringContainsString('Cancellation 1000 for Invoice ' . $invoiceNumber, $stornoStruct->getContent());
        static::assertStringContainsString('Customer no. ' . $customerNo, $stornoStruct->getContent());

        static::getContainer()->get('order_customer.repository')->update([[
            'id' => $orderCustomer->getId(),
            'customerNumber' => 'CHANGED NUMBER',
        ]], $this->context);

        $stornoStruct = $this->documentGenerator->preview(StornoRenderer::TYPE, $operation, (string) $order->getDeepLinkCode(), $this->context);

        static::assertStringContainsString('Cancellation 1000 for Invoice ' . $invoiceNumber, $stornoStruct->getContent());
        // Customer no does not change because it refers to the older version of order
        static::assertStringContainsString('Customer no. ' . $customerNo, $stornoStruct->getContent());
    }

    #[DataProvider('uploadDataProvider')]
    public function testUpload(bool $preGenerateDoc, Request $uploadFileRequest, bool $static = true, ?\Exception $expectedException = null): void
    {
        if ($expectedException) {
            static::expectExceptionObject($expectedException);
        }

        if ($preGenerateDoc) {
            $operation = new DocumentGenerateOperation($this->orderId);

            $documents = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess();
            $document = $documents->first();

            static::assertNotNull($document);

            $documentId = $document->getId();
        } else {
            $documentId = Uuid::randomHex();

            $this->documentRepository->create([[
                'id' => $documentId,
                'documentTypeId' => $this->documentTypeId,
                'fileType' => PdfRenderer::FILE_EXTENSION,
                'orderId' => $this->orderId,
                'static' => $static,
                'config' => [],
                'documentMediaFileId' => null,
                'deepLinkCode' => Random::getAlphanumericString(32),
                'documentA11yMediaFileId' => null,
            ]], $this->context);
        }

        if (!$static) {
            $this->documentRepository->update([[
                'id' => $documentId,
                'documentMediaFileId' => null,
                'documentA11yMediaFileId' => null,
                'static' => false,
            ]], $this->context);
        }

        $this->context->assign(['languageIdChain' => [$this->getDeDeLanguageId(), Defaults::LANGUAGE_SYSTEM]]);
        $chains = $this->collectDocumentLanguages();

        $this->documentGenerator->upload($documentId, $this->context, $uploadFileRequest);

        static::assertSame([$this->orderId => [Defaults::LANGUAGE_SYSTEM]], $chains->getArrayCopy());

        $document = $this->documentRepository->search(new Criteria([$documentId]), $this->context)->getEntities()->get($documentId);

        static::assertNotNull($document);
        static::assertNotNull($document->getDocumentMediaFileId());

        $savedContent = static::getContainer()->get(MediaService::class)->loadFile($document->getDocumentMediaFileId(), $this->context);
        static::assertSame($uploadFileRequest->getContent(), $savedContent);
    }

    public static function uploadDataProvider(): \Generator
    {
        yield 'upload successfully' => [
            false,
            new Request([
                'extension' => PdfRenderer::FILE_EXTENSION,
                'fileName' => 'test',
            ], [], [], [], [], [
                'HTTP_CONTENT_LENGTH' => \strlen('this is some content'),
            ], 'this is some content'),
            true,
            null,
        ];

        yield 'upload without filename' => [
            false,
            new Request([
                'extension' => PdfRenderer::FILE_EXTENSION,
            ], [], [], [], [], [
                'HTTP_CONTENT_LENGTH' => \strlen('this is some content'),
            ], 'this is some content'),
            true,
            DocumentException::generationError('Parameter "fileName" is missing'),
        ];

        yield 'upload non static document' => [
            true,
            new Request(),
            false,
            DocumentException::generationError('This document is dynamically generated and cannot be overwritten'),
        ];

        yield 'upload with existed media' => [
            true,
            new Request(),
            true,
            DocumentException::generationError('Document already exists'),
        ];
    }

    public function testInvoiceWithComment(): void
    {
        $comment = 'this is a comment';
        $operation = new DocumentGenerateOperation($this->orderId, PdfRenderer::FILE_EXTENSION, ['documentComment' => $comment]);

        $documentStruct = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();

        static::assertNotNull($documentStruct);
        static::assertTrue(Uuid::isValid($documentStruct->getId()));

        $criteria = new Criteria([$documentStruct->getId()]);
        $criteria->addAssociation('documentType')
            ->addAssociation('documentMediaFile');

        $document = $this->documentRepository
            ->search($criteria, $this->context)->getEntities()
            ->get($documentStruct->getId());

        static::assertNotNull($document);
        static::assertSame($this->orderId, $document->getOrderId());

        $config = DocumentConfigurationFactory::createConfiguration($document->getConfig());

        static::assertNotNull($config->getDocumentDate());
        static::assertSame($comment, $config->getDocumentComment());
        static::assertNotNull($config->getDocumentNumber());

        static::assertNotNull($document->getDocumentType());
        static::assertNotSame(Defaults::LIVE_VERSION, $document->getOrderVersionId(), 'Document should refer to a versioned order');
        static::assertSame(InvoiceRenderer::TYPE, $document->getDocumentType()->getTechnicalName());
        static::assertNotNull($document->getDocumentMediaFile());
        static::assertSame(PdfRenderer::FILE_EXTENSION, $document->getDocumentMediaFile()->getFileExtension());
    }

    public function testBulkInvoicesUseTheLanguageOfEachOrderAndKeepTheCallerLanguage(): void
    {
        $secondOrderId = $this->persistCart($this->generateDemoCart(lineItemCount: 1));
        $parentId = $this->getDeDeLanguageId();
        $languageId = Uuid::randomHex();
        static::getContainer()->get('language.repository')->create([[
            'id' => $languageId,
            'name' => 'Regional German',
            'parentId' => $parentId,
            'localeId' => $this->getLocaleIdOfSystemLanguage(),
        ]], $this->context);
        static::getContainer()->get('order.repository')->update([
            ['id' => $secondOrderId, 'languageId' => $languageId],
        ], $this->context);
        $this->context->assign(['languageIdChain' => [$parentId, Defaults::LANGUAGE_SYSTEM]]);

        $chains = $this->collectDocumentLanguages();

        $this->documentGenerator->generate(InvoiceRenderer::TYPE, [
            $this->orderId => new DocumentGenerateOperation($this->orderId, static: true),
            $secondOrderId => new DocumentGenerateOperation($secondOrderId, static: true),
        ], $this->context);

        static::assertSame([
            $this->orderId => [Defaults::LANGUAGE_SYSTEM],
            $secondOrderId => [$languageId, $parentId, Defaults::LANGUAGE_SYSTEM],
        ], $chains->getArrayCopy());
        static::assertSame([$parentId, Defaults::LANGUAGE_SYSTEM], $this->context->getLanguageIdChain());
    }

    public function testInvoiceListenerCanSuppressTheCompletionFlow(): void
    {
        $dispatcher = EventHookDispatcher::fromContainer(static::getContainer());
        $dispatcher->on(InvoiceOrdersEvent::class, static function (InvoiceOrdersEvent $event): void {
            $event->getContext()->addState(Context::SKIP_TRIGGER_FLOW);
        });

        $eventContext = null;
        $dispatcher->on(DocumentGeneratedEvent::class, static function (DocumentGeneratedEvent $event) use (&$eventContext): void {
            $eventContext = $event->getContext();
        });

        $this->documentGenerator->generate(InvoiceRenderer::TYPE, [
            $this->orderId => new DocumentGenerateOperation($this->orderId, static: true),
        ], $this->context);

        static::assertNotNull($eventContext);
        static::assertTrue($eventContext->hasState(Context::SKIP_TRIGGER_FLOW));
        static::assertFalse($this->context->hasState(Context::SKIP_TRIGGER_FLOW));
    }

    public function testCancellationUsesTheLanguageOfTheInvoicedOrderVersion(): void
    {
        $invoice = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [
            $this->orderId => new DocumentGenerateOperation($this->orderId),
        ], $this->context)->getSuccess()->first();
        static::assertNotNull($invoice);

        $languageId = $this->getDeDeLanguageId();
        static::getContainer()->get('order.repository')->update([
            ['id' => $this->orderId, 'languageId' => $languageId],
        ], $this->context);
        $this->context->assign(['languageIdChain' => [$languageId, Defaults::LANGUAGE_SYSTEM]]);

        $chains = $this->collectDocumentLanguages();

        $this->documentGenerator->generate(StornoRenderer::TYPE, [
            $this->orderId => new DocumentGenerateOperation($this->orderId, referencedDocumentId: $invoice->getId()),
        ], $this->context);

        static::assertSame([$this->orderId => [Defaults::LANGUAGE_SYSTEM]], $chains->getArrayCopy());
        static::assertSame([$languageId, Defaults::LANGUAGE_SYSTEM], $this->context->getLanguageIdChain());
    }

    public function testCreateStornoBillReferencingInvoice(): void
    {
        $operation = new DocumentGenerateOperation($this->orderId);

        $invoiceStruct = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();

        static::assertNotNull($invoiceStruct);
        static::assertTrue(Uuid::isValid($invoiceStruct->getId()));

        $invoice = $this->documentRepository->search(new Criteria([$invoiceStruct->getId()]), $this->context)->getEntities()->get($invoiceStruct->getId());

        static::assertNotNull($invoice);
        // create a cancellation invoice which references the invoice
        $operation = new DocumentGenerateOperation($this->orderId, PdfRenderer::FILE_EXTENSION, [], $invoice->getId());

        $stornoStruct = $this->documentGenerator->generate(StornoRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();

        static::assertNotNull($stornoStruct);
        static::assertTrue(Uuid::isValid($stornoStruct->getId()));

        $storno = $this->documentRepository->search(new Criteria([$stornoStruct->getId()]), $this->context)->getEntities()->get($stornoStruct->getId());

        static::assertNotNull($storno);
        static::assertSame($invoice->getId(), $storno->getReferencedDocumentId());
        static::assertSame($storno->getOrderVersionId(), $invoice->getOrderVersionId());
    }

    public function testCreateFileIsWrittenInFs(): void
    {
        /** @var FilesystemOperator $fileSystem */
        $fileSystem = static::getContainer()->get('shopware.filesystem.private');
        $document = $this->createDocumentWithFile();

        static::assertNotNull($document->getDocumentMediaFile());
        $filePath = $document->getDocumentMediaFile()->getPath();

        static::assertTrue($fileSystem->has($filePath));
        $fileSystem->delete($filePath);
        static::assertFalse($fileSystem->has($filePath));
    }

    public function testReadDocumentFileWithInvalidDocumentId(): void
    {
        $documentId = Uuid::randomHex();

        $this->expectExceptionObject(DocumentException::documentNotFound($documentId));

        $this->documentGenerator->readDocument($documentId, $this->context);
    }

    public function testReadDocumentFallsBackToV2DocumentFile(): void
    {
        $documentId = Uuid::randomHex();
        $mediaId = static::getContainer()->get(MediaService::class)->saveFile(
            'v2 document content',
            PdfRenderer::FILE_EXTENSION,
            PdfRenderer::FILE_CONTENT_TYPE,
            'v2-invoice',
            $this->context,
            DocumentPersister::MEDIA_FOLDER,
        );

        $this->documentRepository->create([[
            'id' => $documentId,
            'documentTypeId' => $this->documentTypeId,
            'fileType' => PdfRenderer::FILE_EXTENSION,
            'orderId' => $this->orderId,
            'orderVersionId' => Defaults::LIVE_VERSION,
            'config' => ['documentNumber' => 'v2-invoice'],
            'deepLinkCode' => Uuid::randomHex(),
            'static' => true,
        ]], $this->context);

        static::getContainer()->get('document_file.repository')->create([[
            'id' => Uuid::randomHex(),
            'documentId' => $documentId,
            'documentFormat' => PdfRenderer::FILE_EXTENSION,
            'mediaId' => $mediaId,
        ]], $this->context);

        $renderedDocument = $this->documentGenerator->readDocument($documentId, $this->context);

        static::assertNotNull($renderedDocument);
        static::assertSame('v2 document content', $renderedDocument->getContent());
        static::assertSame('v2-invoice.pdf', $renderedDocument->getName());
        static::assertSame(PdfRenderer::FILE_CONTENT_TYPE, $renderedDocument->getContentType());
    }

    public function testReadDocumentFileWithIncorrectDeepLinkCode(): void
    {
        $documentId = Uuid::randomHex();

        /** @var FilesystemOperator $fileSystem */
        $fileSystem = static::getContainer()->get('shopware.filesystem.private');

        $documentTypeRepository = static::getContainer()->get('document_type.repository');

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('technicalName', DeliveryNoteRenderer::TYPE));

        $documentType = $documentTypeRepository->search($criteria, $this->context)->getEntities()->first();

        static::assertNotNull($documentType);
        static::assertInstanceOf(DocumentTypeEntity::class, $documentType);

        $mediaId = Uuid::randomHex();
        $this->documentRepository->create(
            [
                [
                    'id' => $documentId,
                    'documentTypeId' => $documentType->getId(),
                    'fileType' => PdfRenderer::FILE_EXTENSION,
                    'orderId' => $this->orderId,
                    'orderVersionId' => Defaults::LIVE_VERSION,
                    'config' => ['documentNumber' => '1001'],
                    'deepLinkCode' => 'dfr',
                    'static' => true,
                    'documentMediaFile' => [
                        'id' => $mediaId,
                        'mimeType' => 'plain/txt',
                        'fileExtension' => 'txt',
                        'fileName' => 'textFileWithExtension',
                        'fileSize' => 1024,
                        'private' => true,
                        'mediaType' => new BinaryType(),
                        'uploadedAt' => new \DateTime('2011-01-01T15:03:01.012345Z'),
                    ],
                ],
            ],
            $this->context
        );

        $criteria = new Criteria([$documentId]);
        $criteria->addAssociation('documentMediaFile');
        $document = $this->documentRepository->search($criteria, $this->context)->getEntities()->get($documentId);

        static::assertNotNull($document?->getDocumentMediaFile());
        $filePath = $document->getDocumentMediaFile()->getPath();

        $fileSystem->write($filePath, 'test123');

        static::assertTrue($fileSystem->has($filePath));

        $this->expectExceptionObject(DocumentException::documentNotFound($documentId));

        $this->documentGenerator->readDocument($document->getId(), $this->context, 'wrong code');
    }

    public function testConfigurationWithSalesChannelOverride(): void
    {
        $base = $this->getBaseConfig(InvoiceRenderer::TYPE);
        $globalConfig = $base instanceof DocumentBaseConfigEntity ? $base->getConfig() : [];
        $globalConfig['companyName'] = 'Test corp.';
        $globalConfig['displayCompanyAddress'] = true;
        $this->upsertBaseConfig($globalConfig, InvoiceRenderer::TYPE);

        $salesChannelConfig = [
            'companyName' => 'Custom corp.',
            'displayCompanyAddress' => false,
        ];
        $this->upsertBaseConfig($salesChannelConfig, InvoiceRenderer::TYPE, $this->salesChannelContext->getSalesChannelId());

        $operation = new DocumentGenerateOperation($this->orderId);

        $documentId = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();
        static::assertNotNull($documentId);

        $document = $this->documentRepository->search(new Criteria([$documentId->getId()]), Context::createDefaultContext())->getEntities()->first();
        static::assertNotNull($document);

        $expectedConfig = array_merge($globalConfig, $salesChannelConfig);

        $actualConfig = $document->getConfig();
        foreach ($expectedConfig as $key => $value) {
            static::assertArrayHasKey($key, $actualConfig);
            static::assertSame($actualConfig[$key], $value);
        }
    }

    public function testConfigurationWithOverrides(): void
    {
        $cart = $this->generateDemoCart(2);
        $orderId = $this->persistCart($cart);

        $base = $this->getBaseConfig(InvoiceRenderer::TYPE);
        $globalConfig = $base instanceof DocumentBaseConfigEntity ? $base->getConfig() : [];
        $globalConfig['companyName'] = 'Test corp.';
        $globalConfig['displayCompanyAddress'] = true;
        $this->upsertBaseConfig($globalConfig, InvoiceRenderer::TYPE);

        $salesChannelConfig = [
            'companyName' => 'Custom corp.',
            'displayCompanyAddress' => false,
            'pageSize' => 'a5',
        ];
        $this->upsertBaseConfig($salesChannelConfig, InvoiceRenderer::TYPE, $this->salesChannelContext->getSalesChannelId());

        $overrides = [
            'companyName' => 'Override corp.',
            'displayCompanyAddress' => true,
            'fileType' => PdfRenderer::FILE_EXTENSION,
        ];

        $operation = new DocumentGenerateOperation($orderId, PdfRenderer::FILE_EXTENSION, $overrides);

        $documentIdWithOverride = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$orderId => $operation], $this->context)->getSuccess()->first();
        static::assertNotNull($documentIdWithOverride);

        $document = $this->documentRepository->search(new Criteria([$documentIdWithOverride->getId()]), Context::createDefaultContext())->getEntities()->first();
        static::assertNotNull($document);

        $expectedConfig = array_merge($globalConfig, $salesChannelConfig, $overrides);

        $actualConfig = $document->getConfig();
        foreach ($expectedConfig as $key => $value) {
            static::assertArrayHasKey($key, $actualConfig);
            static::assertSame($actualConfig[$key], $value);
        }
    }

    public function testCreateInvoicePdf(): void
    {
        $documentConfiguration = new DocumentConfiguration();
        $documentConfiguration->setDocumentNumber('1001');

        $operation = new DocumentGenerateOperation($this->orderId, PdfRenderer::FILE_EXTENSION, $documentConfiguration->jsonSerialize());

        $documentInvoice = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();

        static::assertNotNull($documentInvoice);
        static::assertTrue(Uuid::isValid($documentInvoice->getId()));

        $criteria = new Criteria([$documentInvoice->getId()]);
        $criteria->addAssociation('documentType')
            ->addAssociation('documentMediaFile');

        $document = $this->documentRepository
            ->search($criteria, $this->context)->getEntities()
            ->get($documentInvoice->getId());

        static::assertNotNull($document);
        static::assertSame($this->orderId, $document->getOrderId());

        // document should refer to a versioned order
        static::assertNotSame(Defaults::LIVE_VERSION, $document->getOrderVersionId());
        static::assertSame($operation->getOrderVersionId(), $document->getOrderVersionId());

        static::assertNotNull($document->getDocumentType());
        static::assertSame(InvoiceRenderer::TYPE, $document->getDocumentType()->getTechnicalName());
        static::assertNotNull($document->getDocumentMediaFile());
        static::assertSame(PdfRenderer::FILE_EXTENSION, $document->getDocumentMediaFile()->getFileExtension());
    }

    public function testGenerateWithInvalidType(): void
    {
        $this->expectExceptionObject(DocumentException::invalidDocumentRenderer('invalid_type'));
        $this->documentGenerator->generate('invalid_type', [], $this->context);
    }

    public function testGenerate(): void
    {
        $orderId = $this->orderId;
        $documentConfiguration = new DocumentConfiguration();
        $documentConfiguration->setDocumentNumber('1001');

        $operationInvoice = new DocumentGenerateOperation($orderId, PdfRenderer::FILE_EXTENSION, $documentConfiguration->jsonSerialize());
        $operationDelivery = new DocumentGenerateOperation($orderId, PdfRenderer::FILE_EXTENSION, $documentConfiguration->jsonSerialize());

        $documentIds = [];
        $invoice = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$orderId => $operationInvoice], $this->context)->getSuccess()->first();

        static::assertNotNull($invoice);
        $documentIds[] = $invoice->getId();

        $delivery = $this->documentGenerator->generate(DeliveryNoteRenderer::TYPE, [$orderId => $operationDelivery], $this->context)->getSuccess()->first();

        static::assertNotNull($delivery);
        $documentIds[] = $delivery->getId();

        static::assertCount(2, $documentIds);

        $criteria = new Criteria($documentIds);
        $criteria->addAssociation('documentType')
            ->addAssociation('documentMediaFile');

        $documents = $this->documentRepository->search($criteria, $this->context)->getEntities();

        static::assertCount(2, $documents);

        $invoiceDoc = $documents->filter(static function (DocumentEntity $doc): bool {
            $type = $doc->getDocumentType();
            static::assertNotNull($type);

            return $type->getTechnicalName() === InvoiceRenderer::TYPE;
        })->first();

        static::assertNotNull($invoiceDoc);
        static::assertSame($orderId, $invoiceDoc->getOrderId());
        static::assertNotNull($invoiceDoc->getDocumentMediaFile());
        static::assertSame(PdfRenderer::FILE_EXTENSION, $invoiceDoc->getDocumentMediaFile()->getFileExtension());

        $deliveryDoc = $documents->filter(static function (DocumentEntity $doc): bool {
            $type = $doc->getDocumentType();
            static::assertNotNull($type);

            return $type->getTechnicalName() === InvoiceRenderer::TYPE;
        })->first();

        static::assertNotNull($deliveryDoc);
        static::assertSame($orderId, $deliveryDoc->getOrderId());
        static::assertNotNull($deliveryDoc->getDocumentMediaFile());
        static::assertSame(PdfRenderer::FILE_EXTENSION, $deliveryDoc->getDocumentMediaFile()->getFileExtension());
    }

    public function testGenerateDuplicatedDocumentNumber(): void
    {
        $documentConfiguration = new DocumentConfiguration();
        $documentConfiguration->setDocumentNumber('1001');

        $operationInvoice = new DocumentGenerateOperation($this->orderId, PdfRenderer::FILE_EXTENSION, $documentConfiguration->jsonSerialize());
        $result = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operationInvoice], $this->context);

        static::assertCount(0, $result->getErrors());
        static::assertNotCount(0, $result->getSuccess()->getElements());

        $result = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operationInvoice], $this->context);
        static::assertCount(0, $result->getSuccess()->getElements());
        static::assertNotCount(0, $result->getErrors());
        static::assertArrayHasKey($this->orderId, $result->getErrors());
        static::assertSame('Document number 1001 has already been allocated for document type "invoice".', $result->getErrors()[$this->orderId]->getMessage());
    }

    public function testCreateInvoiceIsExistingNumberPdf(): void
    {
        $documentInvoiceConfiguration = new DocumentConfiguration();
        $documentInvoiceConfiguration->setDocumentNumber('1002');

        $operation = new DocumentGenerateOperation($this->orderId, PdfRenderer::FILE_EXTENSION, $documentInvoiceConfiguration->jsonSerialize());

        $documentInvoice = $this->documentGenerator->generate(DeliveryNoteRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();

        static::assertNotNull($documentInvoice);
        static::assertTrue(Uuid::isValid($documentInvoice->getId()));

        $criteria = new Criteria([$documentInvoice->getId()]);
        $criteria->addAssociation('documentType');

        $document = $this->documentRepository
            ->search($criteria, $this->context)->getEntities()
            ->get($documentInvoice->getId());

        static::assertNotNull($document);
        static::assertSame($this->orderId, $document->getOrderId());

        $documentInvoiceConfiguration = new DocumentConfiguration();
        $documentInvoiceConfiguration->setDocumentNumber('1002');

        $operation = new DocumentGenerateOperation(
            $this->orderId,
            PdfRenderer::FILE_EXTENSION,
            $documentInvoiceConfiguration->jsonSerialize()
        );

        $errors = $this->documentGenerator->generate(DeliveryNoteRenderer::TYPE, [$this->orderId => $operation], $this->context)->getErrors();
        static::assertNotCount(0, $errors);
        static::assertArrayHasKey($this->orderId, $errors);
        static::assertSame($errors[$this->orderId]->getMessage(), 'Document number 1002 has already been allocated for document type "delivery_note".');
    }

    public function testGenerateStaticDocument(): void
    {
        $operation = new DocumentGenerateOperation($this->orderId, PdfRenderer::FILE_EXTENSION, [], null, true);

        $generatedDocument = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();

        static::assertInstanceOf(DocumentIdStruct::class, $generatedDocument);
        static::assertNull($generatedDocument->getMediaId());
    }

    public function testGenerateNonStaticDocument(): void
    {
        $operation = new DocumentGenerateOperation($this->orderId, PdfRenderer::FILE_EXTENSION, [], null);

        $generatedDocument = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();

        static::assertInstanceOf(DocumentIdStruct::class, $generatedDocument);
        static::assertNotNull($generatedDocument->getMediaId());
    }

    public function testReadNonStaticGeneratedDocument(): void
    {
        $operation = new DocumentGenerateOperation($this->orderId, PdfRenderer::FILE_EXTENSION);

        $invoiceStruct = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();
        static::assertNotNull($invoiceStruct);
        $generatedDocument = $this->documentGenerator->readDocument($invoiceStruct->getId(), $this->context);

        static::assertInstanceOf(RenderedDocument::class, $generatedDocument);
        static::assertSame(PdfRenderer::FILE_CONTENT_TYPE, $generatedDocument->getContentType());

        $document = $this->documentRepository->search(
            new Criteria([$invoiceStruct->getId()]),
            $this->context,
        )->getEntities()->first();

        $mediaId = $document?->getDocumentMediaFileId();
        static::assertNotNull($mediaId);

        $media = $this->context->scope(Context::SYSTEM_SCOPE, static fn (Context $context) => static::getContainer()->get(FileLoader::class)->loadMediaFileStream($mediaId, $context));

        static::assertInstanceOf(StreamInterface::class, $media);
    }

    public function testReadStaticGeneratedDocument(): void
    {
        $operation = new DocumentGenerateOperation($this->orderId, PdfRenderer::FILE_EXTENSION, [], null, true);

        $invoiceStruct = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();
        static::assertNotNull($invoiceStruct);

        $generatedDocument = $this->documentGenerator->readDocument($invoiceStruct->getId(), $this->context);

        static::assertNull($generatedDocument);
    }

    public function testReadNonStaticDocumentWithMissingFile(): void
    {
        $documentId = Uuid::randomHex();

        $this->documentRepository->create([[
            'id' => $documentId,
            'documentTypeId' => $this->documentTypeId,
            'fileType' => PdfRenderer::FILE_EXTENSION,
            'orderId' => $this->orderId,
            'static' => false,
            'documentMediaFileId' => null,
            'config' => [],
            'deepLinkCode' => Random::getAlphanumericString(32),
            'documentA11yMediaFileId' => null,
        ]], $this->context);

        $generatedDocument = $this->documentGenerator->readDocument($documentId, $this->context);

        static::assertInstanceOf(RenderedDocument::class, $generatedDocument);
        static::assertSame(PdfRenderer::FILE_CONTENT_TYPE, $generatedDocument->getContentType());

        $document = $this->documentRepository->search(
            new Criteria([$documentId]),
            $this->context,
        )->getEntities()->first();

        $mediaId = $document?->getDocumentMediaFileId();
        static::assertNotNull($mediaId);

        $media = $this->context->scope(Context::SYSTEM_SCOPE, static fn (Context $context) => static::getContainer()->get(FileLoader::class)->loadMediaFileStream($mediaId, $context));

        static::assertNotNull($media);
    }

    public function testReadDocumentInAFormatItIsNotGeneratedInKeepsItsFile(): void
    {
        $operation = new DocumentGenerateOperation($this->orderId, PdfRenderer::FILE_EXTENSION, ['fileTypes' => [PdfRenderer::FILE_EXTENSION]]);

        $invoiceStruct = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();
        static::assertNotNull($invoiceStruct);
        static::assertNotNull($invoiceStruct->getMediaId());
        static::assertNull($invoiceStruct->getA11yMediaId());

        $htmlDocument = $this->documentGenerator->readDocument($invoiceStruct->getId(), $this->context, $invoiceStruct->getDeepLinkCode(), HtmlRenderer::FILE_EXTENSION);

        static::assertNull($htmlDocument);

        $document = $this->documentRepository->search(new Criteria([$invoiceStruct->getId()]), $this->context)->getEntities()->first();
        static::assertNotNull($document);
        static::assertSame($invoiceStruct->getMediaId(), $document->getDocumentMediaFileId());
        static::assertNull($document->getDocumentA11yMediaFileId());
        static::assertSame($invoiceStruct->getDeepLinkCode(), $document->getDeepLinkCode());

        $pdfDocument = $this->documentGenerator->readDocument($invoiceStruct->getId(), $this->context, $invoiceStruct->getDeepLinkCode(), PdfRenderer::FILE_EXTENSION);

        static::assertInstanceOf(RenderedDocument::class, $pdfDocument);
        static::assertSame(PdfRenderer::FILE_CONTENT_TYPE, $pdfDocument->getContentType());
    }

    public function testReadDocumentGeneratesOnlyTheMissingFile(): void
    {
        $operation = new DocumentGenerateOperation($this->orderId, PdfRenderer::FILE_EXTENSION, ['fileTypes' => [PdfRenderer::FILE_EXTENSION, HtmlRenderer::FILE_EXTENSION]]);

        $invoiceStruct = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();
        static::assertNotNull($invoiceStruct);
        $mediaId = $invoiceStruct->getMediaId();
        static::assertNotNull($mediaId);
        $a11yMediaId = $invoiceStruct->getA11yMediaId();
        static::assertNotNull($a11yMediaId);

        $storedDocument = $this->removePdfAndStoreOutdatedConfig($invoiceStruct, $mediaId);
        $generatedOrderVersionIds = $this->collectGeneratedOrderVersionIds();

        $pdfDocument = $this->documentGenerator->readDocument($invoiceStruct->getId(), $this->context, $invoiceStruct->getDeepLinkCode(), PdfRenderer::FILE_EXTENSION);

        static::assertInstanceOf(RenderedDocument::class, $pdfDocument);
        static::assertSame(PdfRenderer::FILE_CONTENT_TYPE, $pdfDocument->getContentType());

        $document = $this->documentRepository->search(new Criteria([$invoiceStruct->getId()]), $this->context)->getEntities()->first();
        static::assertNotNull($document);
        static::assertNotNull($document->getDocumentMediaFileId());
        static::assertSame($a11yMediaId, $document->getDocumentA11yMediaFileId());
        static::assertSame($invoiceStruct->getDeepLinkCode(), $document->getDeepLinkCode());
        static::assertSame($storedDocument->getOrderVersionId(), $document->getOrderVersionId());
        static::assertSame($storedDocument->getConfig(), $document->getConfig());
        static::assertSame([$document->getOrderVersionId()], $generatedOrderVersionIds->getArrayCopy());
    }

    public function testReadDocumentWithoutAnyStoredFileTakesTheNewOrderVersionAndConfig(): void
    {
        $operation = new DocumentGenerateOperation($this->orderId, PdfRenderer::FILE_EXTENSION, ['fileTypes' => [PdfRenderer::FILE_EXTENSION]]);

        $invoiceStruct = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();
        static::assertNotNull($invoiceStruct);
        $mediaId = $invoiceStruct->getMediaId();
        static::assertNotNull($mediaId);
        static::assertNull($invoiceStruct->getA11yMediaId());

        $storedDocument = $this->removePdfAndStoreOutdatedConfig($invoiceStruct, $mediaId);
        $generatedOrderVersionIds = $this->collectGeneratedOrderVersionIds();

        $pdfDocument = $this->documentGenerator->readDocument($invoiceStruct->getId(), $this->context, $invoiceStruct->getDeepLinkCode(), PdfRenderer::FILE_EXTENSION);

        static::assertInstanceOf(RenderedDocument::class, $pdfDocument);

        $document = $this->documentRepository->search(new Criteria([$invoiceStruct->getId()]), $this->context)->getEntities()->first();
        static::assertNotNull($document);
        static::assertNotNull($document->getDocumentMediaFileId());
        static::assertSame($invoiceStruct->getDeepLinkCode(), $document->getDeepLinkCode());
        static::assertNotSame($storedDocument->getOrderVersionId(), $document->getOrderVersionId());
        static::assertFalse($document->getConfig()['intraCommunityDelivery']);
        static::assertSame([$document->getOrderVersionId()], $generatedOrderVersionIds->getArrayCopy());
    }

    #[DataProvider('readDocumentDataProvider')]
    public function testReadDocument(bool $withMedia, bool $static): void
    {
        $operation = new DocumentGenerateOperation(
            $this->orderId,
            PdfRenderer::FILE_EXTENSION,
            ['fileTypes' => [HtmlRenderer::FILE_EXTENSION, PdfRenderer::FILE_EXTENSION]],
            null,
            $static,
        );

        $invoiceStruct = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();
        static::assertNotNull($invoiceStruct);
        static::assertInstanceOf(DocumentIdStruct::class, $invoiceStruct);
        $documentMediaFileId = $invoiceStruct->getMediaId();

        $documentId = $invoiceStruct->getId();

        if ($static && $withMedia === false) {
            $generatedDocument = $this->documentGenerator->readDocument($invoiceStruct->getId(), $this->context);

            static::assertNull($generatedDocument);

            return;
        }

        $staticFileContent = null;
        if ($static) {
            $staticFileContent = 'this is some content';

            $uploadFileRequest = new Request([
                'extension' => PdfRenderer::FILE_EXTENSION,
                'fileName' => 'test',
            ], [], [], [], [], [
                'HTTP_CONTENT_LENGTH' => \strlen($staticFileContent),
                'HTTP_CONTENT_TYPE' => 'application/pdf',
            ], $staticFileContent);

            $documentMediaFileStruct = $this->documentGenerator->upload($invoiceStruct->getId(), $this->context, $uploadFileRequest);

            $documentMediaFileId = $documentMediaFileStruct->getMediaId();
        }

        static::assertNotNull($documentMediaFileId);

        if ($withMedia === false) {
            $documentA11yMediaFileId = $invoiceStruct->getA11yMediaId();
            static::assertNotNull($documentA11yMediaFileId);

            $criteria = new Criteria([$documentId]);
            $criteria->addAssociation('documentMediaFile')
                ->addAssociation('documentA11yMediaFile');

            $documentRepository = static::getContainer()->get('document.repository');
            $document = $documentRepository->search($criteria, $this->context)->getEntities()->get($documentId);

            static::assertNotNull($document);

            $fileSystem = static::getContainer()->get('shopware.filesystem.private');
            $mediaRepository = static::getContainer()->get('media.repository');

            /** @var MediaCollection $mediaFiles */
            $mediaFiles = $mediaRepository->search(new Criteria([$documentMediaFileId, $documentA11yMediaFileId]), $this->context)->getEntities();
            static::assertNotNull($mediaFiles);

            $media = $mediaFiles->get($documentMediaFileId);
            static::assertInstanceOf(MediaEntity::class, $media);

            $mediaAyy1 = $mediaFiles->get($documentA11yMediaFileId);
            static::assertInstanceOf(MediaEntity::class, $mediaAyy1);

            $filePath = $media->getPath();

            static::assertTrue($fileSystem->has($filePath));
            $fileSystem->delete($filePath);

            $filePathA11y = $mediaAyy1->getPath();

            static::assertTrue($fileSystem->has($filePathA11y));
            $fileSystem->delete($filePathA11y);

            $this->documentRepository->update([[
                'id' => $documentId,
                'documentMediaFileId' => null,
                'documentA11yMediaFileId' => null,
            ]], $this->context);

            $mediaRepository->delete([
                ['id' => $documentMediaFileId],
                ['id' => $documentA11yMediaFileId],
            ], $this->context);
        }

        $generatedDocument = $this->documentGenerator->readDocument($documentId, $this->context);

        static::assertInstanceOf(RenderedDocument::class, $generatedDocument);

        if ($staticFileContent) {
            static::assertSame($staticFileContent, $generatedDocument->getContent());
        }

        $document = $this->documentRepository->search(
            new Criteria([$invoiceStruct->getId()]),
            $this->context,
        )->getEntities()->first();

        static::assertNotNull($document);

        $mediaId = $document->getDocumentMediaFileId();

        static::assertNotNull($mediaId);

        $media = $this->context->scope(Context::SYSTEM_SCOPE, static fn (Context $context) => static::getContainer()->get(FileLoader::class)->loadMediaFileStream($mediaId, $context));

        static::assertNotNull($media);
    }

    public function testGenerateAndKeepOrderVersionId(): void
    {
        $operation = new DocumentGenerateOperation($this->orderId);

        $documentStruct = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();
        static::assertNotNull($documentStruct);
        static::assertTrue(Uuid::isValid($documentStruct->getId()));

        $criteria = new Criteria([$documentStruct->getId()]);
        $criteria->addAssociation('documentType')
            ->addAssociation('documentMediaFile')
            ->addAssociation('documentA11yMediaFile');

        $document = $this->documentRepository
            ->search($criteria, $this->context)->getEntities()
            ->get($documentStruct->getId());
        static::assertNotNull($document);

        $versionContext = $this->context->createWithVersionId($document->getOrderVersionId());
        static::assertSame($versionContext->getVersionId(), $document->getOrderVersionId());

        // Update the document and keep the orderVersionId value intact
        $this->documentRepository->upsert([[
            'id' => $document->getId(),
            'sent' => true,
        ]], $versionContext);

        $document = $this->documentRepository
            ->search($criteria, $this->context)->getEntities()
            ->get($documentStruct->getId());
        static::assertNotNull($document);

        static::assertSame($versionContext->getVersionId(), $document->getOrderVersionId());
    }

    public static function readDocumentDataProvider(): \Generator
    {
        yield 'read static document' => [
            true,
            true,
        ];
        yield 'read non static document with media' => [
            true,
            false,
        ];
        yield 'read non static document without media' => [
            false,
            false,
        ];
    }

    public function testReadDocumentWithCapsMediaFileExtension(): void
    {
        $documentId = Uuid::randomHex();
        $mediaId = Uuid::randomHex();

        $fileSystem = static::getContainer()->get('shopware.filesystem.private');
        $documentType = static::getContainer()
            ->get('document_type.repository')
            ->search(
                (new Criteria())->addFilter(new EqualsFilter('technicalName', InvoiceRenderer::TYPE)),
                $this->context
            )->getEntities()
            ->first();
        static::assertInstanceOf(DocumentTypeEntity::class, $documentType);

        $this->documentRepository->create([[
            'id' => $documentId,
            'documentTypeId' => $documentType->getId(),
            'fileType' => PdfRenderer::FILE_EXTENSION,
            'orderId' => $this->orderId,
            'orderVersionId' => Defaults::LIVE_VERSION,
            'config' => ['documentNumber' => '1001'],
            'deepLinkCode' => 'dfr',
            'static' => true,
            'documentMediaFile' => [
                'id' => $mediaId,
                'mimeType' => 'application/pdf',
                'fileExtension' => 'PDF',
                'fileName' => 'textFileWithExtension',
                'fileSize' => 1024,
                'private' => true,
                'mediaType' => new BinaryType(),
                'uploadedAt' => new \DateTimeImmutable('2011-01-01T15:03:01.012345Z'),
            ],
        ]], $this->context);

        $criteria = (new Criteria([$documentId]))->addAssociation('documentMediaFile');
        $document = $this->documentRepository->search($criteria, $this->context)->getEntities()->get($documentId);
        static::assertNotNull($document?->getDocumentMediaFile());

        $filePath = $document->getDocumentMediaFile()->getPath();
        $fileSystem->write($filePath, 'test123');
        static::assertTrue($fileSystem->has($filePath));

        static::assertNotNull($this->documentGenerator->readDocument($document->getId(), $this->context));
    }

    /**
     * Removes the document's PDF, as a media cleanup would, and stores a config value its next render computes differently.
     */
    private function removePdfAndStoreOutdatedConfig(DocumentIdStruct $invoiceStruct, string $mediaId): DocumentEntity
    {
        $document = $this->documentRepository->search(new Criteria([$invoiceStruct->getId()]), $this->context)->getEntities()->first();
        static::assertNotNull($document);

        $this->documentRepository->update([[
            'id' => $invoiceStruct->getId(),
            'documentMediaFileId' => null,
            'config' => [...$document->getConfig(), 'intraCommunityDelivery' => true],
        ]], $this->context);
        static::getContainer()->get('media.repository')->delete([['id' => $mediaId]], $this->context);

        $document = $this->documentRepository->search(new Criteria([$invoiceStruct->getId()]), $this->context)->getEntities()->first();
        static::assertNotNull($document);

        return $document;
    }

    /**
     * @return \ArrayObject<int, string> the order version id of every DocumentGeneratedEvent dispatched from now on
     */
    private function collectGeneratedOrderVersionIds(): \ArrayObject
    {
        /** @var \ArrayObject<int, string> $orderVersionIds */
        $orderVersionIds = new \ArrayObject();
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            DocumentGeneratedEvent::class,
            static function (DocumentGeneratedEvent $event) use ($orderVersionIds): void {
                $orderVersionIds->append($event->getOrderVersionId());
            },
        );

        return $orderVersionIds;
    }

    /**
     * @return \ArrayObject<string, non-empty-list<string>>
     */
    private function collectDocumentLanguages(): \ArrayObject
    {
        /** @var \ArrayObject<string, non-empty-list<string>> $chains */
        $chains = new \ArrayObject();
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            DocumentGeneratedEvent::class,
            static function (DocumentGeneratedEvent $event) use ($chains): void {
                $chains->offsetSet($event->getOrderId(), $event->getContext()->getLanguageIdChain());
            },
        );

        return $chains;
    }

    private function createDocumentWithFile(): DocumentEntity
    {
        $operation = new DocumentGenerateOperation($this->orderId, PdfRenderer::FILE_EXTENSION);
        $documentStruct = $this->documentGenerator->generate(InvoiceRenderer::TYPE, [$this->orderId => $operation], $this->context)->getSuccess()->first();

        static::assertNotNull($documentStruct);
        static::assertTrue(Uuid::isValid($documentStruct->getId()));

        $criteria = new Criteria([$documentStruct->getId()]);
        $criteria->addAssociation('documentMediaFile')
            ->addAssociation('documentA11yMediaFile')
            ->addAssociation('documentType');

        $document = $this->documentRepository->search($criteria, $this->context)->getEntities()->get($documentStruct->getId());
        static::assertNotNull($document);

        $this->documentGenerator->readDocument($document->getId(), $this->context);

        $document = $this->documentRepository->search($criteria, $this->context)->getEntities()->get($documentStruct->getId());
        static::assertNotNull($document);

        return $document;
    }
}
