<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Document\Service;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Document\DocumentException;
use Shopware\Core\Checkout\Document\DocumentGenerationResult;
use Shopware\Core\Checkout\Document\FileGenerator\FileTypes;
use Shopware\Core\Checkout\Document\Renderer\AbstractDocumentRenderer;
use Shopware\Core\Checkout\Document\Renderer\DocumentRendererConfig;
use Shopware\Core\Checkout\Document\Renderer\DocumentRendererRegistry;
use Shopware\Core\Checkout\Document\Renderer\InvoiceRenderer;
use Shopware\Core\Checkout\Document\Renderer\RendererResult;
use Shopware\Core\Checkout\Document\Renderer\ZugferdEmbeddedRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdRenderer;
use Shopware\Core\Checkout\Document\Service\AbstractDocumentTypeRenderer;
use Shopware\Core\Checkout\Document\Service\DocumentFileRendererRegistry;
use Shopware\Core\Checkout\Document\Service\DocumentGenerator;
use Shopware\Core\Checkout\Document\Service\HtmlRenderer;
use Shopware\Core\Checkout\Document\Service\PdfRenderer;
use Shopware\Core\Checkout\Document\Struct\DocumentGenerateOperation;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentFile\DocumentFileCollection;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentFile\DocumentFileEntity;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentEntity;
use Shopware\Core\Checkout\DocumentV2\Event\DocumentGeneratedEvent;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentFileResolver;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderedDocument;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\TestOrder\TestOrderDocumentNumberGenerator;
use Shopware\Core\Content\Media\File\MediaFile;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(DocumentGenerator::class)]
class DocumentGeneratorTest extends TestCase
{
    public function testReadDocumentFallsBackToV2FileWhenLegacyFileIsUnavailable(): void
    {
        $v2Media = new MediaEntity();
        $v2Media->setId(Uuid::randomHex());
        $v2Media->setFileName('invoice-v2');
        $v2Media->setFileExtension(PdfRenderer::FILE_EXTENSION);
        $v2Media->setMimeType(PdfRenderer::FILE_CONTENT_TYPE);

        $documentFile = new DocumentFileEntity();
        $documentFile->setId(Uuid::randomHex());
        $documentFile->setDocumentFormat(PdfRenderer::FILE_EXTENSION);
        $documentFile->setMedia($v2Media);

        $document = new DocumentEntity();
        $document->setId(Uuid::randomHex());
        $document->setStatic(true);
        $document->setOrderId(Uuid::randomHex());
        $document->setConfig([]);
        $document->setDocumentFiles(new DocumentFileCollection([$documentFile]));

        $documentRepository = new StaticEntityRepository([
            new EntitySearchResult(
                'document',
                1,
                new DocumentCollection([$document]),
                null,
                new Criteria(),
                Context::createDefaultContext(),
            ),
        ]);

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->expects($this->once())
            ->method('loadFile')
            ->with($v2Media->getId(), static::isInstanceOf(Context::class))
            ->willReturn('v2 pdf content');

        $generator = new DocumentGenerator(
            new DocumentRendererRegistry([]),
            static::createStub(DocumentFileRendererRegistry::class),
            $mediaService,
            $documentRepository,
            static::createStub(Connection::class),
            new NativeClock(),
            $this->createDocumentFileResolver(),
            static::createStub(EventDispatcherInterface::class),
            new StaticEntityRepository([new OrderCollection()]),
            static::createStub(TestOrderDocumentNumberGenerator::class),
        );

        $renderedDocument = $generator->readDocument($document->getId(), Context::createDefaultContext());

        static::assertNotNull($renderedDocument);
        static::assertSame('v2 pdf content', $renderedDocument->getContent());
        static::assertSame('invoice-v2.pdf', $renderedDocument->getName());
        static::assertSame(PdfRenderer::FILE_EXTENSION, $renderedDocument->getFileExtension());
        static::assertSame(PdfRenderer::FILE_CONTENT_TYPE, $renderedDocument->getContentType());
        static::assertStringNotContainsString('.pdf.pdf', $renderedDocument->getName());
    }

    public function testReadDocumentDoesNotRegenerateV2DocumentWhenRequestedFormatIsUnavailable(): void
    {
        $v2Media = new MediaEntity();
        $v2Media->setId(Uuid::randomHex());
        $v2Media->setFileName('invoice-v2');
        $v2Media->setFileExtension(HtmlRenderer::FILE_EXTENSION);
        $v2Media->setMimeType(HtmlRenderer::FILE_CONTENT_TYPE);

        $documentFile = new DocumentFileEntity();
        $documentFile->setId(Uuid::randomHex());
        $documentFile->setDocumentFormat(HtmlRenderer::FILE_EXTENSION);
        $documentFile->setMedia($v2Media);

        $document = new DocumentEntity();
        $document->setId(Uuid::randomHex());
        $document->setStatic(false);
        $document->setOrderId(Uuid::randomHex());
        $document->setConfig([]);
        $document->setTypeName(InvoiceRenderer::TYPE);
        $document->setDocumentFiles(new DocumentFileCollection([$documentFile]));

        $documentRepository = new StaticEntityRepository([
            new EntitySearchResult(
                'document',
                1,
                new DocumentCollection([$document]),
                null,
                new Criteria(),
                Context::createDefaultContext(),
            ),
        ]);

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->expects($this->never())->method('loadFile');
        $mediaService->expects($this->never())->method('saveFile');

        $renderer = $this->createMock(AbstractDocumentRenderer::class);
        $renderer->expects($this->never())->method('supports');
        $renderer->expects($this->never())->method('render');

        $generator = new DocumentGenerator(
            new DocumentRendererRegistry([$renderer]),
            static::createStub(DocumentFileRendererRegistry::class),
            $mediaService,
            $documentRepository,
            static::createStub(Connection::class),
            new NativeClock(),
            $this->createDocumentFileResolver(),
            static::createStub(EventDispatcherInterface::class),
            new StaticEntityRepository([new OrderCollection()]),
            static::createStub(TestOrderDocumentNumberGenerator::class),
        );

        static::assertNull($generator->readDocument($document->getId(), Context::createDefaultContext()));
    }

    #[DataProvider('readDataProvider')]
    public function testReadDocument(string $fileType, RenderedDocument $resultRenderer, \Closure $expectClosure): void
    {
        $media = new MediaEntity();
        $media->setId(Uuid::randomHex());
        $media->setFileExtension(PdfRenderer::FILE_EXTENSION);
        $media->setMimeType(PdfRenderer::FILE_CONTENT_TYPE);

        $mediaA11y = new MediaEntity();
        $mediaA11y->setId(Uuid::randomHex());
        $mediaA11y->setFileExtension(HtmlRenderer::FILE_EXTENSION);
        $mediaA11y->setMimeType(HtmlRenderer::FILE_CONTENT_TYPE);

        $document = new DocumentEntity();
        $document->setId(Uuid::randomHex());
        $document->setStatic(false);
        $document->setOrderId(Uuid::randomHex());
        $document->setConfig([]);
        $document->setTypeName('invoice');
        $document->setDocumentMediaFileId($media->getId());
        $document->setDocumentMediaFile($media);
        $document->setDocumentA11yMediaFileId($mediaA11y->getId());
        $document->setDocumentA11yMediaFile($mediaA11y);

        $context = Context::createDefaultContext();

        $resultRenderer->setContent('html');

        $result = new RendererResult();
        $result->addSuccess('orderId', $resultRenderer);

        $mockRenderer = static::createStub(AbstractDocumentRenderer::class);
        $registry = new DocumentRendererRegistry([$mockRenderer]);

        $mediaService = static::createStub(MediaService::class);
        $mediaService->method('saveFile')->willReturnOnConsecutiveCalls(
            $document->getDocumentMediaFileId(),
            $document->getDocumentA11yMediaFileId(),
        );

        $documentRepository = new StaticEntityRepository([
            new EntitySearchResult(
                'document',
                1,
                new DocumentCollection([$document]),
                null,
                new Criteria(),
                $context,
            ),
        ]);

        $generator = new DocumentGenerator(
            $registry,
            static::createStub(DocumentFileRendererRegistry::class),
            $mediaService,
            $documentRepository,
            static::createStub(Connection::class),
            new NativeClock(),
            $this->createDocumentFileResolver(),
            static::createStub(EventDispatcherInterface::class),
            new StaticEntityRepository([new OrderCollection()]),
            static::createStub(TestOrderDocumentNumberGenerator::class),
        );

        try {
            $renderedDocument = $generator->readDocument($document->getId(), $context, 'deepLinkCode', $fileType);
        } catch (DocumentException $e) {
            $expectClosure($e);

            return;
        }

        static::assertNotNull($renderedDocument);
        $expectClosure($renderedDocument);
    }

    public function testReadDocumentAutoDetectsXmlFileTypeWhenNullIsPassed(): void
    {
        $xmlMedia = new MediaEntity();
        $xmlMedia->setId(Uuid::randomHex());
        $xmlMedia->setFileExtension('xml');
        $xmlMedia->setFileName('invoice');
        $xmlMedia->setMimeType('application/xml');

        $document = new DocumentEntity();
        $document->setId(Uuid::randomHex());
        $document->setStatic(false);
        $document->setOrderId(Uuid::randomHex());
        $document->setConfig([]);
        $document->setTypeName('invoice');
        $document->setDocumentMediaFileId($xmlMedia->getId());
        $document->setDocumentMediaFile($xmlMedia);

        $context = Context::createDefaultContext();

        $documentRepository = new StaticEntityRepository([
            new EntitySearchResult(
                'document',
                1,
                new DocumentCollection([$document]),
                null,
                new Criteria(),
                $context,
            ),
        ]);

        $generator = new DocumentGenerator(
            new DocumentRendererRegistry([]),
            static::createStub(DocumentFileRendererRegistry::class),
            static::createStub(MediaService::class),
            $documentRepository,
            static::createStub(Connection::class),
            new NativeClock(),
            $this->createDocumentFileResolver(),
            static::createStub(EventDispatcherInterface::class),
            new StaticEntityRepository([new OrderCollection()]),
            static::createStub(TestOrderDocumentNumberGenerator::class),
        );

        $renderedDocument = $generator->readDocument($document->getId(), $context, '', null);

        static::assertNotNull($renderedDocument);
        static::assertSame('xml', $renderedDocument->getFileExtension());
        static::assertSame('application/xml', $renderedDocument->getContentType());
    }

    public function testPreview(): void
    {
        $operation = new DocumentGenerateOperation(
            'orderId',
            HtmlRenderer::FILE_EXTENSION,
        );

        $context = Context::createDefaultContext();

        $resultRenderer = new RenderedDocument(
            name: 'invoice',
            fileExtension: 'html',
            contentType: 'text/html',
        );
        $resultRenderer->setContent('html');

        $result = new RendererResult();
        $result->addSuccess('orderId', $resultRenderer);

        $mockRenderer = $this->createMock(AbstractDocumentRenderer::class);
        $mockRenderer->method('supports')->willReturn('invoice');
        $mockRenderer
            ->expects($this->once())
            ->method('render')
            ->with(
                ['orderId' => $operation],
                $context,
                static::callback(static fn (DocumentRendererConfig $config): bool => $config->deepLinkCode === 'deepLinkCode')
            )
            ->willReturn($result);

        $mockTypeRenderer = static::createStub(AbstractDocumentTypeRenderer::class);
        $mockTypeRenderer->method('getContentType')->willReturn('text/html');
        $mockTypeRenderer->method('render')->willReturn('html');

        $registry = new DocumentRendererRegistry([$mockRenderer]);

        $documentRepository = new StaticEntityRepository([]);

        $fileRendererRegistry = static::createStub(DocumentFileRendererRegistry::class);

        $generator = new DocumentGenerator(
            $registry,
            $fileRendererRegistry,
            static::createStub(MediaService::class),
            $documentRepository,
            static::createStub(Connection::class),
            new NativeClock(),
            $this->createDocumentFileResolver(),
            static::createStub(EventDispatcherInterface::class),
            new StaticEntityRepository([new OrderCollection()]),
            static::createStub(TestOrderDocumentNumberGenerator::class),
        );

        $document = $generator->preview('invoice', $operation, 'deepLinkCode', $context);

        static::assertSame($document->getContent(), 'html');
        static::assertSame($document->getFileExtension(), 'html');
        static::assertSame($document->getContentType(), 'text/html');
    }

    #[TestWith([InvoiceRenderer::TYPE])]
    #[TestWith([ZugferdRenderer::TYPE])]
    #[TestWith([ZugferdEmbeddedRenderer::TYPE])]
    public function testPreviewSetsReferencedDocumentIdFromInvoiceNumber(string $invoiceType): void
    {
        $orderId = Uuid::randomHex();

        $renderedDocument = new RenderedDocument(name: 'credit_note', fileExtension: 'html', contentType: 'text/html');
        $renderedDocument->setContent('html');
        $rendererResult = new RendererResult();
        $rendererResult->addSuccess($orderId, $renderedDocument);

        $mockRenderer = static::createStub(AbstractDocumentRenderer::class);
        $mockRenderer->method('supports')->willReturn('credit_note');
        $mockRenderer->method('render')->willReturn($rendererResult);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchOne')
            ->willReturnCallback(static function (string $sql, array $params) use ($invoiceType): string {
                static::assertContains($invoiceType, $params['technicalNames'] ?? []);

                return Uuid::randomHex();
            });

        $documentRepository = new StaticEntityRepository([]);

        $generator = new DocumentGenerator(
            new DocumentRendererRegistry([$mockRenderer]),
            static::createStub(DocumentFileRendererRegistry::class),
            static::createStub(MediaService::class),
            $documentRepository,
            $connection,
            new NativeClock(),
            $this->createDocumentFileResolver(),
            static::createStub(EventDispatcherInterface::class),
            new StaticEntityRepository([new OrderCollection()]),
            static::createStub(TestOrderDocumentNumberGenerator::class),
        );

        $operation = new DocumentGenerateOperation($orderId, HtmlRenderer::FILE_EXTENSION, ['custom' => ['invoiceNumber' => 'INV-100']]);

        $generator->preview('credit_note', $operation, 'deepLinkCode', Context::createDefaultContext());
    }

    public function testPreviewErrorThrowsDocumentException(): void
    {
        $operation = new DocumentGenerateOperation(
            'orderId',
            FileTypes::PDF,
            [],
            null,
            false,
            true
        );
        $context = Context::createDefaultContext();

        $result = new RendererResult();
        $result->addError('orderId', new \Exception('Some Error Message.'));

        $mockRenderer = $this->createMock(AbstractDocumentRenderer::class);
        $mockRenderer->method('supports')->willReturn('invoice');
        $mockRenderer
            ->expects($this->once())
            ->method('render')
            ->with(
                ['orderId' => $operation],
                $context,
                static::callback(static fn (DocumentRendererConfig $config): bool => $config->deepLinkCode === 'deepLinkCode')
            )
            ->willReturn($result);

        $registry = new DocumentRendererRegistry([$mockRenderer]);

        $documentRepository = new StaticEntityRepository([]);

        $generator = new DocumentGenerator(
            $registry,
            static::createStub(DocumentFileRendererRegistry::class),
            static::createStub(MediaService::class),
            $documentRepository,
            static::createStub(Connection::class),
            new NativeClock(),
            $this->createDocumentFileResolver(),
            static::createStub(EventDispatcherInterface::class),
            new StaticEntityRepository([new OrderCollection()]),
            static::createStub(TestOrderDocumentNumberGenerator::class),
        );

        $this->expectExceptionObject(DocumentException::generationError('Some Error Message.'));

        $generator->preview('invoice', $operation, 'deepLinkCode', $context);
    }

    /**
     * @param list<string|null> $mediaIds
     * @param array<string, DocumentGenerateOperation> $operations
     */
    #[DataProvider('generateDataProvider')]
    public function testGenerate(string $orderId, ?string $documentTypeId, array $mediaIds, RenderedDocument $resultRenderer, array $operations, \Closure $expectsClosure): void
    {
        $context = Context::createDefaultContext();

        $result = new RendererResult();
        $result->addSuccess($orderId, $resultRenderer);

        $mockRenderer = static::createStub(AbstractDocumentRenderer::class);
        $mockRenderer->method('supports')->willReturn('invoice');
        $mockRenderer
            ->method('render')
            ->willReturn($result);

        $mockTypeRenderer = static::createStub(AbstractDocumentTypeRenderer::class);
        $mockTypeRenderer->method('getContentType')->willReturn('text/html');
        $mockTypeRenderer->method('render')->willReturn('html');

        $registry = new DocumentRendererRegistry([$mockRenderer]);

        $documentRepository = new StaticEntityRepository([]);

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn($documentTypeId);

        $mediaService = static::createStub(MediaService::class);
        $mediaService->method('saveFile')->willReturnOnConsecutiveCalls(
            $mediaIds[0] ?? '',
            $mediaIds[1] ?? '',
        );

        $fileRendererRegistry = static::createStub(DocumentFileRendererRegistry::class);
        $fileRendererRegistry->method('render')->willReturn('content');

        $generator = new DocumentGenerator(
            $registry,
            $fileRendererRegistry,
            $mediaService,
            $documentRepository,
            $connection,
            new NativeClock(),
            $this->createDocumentFileResolver(),
            static::createStub(EventDispatcherInterface::class),
            new StaticEntityRepository([new OrderCollection()]),
            static::createStub(TestOrderDocumentNumberGenerator::class),
        );

        try {
            $document = $generator->generate('invoice', $operations, $context);
        } catch (\Exception $e) {
            $expectsClosure($e);

            return;
        }

        $expectsClosure($document);
    }

    public function testGenerateDispatchesDocumentGeneratedEvent(): void
    {
        $orderId = Uuid::randomHex();
        $orderVersionId = Uuid::randomHex();
        $documentTypeId = Uuid::randomHex();

        $context = Context::createDefaultContext();

        $resultRenderer = new RenderedDocument(name: 'invoice', content: 'test', number: '1000');

        $result = new RendererResult();
        $result->addSuccess($orderId, $resultRenderer);

        $mockRenderer = static::createStub(AbstractDocumentRenderer::class);
        $mockRenderer->method('supports')->willReturn('invoice');
        $mockRenderer->method('render')->willReturn($result);

        $registry = new DocumentRendererRegistry([$mockRenderer]);

        $documentRepository = new StaticEntityRepository([]);

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn($documentTypeId);

        $mediaService = static::createStub(MediaService::class);
        $mediaService->method('saveFile')->willReturn(Uuid::randomHex());

        $fileRendererRegistry = static::createStub(DocumentFileRendererRegistry::class);
        $fileRendererRegistry->method('render')->willReturn('content');

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->once())
            ->method('dispatch')
            ->with(static::isInstanceOf(DocumentGeneratedEvent::class))
            ->willReturnCallback(static function (DocumentGeneratedEvent $event) use ($orderId, $orderVersionId): DocumentGeneratedEvent {
                static::assertSame($orderId, $event->orderId);
                static::assertSame($orderVersionId, $event->orderVersionId);
                static::assertSame('invoice', $event->documentType);
                static::assertSame('1000', $event->documentNumber);

                return $event;
            });

        $generator = new DocumentGenerator(
            $registry,
            $fileRendererRegistry,
            $mediaService,
            $documentRepository,
            $connection,
            new NativeClock(),
            $this->createDocumentFileResolver(),
            $eventDispatcher,
            new StaticEntityRepository([new OrderCollection()]),
            static::createStub(TestOrderDocumentNumberGenerator::class),
        );

        $operation = new DocumentGenerateOperation($orderId, HtmlRenderer::FILE_EXTENSION);
        $operation->setOrderVersionId($orderVersionId);

        $generator->generate('invoice', [$orderId => $operation], $context);
    }

    public function testGenerateGivesTestOrdersWithoutNumberTheirTestNumber(): void
    {
        $testOrder = $this->createTestOrder();
        $liveOrderId = Uuid::randomHex();
        $numberedOrderId = Uuid::randomHex();

        $renderer = $this->createMock(AbstractDocumentRenderer::class);
        $renderer->method('supports')->willReturn('invoice');
        $renderer->expects($this->once())->method('render')->willReturnCallback(
            static function (array $operations) use ($testOrder, $liveOrderId, $numberedOrderId): RendererResult {
                $configs = [];
                foreach ($operations as $orderId => $operation) {
                    static::assertInstanceOf(DocumentGenerateOperation::class, $operation);
                    $configs[$orderId] = $operation->getConfig();
                }

                static::assertSame([
                    $testOrder->getId() => ['documentNumber' => 'TEST-10001'],
                    $liveOrderId => [],
                    $numberedOrderId => ['documentNumber' => '1000'],
                ], $configs);

                return new RendererResult();
            }
        );

        $orderRepository = new StaticEntityRepository([
            static function (Criteria $criteria) use ($testOrder, $liveOrderId): OrderCollection {
                // an operation that brings its number costs no lookup
                static::assertSame([$testOrder->getId(), $liveOrderId], $criteria->getIds());
                static::assertEquals([new EqualsFilter('isTest', true)], $criteria->getFilters());

                return new OrderCollection([$testOrder]);
            },
        ]);

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(Uuid::randomHex());

        $generator = new DocumentGenerator(
            new DocumentRendererRegistry([$renderer]),
            static::createStub(DocumentFileRendererRegistry::class),
            static::createStub(MediaService::class),
            new StaticEntityRepository([]),
            $connection,
            new NativeClock(),
            $this->createDocumentFileResolver(),
            static::createStub(EventDispatcherInterface::class),
            $orderRepository,
            new TestOrderDocumentNumberGenerator(new StaticEntityRepository([new DocumentCollection()])),
        );

        $generator->generate('invoice', [
            $testOrder->getId() => new DocumentGenerateOperation($testOrder->getId(), config: ['documentNumber' => '']),
            $liveOrderId => new DocumentGenerateOperation($liveOrderId),
            $numberedOrderId => new DocumentGenerateOperation($numberedOrderId, config: ['documentNumber' => '1000']),
        ], Context::createDefaultContext());
    }

    public function testPreviewGivesATestOrderItsTestNumber(): void
    {
        $testOrder = $this->createTestOrder();

        $result = new RendererResult();
        $result->addSuccess($testOrder->getId(), new RenderedDocument());

        $renderer = $this->createMock(AbstractDocumentRenderer::class);
        $renderer->method('supports')->willReturn('invoice');
        $renderer->expects($this->once())->method('render')->willReturnCallback(
            static function (array $operations) use ($testOrder, $result): RendererResult {
                $operation = $operations[$testOrder->getId()] ?? null;
                static::assertInstanceOf(DocumentGenerateOperation::class, $operation);
                static::assertSame(['documentNumber' => 'TEST-10001'], $operation->getConfig());

                return $result;
            }
        );

        $generator = new DocumentGenerator(
            new DocumentRendererRegistry([$renderer]),
            static::createStub(DocumentFileRendererRegistry::class),
            static::createStub(MediaService::class),
            new StaticEntityRepository([]),
            static::createStub(Connection::class),
            new NativeClock(),
            $this->createDocumentFileResolver(),
            static::createStub(EventDispatcherInterface::class),
            new StaticEntityRepository([new OrderCollection([$testOrder])]),
            new TestOrderDocumentNumberGenerator(new StaticEntityRepository([new DocumentCollection()])),
        );

        $generator->preview('invoice', new DocumentGenerateOperation($testOrder->getId()), 'deepLinkCode', Context::createDefaultContext());
    }

    public function testGenerateLooksUpNoOrderWhenEveryOperationBringsItsNumber(): void
    {
        $orderId = Uuid::randomHex();

        $renderer = static::createStub(AbstractDocumentRenderer::class);
        $renderer->method('supports')->willReturn('invoice');
        $renderer->method('render')->willReturn(new RendererResult());

        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(Uuid::randomHex());

        $orderRepository = new StaticEntityRepository([]);

        $generator = new DocumentGenerator(
            new DocumentRendererRegistry([$renderer]),
            static::createStub(DocumentFileRendererRegistry::class),
            static::createStub(MediaService::class),
            new StaticEntityRepository([]),
            $connection,
            new NativeClock(),
            $this->createDocumentFileResolver(),
            static::createStub(EventDispatcherInterface::class),
            $orderRepository,
            static::createStub(TestOrderDocumentNumberGenerator::class),
        );

        $generator->generate('invoice', [$orderId => new DocumentGenerateOperation($orderId, config: ['documentNumber' => '1000'])], Context::createDefaultContext());

        static::assertSame([], $orderRepository->searchedCriteria);
    }

    public function testUploadDispatchesDocumentGeneratedEvent(): void
    {
        $documentId = Uuid::randomHex();
        $orderId = Uuid::randomHex();
        $orderVersionId = Uuid::randomHex();
        $mediaId = Uuid::randomHex();

        $document = new DocumentEntity();
        $document->setId($documentId);
        $document->setOrderId($orderId);
        $document->setOrderVersionId($orderVersionId);
        $document->setStatic(true);
        $document->setConfig([]);
        $document->setTypeName('invoice');
        $document->setDeepLinkCode('deepLinkCode');
        $document->setDocumentNumber('1000');

        $context = Context::createDefaultContext();

        $documentRepository = new StaticEntityRepository([
            new EntitySearchResult(
                'document',
                1,
                new DocumentCollection([$document]),
                null,
                new Criteria([$documentId]),
                $context,
            ),
        ]);

        $mediaFile = new MediaFile('invoice.pdf', 'application/pdf', 'pdf', 5);

        $mediaService = static::createStub(MediaService::class);
        $mediaService->method('fetchFile')->willReturn($mediaFile);
        $mediaService->method('saveMediaFile')->willReturn($mediaId);

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->once())
            ->method('dispatch')
            ->with(static::isInstanceOf(DocumentGeneratedEvent::class))
            ->willReturnCallback(static function (DocumentGeneratedEvent $event) use ($documentId, $orderId, $orderVersionId): DocumentGeneratedEvent {
                static::assertSame($documentId, $event->documentId);
                static::assertSame($orderId, $event->orderId);
                static::assertSame($orderVersionId, $event->orderVersionId);
                static::assertSame('invoice', $event->documentType);
                static::assertSame('1000', $event->documentNumber);

                return $event;
            });

        $generator = new DocumentGenerator(
            new DocumentRendererRegistry([]),
            static::createStub(DocumentFileRendererRegistry::class),
            $mediaService,
            $documentRepository,
            static::createStub(Connection::class),
            new NativeClock(),
            $this->createDocumentFileResolver(),
            $eventDispatcher,
            new StaticEntityRepository([new OrderCollection()]),
            static::createStub(TestOrderDocumentNumberGenerator::class),
        );

        $request = new Request(['fileName' => 'invoice'], [], [], [], [], ['HTTP_CONTENT_LENGTH' => '5'], 'hello');

        $generator->upload($documentId, $context, $request);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testUploadRemovesTempFile(bool $saveFails): void
    {
        $documentId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $document = new DocumentEntity();
        $document->setId($documentId);
        $document->setOrderId(Uuid::randomHex());
        $document->setOrderVersionId(Uuid::randomHex());
        $document->setStatic(true);
        $document->setConfig([]);
        $document->setTypeName('invoice');
        $document->setDeepLinkCode('deepLinkCode');

        $documentRepository = new StaticEntityRepository([
            new EntitySearchResult('document', 1, new DocumentCollection([$document]), null, new Criteria([$documentId]), $context),
        ]);

        $tempFile = '/tmp/uploaded-document';
        $tempFileRemoved = false;
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->method('tempnam')->willReturn($tempFile);
        $filesystem->expects($this->once())
            ->method('remove')
            ->with($tempFile)
            ->willReturnCallback(static function () use (&$tempFileRemoved): void {
                $tempFileRemoved = true;
            });

        $mediaService = static::createStub(MediaService::class);
        $mediaService->method('fetchFile')->willReturnCallback(
            static fn (Request $request, ?string $path): MediaFile => new MediaFile((string) $path, 'application/pdf', 'pdf', 5)
        );
        $savedFile = null;
        $tempFileExistedOnSave = false;
        $mediaService->method('saveMediaFile')->willReturnCallback(static function (MediaFile $mediaFile) use ($saveFails, &$savedFile, &$tempFileExistedOnSave, &$tempFileRemoved): string {
            $savedFile = $mediaFile->getFileName();
            $tempFileExistedOnSave = !$tempFileRemoved;

            if ($saveFails) {
                throw new \LogicException('save failed');
            }

            return Uuid::randomHex();
        });

        $generator = new DocumentGenerator(
            new DocumentRendererRegistry([]),
            static::createStub(DocumentFileRendererRegistry::class),
            $mediaService,
            $documentRepository,
            static::createStub(Connection::class),
            new NativeClock(),
            $this->createDocumentFileResolver(),
            static::createStub(EventDispatcherInterface::class),
            new StaticEntityRepository([new OrderCollection()]),
            static::createStub(TestOrderDocumentNumberGenerator::class),
            $filesystem,
        );

        $exception = null;

        try {
            $generator->upload($documentId, $context, new Request(['fileName' => 'invoice'], [], [], [], [], [], 'hello'));
        } catch (\LogicException $exception) {
        }

        static::assertSame($saveFails ? 'save failed' : null, $exception?->getMessage());
        static::assertSame($tempFile, $savedFile);
        static::assertTrue($tempFileExistedOnSave);
        static::assertTrue($tempFileRemoved);
    }

    /**
     * @return iterable<array{0: string, 1: RenderedDocument, 2: \Closure}>
     */
    public static function readDataProvider(): iterable
    {
        yield 'test read document with html format' => [
            HtmlRenderer::FILE_EXTENSION,

            new RenderedDocument(
                name: 'invoice',
                fileExtension: HtmlRenderer::FILE_EXTENSION,
                contentType: HtmlRenderer::FILE_CONTENT_TYPE,
            ),

            static function (RenderedDocument|DocumentException $renderedDocument): void {
                static::assertInstanceOf(RenderedDocument::class, $renderedDocument);

                static::assertSame($renderedDocument->getFileExtension(), HtmlRenderer::FILE_EXTENSION);
                static::assertSame($renderedDocument->getContentType(), HtmlRenderer::FILE_CONTENT_TYPE);
            },
        ];

        yield 'test read document with pdf format' => [
            PdfRenderer::FILE_EXTENSION,

            new RenderedDocument(
                name: 'invoice',
                fileExtension: PdfRenderer::FILE_EXTENSION,
                contentType: PdfRenderer::FILE_CONTENT_TYPE,
            ),

            static function (RenderedDocument|DocumentException $renderedDocument): void {
                static::assertInstanceOf(RenderedDocument::class, $renderedDocument);

                static::assertSame($renderedDocument->getFileExtension(), PdfRenderer::FILE_EXTENSION);
                static::assertSame($renderedDocument->getContentType(), PdfRenderer::FILE_CONTENT_TYPE);
            },
        ];

        yield 'test read document with invalid format' => [
            'xml',

            new RenderedDocument(
                name: 'invoice',
                fileExtension: 'xml',
                contentType: 'application/xml',
            ),

            static function (RenderedDocument|DocumentException $renderedDocument): void {
                static::assertInstanceOf(DocumentException::class, $renderedDocument);

                static::assertSame($renderedDocument->getErrorCode(), DocumentException::DOCUMENT_INVALID_RENDERER_TYPE);
                static::assertSame($renderedDocument->getMessage(), 'Unable to find a document renderer with type "invoice"');
            },
        ];
    }

    /**
     * @return iterable<array{0: string, 1: string|null, 2: list<string|null>, 3: RenderedDocument, 4: array<string, DocumentGenerateOperation>, 5: \Closure}>
     */
    public static function generateDataProvider(): iterable
    {
        $orderId = Uuid::randomHex();
        $documentTypeId = Uuid::randomHex();

        $mediaId = Uuid::randomHex();
        $mediaA11yId = Uuid::randomHex();

        yield 'testGeneratePdfAndHtml' => [
            $orderId,
            $documentTypeId,
            [$mediaId, $mediaA11yId],
            new RenderedDocument(
                name: 'invoice',
                content: 'test'
            ),
            [
                $orderId => new DocumentGenerateOperation(
                    $orderId,
                ),
            ],

            static function (DocumentGenerationResult|DocumentException $result) use ($mediaId, $mediaA11yId): void {
                static::assertInstanceOf(DocumentGenerationResult::class, $result);

                static::assertNotNull($struct = $result->getSuccess()->first());
                static::assertNotNull($struct->getId());
                static::assertNotNull($struct->getMediaId());
                static::assertSame($struct->getMediaId(), $mediaId);
                static::assertNotNull($struct->getA11yMediaId());
                static::assertSame($struct->getA11yMediaId(), $mediaA11yId);
            },
        ];

        yield 'testGenerateOnlyPdf' => [
            $orderId,
            $documentTypeId,
            [$mediaId, null],
            new RenderedDocument(
                name: 'invoice',
                content: 'test',
            ),
            [
                $orderId => new DocumentGenerateOperation(
                    $orderId,
                ),
            ],

            static function (DocumentGenerationResult|DocumentException $result) use ($mediaId): void {
                static::assertInstanceOf(DocumentGenerationResult::class, $result);

                static::assertNotNull($struct = $result->getSuccess()->first());
                static::assertNotNull($struct->getId());
                static::assertNotNull($struct->getMediaId());
                static::assertSame($struct->getMediaId(), $mediaId);
                static::assertSame('', $struct->getA11yMediaId());
            },
        ];

        yield 'testGenerateErrorThrowsInvalidDocumentRenderer' => [
            $orderId,
            null,
            [],
            new RenderedDocument(
                name: 'invoice',
            ),
            [
                $orderId => new DocumentGenerateOperation(
                    $orderId,
                ),
            ],

            static function (DocumentGenerationResult|DocumentException $result): void {
                static::assertInstanceOf(DocumentException::class, $result);
            },
        ];
    }

    private function createDocumentFileResolver(): DocumentFileResolver
    {
        return new DocumentFileResolver();
    }

    private function createTestOrder(): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setOrderNumber('10001');
        $order->setIsTest(true);

        return $order;
    }
}
