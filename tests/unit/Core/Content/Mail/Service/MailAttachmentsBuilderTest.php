<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Mail\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Document\Service\DocumentGenerator;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentFile\DocumentFileCollection;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentFile\DocumentFileEntity;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentEntity;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentMediaGuard;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderedDocument;
use Shopware\Core\Content\Mail\Service\MailAttachmentsBuilder;
use Shopware\Core\Content\MailTemplate\Aggregate\MailTemplateMedia\MailTemplateMediaCollection;
use Shopware\Core\Content\MailTemplate\Aggregate\MailTemplateMedia\MailTemplateMediaEntity;
use Shopware\Core\Content\MailTemplate\MailTemplateEntity;
use Shopware\Core\Content\MailTemplate\Subscriber\MailSendSubscriberConfig;
use Shopware\Core\Content\Media\Aggregate\MediaFolder\MediaFolderCollection;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Content\Shared\MailFlow\DocumentResolver;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(MailAttachmentsBuilder::class)]
#[DisabledFeatures(['v6.9.0.0'])]
class MailAttachmentsBuilderTest extends TestCase
{
    private MediaService&Stub $mediaService;

    /**
     * @var EntityRepository<MediaCollection>&Stub
     */
    private EntityRepository&Stub $mediaRepository;

    private DocumentGenerator&Stub $documentGenerator;

    /**
     * @var EntityRepository<DocumentCollection>&Stub
     */
    private EntityRepository&Stub $documentRepository;

    private LoggerInterface $logger;

    private string $documentFolderId;

    protected function setUp(): void
    {
        $this->mediaService = static::createStub(MediaService::class);
        $this->mediaRepository = static::createStub(EntityRepository::class);
        $this->documentGenerator = static::createStub(DocumentGenerator::class);
        $this->documentRepository = static::createStub(EntityRepository::class);
        $this->logger = new NullLogger();
        $this->documentFolderId = Uuid::randomHex();
    }

    public function testBuildTemplateMediaAttachments(): void
    {
        $context = Context::createDefaultContext();
        $mailTemplate = new MailTemplateEntity();
        $extension = new MailSendSubscriberConfig(false);

        $mediaA = new MailTemplateMediaEntity();
        $mediaA->setId(Uuid::randomHex());
        $mediaA->setMedia(new MediaEntity());
        $mediaA->setLanguageId($context->getLanguageId());
        $mediaB = new MailTemplateMediaEntity();
        $mediaB->setId(Uuid::randomHex());
        $mediaC = new MailTemplateMediaEntity();
        $mediaC->setId(Uuid::randomHex());
        $mediaC->setMedia(new MediaEntity());
        $mediaC->setLanguageId($context->getLanguageId());

        $mailTemplate->setMedia(new MailTemplateMediaCollection([$mediaA, $mediaB, $mediaC]));

        $mediaService = $this->createMock(MediaService::class);
        $mediaService
            ->expects($this->exactly(2))
            ->method('getAttachment')
            ->willReturnOnConsecutiveCalls(
                [
                    'content' => 'foo',
                    'fileName' => 'foo',
                    'mimeType' => 'foo',
                ],
                [
                    'content' => 'bar',
                    'fileName' => 'bar',
                    'mimeType' => 'bar',
                ]
            );
        $this->mediaService = $mediaService;

        $attachments = $this->createBuilder()->buildAttachments($context, $mailTemplate, $extension, [], Uuid::randomHex());

        static::assertSame(
            [
                [
                    'content' => 'foo',
                    'fileName' => 'foo',
                    'mimeType' => 'foo',
                ],
                [
                    'content' => 'bar',
                    'fileName' => 'bar',
                    'mimeType' => 'bar',
                ],
            ],
            $attachments
        );
    }

    public function testBuildTemplateDocumentAttachments(): void
    {
        $context = Context::createDefaultContext();
        $mailTemplate = new MailTemplateEntity();
        $idA = Uuid::randomHex();
        $idB = Uuid::randomHex();
        $idC = Uuid::randomHex();
        $idD = Uuid::randomHex();
        $idE = Uuid::randomHex();
        $idF = Uuid::randomHex();
        $extension = new MailSendSubscriberConfig(false, [$idA, $idB], [$idE, $idF]);
        $eventConfig = ['documentTypeIds' => [$idA, $idB]];
        $orderId = Uuid::randomHex();

        $document = new RenderedDocument();
        $document->setContent('');
        $documentGenerator = $this->createMock(DocumentGenerator::class);
        $documentGenerator
            ->expects($this->exactly(4))
            ->method('readDocument')
            ->willReturn($document);
        $this->documentGenerator = $documentGenerator;

        $createDocument = static function (string $id, ?string $typeId = null): DocumentEntity {
            // legacy documents carry no document_files, so each one falls back to the legacy media file
            $document = new DocumentEntity();
            $document->setId($id);
            $document->setDocumentTypeId($typeId ?? Uuid::randomHex());

            return $document;
        };

        $typeFoo = Uuid::randomHex();
        $typeBar = Uuid::randomHex();

        // sorted ascending, so the last document of each type is the latest one
        $documentsOfOrder = new DocumentCollection([
            $createDocument(Uuid::randomHex(), $typeFoo),
            $createDocument(Uuid::randomHex(), $typeBar),
            $createDocument($idC, $typeFoo),
            $createDocument($idD, $typeBar),
        ]);

        $attachableDocuments = new DocumentCollection(array_map($createDocument, [$idA, $idB, $idC, $idD]));

        $documentRepository = $this->createMock(EntityRepository::class);
        $documentRepository
            ->expects($this->exactly(2))
            ->method('search')
            ->willReturnCallback(static function (Criteria $criteria, Context $context) use ($documentsOfOrder, $attachableDocuments): EntitySearchResult {
                $documents = $criteria->getTitle() === 'send-mail::latest-documents-by-type' ? $documentsOfOrder : $attachableDocuments;

                return new EntitySearchResult('document', $documents->count(), $documents, null, $criteria, $context);
            });
        $this->documentRepository = $documentRepository;

        $criteria = new Criteria($extension->getMediaIds());
        $criteria->setTitle('send-mail::load-media');
        $entities = array_map(static function (string $id): MediaEntity {
            $media = new MediaEntity();
            $media->setId($id);

            return $media;
        }, $extension->getMediaIds());

        $mediaRepository = $this->createMock(EntityRepository::class);
        $mediaRepository
            ->expects($this->once())
            ->method('search')
            ->with($criteria, $context)
            ->willReturn(new EntitySearchResult('media', 2, new MediaCollection($entities), null, $criteria, $context));
        $this->mediaRepository = $mediaRepository;

        $mediaService = $this->createMock(MediaService::class);
        $mediaService
            ->expects($this->exactly(2))
            ->method('getAttachment')
            ->willReturnOnConsecutiveCalls(
                [
                    'content' => '',
                    'fileName' => '',
                    'mimeType' => 'application/pdf',
                    'id' => $idE,
                ],
                [
                    'content' => '',
                    'fileName' => '',
                    'mimeType' => 'application/pdf',
                    'id' => $idF,
                ]
            );
        $this->mediaService = $mediaService;

        $attachments = $this->createBuilder()->buildAttachments($context, $mailTemplate, $extension, $eventConfig, $orderId);

        static::assertEquals(
            [
                [
                    'content' => '',
                    'fileName' => '',
                    'mimeType' => 'application/pdf',
                    'id' => $idA,
                    'documentId' => $idA,
                ],
                [
                    'content' => '',
                    'fileName' => '',
                    'mimeType' => 'application/pdf',
                    'id' => $idB,
                    'documentId' => $idB,
                ],
                [
                    'content' => '',
                    'fileName' => '',
                    'mimeType' => 'application/pdf',
                    'id' => $idC,
                    'documentId' => $idC,
                ],
                [
                    'content' => '',
                    'fileName' => '',
                    'mimeType' => 'application/pdf',
                    'id' => $idD,
                    'documentId' => $idD,
                ],
                [
                    'content' => '',
                    'fileName' => '',
                    'mimeType' => 'application/pdf',
                    'id' => $idE,
                ],
                [
                    'content' => '',
                    'fileName' => '',
                    'mimeType' => 'application/pdf',
                    'id' => $idF,
                ],
            ],
            $attachments
        );
    }

    public function testBuildTemplateDocumentAttachmentsForXmlDocument(): void
    {
        $context = Context::createDefaultContext();
        $mailTemplate = new MailTemplateEntity();
        $xmlDocId = Uuid::randomHex();
        $extension = new MailSendSubscriberConfig(false, [$xmlDocId]);

        $document = new RenderedDocument();
        $document->setContent('<?xml version="1.0"?>');
        $document->setName('invoice.xml');
        $document->setContentType('application/xml');

        $documentGenerator = $this->createMock(DocumentGenerator::class);
        $documentGenerator
            ->expects($this->once())
            ->method('readDocument')
            ->with($xmlDocId, $context, '', null)
            ->willReturn($document);
        $this->documentGenerator = $documentGenerator;

        // A document generated before document_v2 has no document_files, so buildDocumentAttachments()
        // falls back to the legacy DocumentGenerator::readDocument() for it.
        $documentEntity = new DocumentEntity();
        $documentEntity->setId($xmlDocId);

        $criteria = (new Criteria([$xmlDocId]))->addAssociation('documentFiles.media');
        $criteria->setTitle('send-mail::load-document-files');

        $documentRepository = $this->createMock(EntityRepository::class);
        $documentRepository
            ->expects($this->once())
            ->method('search')
            ->with($criteria, $context)
            ->willReturn(new EntitySearchResult('document', 1, new DocumentCollection([$documentEntity]), null, $criteria, $context));
        $this->documentRepository = $documentRepository;

        $mediaRepository = $this->createMock(EntityRepository::class);
        $mediaRepository
            ->expects($this->never())
            ->method('search');
        $this->mediaRepository = $mediaRepository;

        $attachments = $this->createBuilder()->buildAttachments($context, $mailTemplate, $extension, [], null);

        static::assertCount(1, $attachments);
        $attachment = $attachments[0];
        static::assertArrayHasKey('id', $attachment);
        static::assertArrayHasKey('documentId', $attachment);
        static::assertSame($xmlDocId, $attachment['id']);
        static::assertSame($xmlDocId, $attachment['documentId']);
        static::assertSame('<?xml version="1.0"?>', $attachment['content']);
        static::assertSame('invoice.xml', $attachment['fileName']);
        static::assertSame('application/xml', $attachment['mimeType']);
    }

    public function testBuildTemplateDocumentAttachmentsForPreResolvedDocumentV2Id(): void
    {
        $context = Context::createDefaultContext();
        $mailTemplate = new MailTemplateEntity();
        $documentId = Uuid::randomHex();
        $extension = new MailSendSubscriberConfig(false, [$documentId]);

        $pdfMedia = new MediaEntity();
        $pdfMedia->setId(Uuid::randomHex());
        $pdfMedia->setFileName('invoice');
        $pdfMedia->setFileExtension('pdf');
        $pdfMedia->setMimeType('application/pdf');

        $pdfFile = new DocumentFileEntity();
        $pdfFile->setId(Uuid::randomHex());
        $pdfFile->setDocumentId($documentId);
        $pdfFile->setMediaId($pdfMedia->getId());
        $pdfFile->setDocumentFormat('pdf');
        $pdfFile->setMedia($pdfMedia);

        $htmlFile = $this->createHtmlDocumentFile($documentId);

        $document = new DocumentEntity();
        $document->setId($documentId);
        $document->setDocumentFiles(new DocumentFileCollection([$pdfFile, $htmlFile]));

        $criteria = (new Criteria([$documentId]))->addAssociation('documentFiles.media');
        $criteria->setTitle('send-mail::load-document-files');

        $documentRepository = $this->createMock(EntityRepository::class);
        $documentRepository
            ->expects($this->once())
            ->method('search')
            ->with($criteria, $context)
            ->willReturn(new EntitySearchResult('document', 1, new DocumentCollection([$document]), null, $criteria, $context));
        $this->documentRepository = $documentRepository;

        $mediaService = $this->createMock(MediaService::class);
        $mediaService
            ->expects($this->once())
            ->method('loadFile')
            ->with($pdfMedia->getId(), $context)
            ->willReturn('pdf-content');
        $this->mediaService = $mediaService;

        $documentGenerator = $this->createMock(DocumentGenerator::class);
        $documentGenerator->expects($this->never())->method('readDocument');
        $this->documentGenerator = $documentGenerator;

        $attachments = $this->createBuilder()->buildAttachments($context, $mailTemplate, $extension, [], null);

        static::assertCount(1, $attachments);
        static::assertArrayHasKey('id', $attachments[0]);
        static::assertArrayHasKey('documentId', $attachments[0]);
        static::assertSame($pdfFile->getId(), $attachments[0]['id']);
        static::assertSame($documentId, $attachments[0]['documentId']);
        static::assertSame('pdf-content', $attachments[0]['content']);
    }

    public function testBuildTemplateDocumentAttachmentsAttachesPrivateMediaOfTheDocumentFolder(): void
    {
        $context = Context::createDefaultContext();
        $documentId = Uuid::randomHex();
        $pdfFile = $this->createPdfDocumentFile($documentId, private: true, mediaFolderId: $this->documentFolderId);

        $this->documentRepository = $this->createDocumentRepository($documentId, $pdfFile, $context);

        $mediaService = $this->createMock(MediaService::class);
        $mediaService
            ->expects($this->once())
            ->method('loadFile')
            ->with($pdfFile->getMediaId(), $context)
            ->willReturn('pdf-content');
        $this->mediaService = $mediaService;

        $attachments = $this->createBuilder()->buildAttachments(
            $context,
            new MailTemplateEntity(),
            new MailSendSubscriberConfig(false, [$documentId]),
            [],
            null,
        );

        static::assertCount(1, $attachments);
        static::assertSame('pdf-content', $attachments[0]['content']);
    }

    public function testBuildTemplateDocumentAttachmentsSkipsAndLogsPrivateMediaOutsideTheDocumentFolder(): void
    {
        $context = Context::createDefaultContext();
        $documentId = Uuid::randomHex();
        $pdfFile = $this->createPdfDocumentFile($documentId, private: true, mediaFolderId: Uuid::randomHex());

        $this->documentRepository = $this->createDocumentRepository($documentId, $pdfFile, $context);

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->expects($this->never())->method('loadFile');
        $this->mediaService = $mediaService;

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('warning')
            ->with(
                static::anything(),
                [
                    'documentId' => $documentId,
                    'documentFileId' => $pdfFile->getId(),
                    'mediaId' => $pdfFile->getMediaId(),
                ],
            );
        $this->logger = $logger;

        $attachments = $this->createBuilder()->buildAttachments(
            $context,
            new MailTemplateEntity(),
            new MailSendSubscriberConfig(false, [$documentId]),
            [],
            null,
        );

        static::assertSame([], $attachments);
    }

    public function testBuildTemplateDocumentAttachmentsWithRequestedFileFormats(): void
    {
        $context = Context::createDefaultContext();
        $mailTemplate = new MailTemplateEntity();
        $documentId = Uuid::randomHex();
        $orderId = Uuid::randomHex();
        $extension = new MailSendSubscriberConfig(false);
        $eventConfig = [
            'documentType' => 'invoice',
            'fileFormats' => ['pdf'],
        ];

        $pdfMedia = new MediaEntity();
        $pdfMedia->setId(Uuid::randomHex());
        $pdfMedia->setFileName('invoice');
        $pdfMedia->setFileExtension('pdf');
        $pdfMedia->setMimeType('application/pdf');

        $pdfFile = new DocumentFileEntity();
        $pdfFile->setId(Uuid::randomHex());
        $pdfFile->setDocumentId($documentId);
        $pdfFile->setMediaId($pdfMedia->getId());
        $pdfFile->setDocumentFormat('pdf');
        $pdfFile->setMedia($pdfMedia);

        $xmlMedia = new MediaEntity();
        $xmlMedia->setId(Uuid::randomHex());
        $xmlMedia->setFileName('invoice');
        $xmlMedia->setFileExtension('xml');
        $xmlMedia->setMimeType('application/xml');

        $xmlFile = new DocumentFileEntity();
        $xmlFile->setId(Uuid::randomHex());
        $xmlFile->setDocumentId($documentId);
        $xmlFile->setMediaId($xmlMedia->getId());
        $xmlFile->setDocumentFormat('zugferd_xml');
        $xmlFile->setMedia($xmlMedia);

        $document = new DocumentEntity();
        $document->setId($documentId);
        $document->setDocumentFiles(new DocumentFileCollection([$pdfFile, $xmlFile]));

        $criteria = (new Criteria([$documentId]))->addAssociation('documentFiles.media');
        $criteria->setTitle('send-mail::load-document-files');

        $documentRepository = $this->createMock(EntityRepository::class);
        $documentRepository
            ->expects($this->once())
            ->method('searchIds')
            ->willReturn(IdSearchResult::fromIds([$documentId], new Criteria(), $context));
        $documentRepository
            ->expects($this->once())
            ->method('search')
            ->with($criteria, $context)
            ->willReturn(new EntitySearchResult('document', 1, new DocumentCollection([$document]), null, $criteria, $context));
        $this->documentRepository = $documentRepository;

        $mediaService = $this->createMock(MediaService::class);
        $mediaService
            ->expects($this->once())
            ->method('loadFile')
            ->with($pdfMedia->getId(), $context)
            ->willReturn('pdf-content');
        $this->mediaService = $mediaService;

        $attachments = $this->createBuilder()->buildAttachments($context, $mailTemplate, $extension, $eventConfig, $orderId);

        static::assertCount(1, $attachments);
        static::assertArrayHasKey('id', $attachments[0]);
        static::assertArrayHasKey('documentId', $attachments[0]);
        static::assertSame($pdfFile->getId(), $attachments[0]['id']);
        static::assertSame($documentId, $attachments[0]['documentId']);
        static::assertSame('pdf-content', $attachments[0]['content']);
        static::assertSame('invoice.pdf', $attachments[0]['fileName']);
        static::assertSame('application/pdf', $attachments[0]['mimeType']);
    }

    public function testBuildTemplateDocumentAttachmentsLogsOriginalSelectionAndGeneratedHtml(): void
    {
        $context = Context::createDefaultContext();
        $mailTemplate = new MailTemplateEntity();
        $documentId = Uuid::randomHex();
        $orderId = Uuid::randomHex();
        $extension = new MailSendSubscriberConfig(false);
        $eventConfig = [
            'documentType' => 'invoice',
            'fileFormats' => ['pdf', 'html'],
        ];

        $htmlFile = $this->createHtmlDocumentFile($documentId);

        $document = new DocumentEntity();
        $document->setId($documentId);
        $document->setDocumentFiles(new DocumentFileCollection([$htmlFile]));

        $criteria = (new Criteria([$documentId]))->addAssociation('documentFiles.media');
        $criteria->setTitle('send-mail::load-document-files');

        $documentRepository = $this->createMock(EntityRepository::class);
        $documentRepository
            ->expects($this->once())
            ->method('searchIds')
            ->willReturn(IdSearchResult::fromIds([$documentId], new Criteria(), $context));
        $documentRepository
            ->expects($this->once())
            ->method('search')
            ->with($criteria, $context)
            ->willReturn(new EntitySearchResult('document', 1, new DocumentCollection([$document]), null, $criteria, $context));
        $this->documentRepository = $documentRepository;

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->expects($this->never())->method('loadFile');
        $this->mediaService = $mediaService;

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('warning')
            ->with(
                static::anything(),
                static::callback(static function (array $logContext) use ($documentId): bool {
                    static::assertSame($documentId, $logContext['documentId']);
                    static::assertSame(['pdf', 'html'], $logContext['requestedFormats']);
                    static::assertSame(['html'], $logContext['availableFormats']);

                    return true;
                })
            );
        $this->logger = $logger;

        $attachments = $this->createBuilder()->buildAttachments($context, $mailTemplate, $extension, $eventConfig, $orderId);

        static::assertSame([], $attachments);
    }

    public function testBuildTemplateDocumentAttachmentsLogsWhenRequestedFormatIsUnavailable(): void
    {
        $context = Context::createDefaultContext();
        $mailTemplate = new MailTemplateEntity();
        $documentId = Uuid::randomHex();
        $orderId = Uuid::randomHex();
        $extension = new MailSendSubscriberConfig(false);
        $eventConfig = [
            'documentType' => 'invoice',
            'fileFormats' => ['pdf'],
        ];

        $xmlMedia = new MediaEntity();
        $xmlMedia->setId(Uuid::randomHex());
        $xmlMedia->setFileName('invoice');
        $xmlMedia->setFileExtension('xml');
        $xmlMedia->setMimeType('application/xml');

        $xmlFile = new DocumentFileEntity();
        $xmlFile->setId(Uuid::randomHex());
        $xmlFile->setDocumentId($documentId);
        $xmlFile->setMediaId($xmlMedia->getId());
        $xmlFile->setDocumentFormat('zugferd_xml');
        $xmlFile->setMedia($xmlMedia);

        $htmlFile = $this->createHtmlDocumentFile($documentId);

        $document = new DocumentEntity();
        $document->setId($documentId);
        $document->setDocumentFiles(new DocumentFileCollection([$xmlFile, $htmlFile]));

        $criteria = (new Criteria([$documentId]))->addAssociation('documentFiles.media');
        $criteria->setTitle('send-mail::load-document-files');

        $documentRepository = $this->createMock(EntityRepository::class);
        $documentRepository
            ->expects($this->once())
            ->method('searchIds')
            ->willReturn(IdSearchResult::fromIds([$documentId], new Criteria(), $context));
        $documentRepository
            ->expects($this->once())
            ->method('search')
            ->with($criteria, $context)
            ->willReturn(new EntitySearchResult('document', 1, new DocumentCollection([$document]), null, $criteria, $context));
        $this->documentRepository = $documentRepository;

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->expects($this->never())->method('loadFile');
        $this->mediaService = $mediaService;

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('warning')
            ->with(
                static::anything(),
                static::callback(static function (array $logContext) use ($documentId): bool {
                    static::assertSame($documentId, $logContext['documentId']);
                    static::assertSame(['pdf'], $logContext['requestedFormats']);
                    static::assertSame(['zugferd_xml', 'html'], $logContext['availableFormats']);

                    return true;
                })
            );
        $this->logger = $logger;

        $attachments = $this->createBuilder()->buildAttachments($context, $mailTemplate, $extension, $eventConfig, $orderId);

        static::assertSame([], $attachments);
    }

    public function testBuildTemplateDocumentAttachmentsWithoutRequestedFileFormatsAttachesEveryFormatExceptHtml(): void
    {
        $context = Context::createDefaultContext();
        $mailTemplate = new MailTemplateEntity();
        $documentId = Uuid::randomHex();
        $orderId = Uuid::randomHex();
        $extension = new MailSendSubscriberConfig(false);
        $eventConfig = ['documentType' => 'invoice'];

        $pdfMedia = new MediaEntity();
        $pdfMedia->setId(Uuid::randomHex());
        $pdfMedia->setFileName('invoice');
        $pdfMedia->setFileExtension('pdf');
        $pdfMedia->setMimeType('application/pdf');

        $pdfFile = new DocumentFileEntity();
        $pdfFile->setId(Uuid::randomHex());
        $pdfFile->setDocumentId($documentId);
        $pdfFile->setMediaId($pdfMedia->getId());
        $pdfFile->setDocumentFormat('pdf');
        $pdfFile->setMedia($pdfMedia);

        $xmlMedia = new MediaEntity();
        $xmlMedia->setId(Uuid::randomHex());
        $xmlMedia->setFileName('invoice');
        $xmlMedia->setFileExtension('xml');
        $xmlMedia->setMimeType('application/xml');

        $xmlFile = new DocumentFileEntity();
        $xmlFile->setId(Uuid::randomHex());
        $xmlFile->setDocumentId($documentId);
        $xmlFile->setMediaId($xmlMedia->getId());
        $xmlFile->setDocumentFormat('zugferd_xml');
        $xmlFile->setMedia($xmlMedia);

        $htmlFile = $this->createHtmlDocumentFile($documentId);

        $document = new DocumentEntity();
        $document->setId($documentId);
        $document->setDocumentFiles(new DocumentFileCollection([$pdfFile, $xmlFile, $htmlFile]));

        $criteria = (new Criteria([$documentId]))->addAssociation('documentFiles.media');
        $criteria->setTitle('send-mail::load-document-files');

        $documentRepository = $this->createMock(EntityRepository::class);
        $documentRepository
            ->expects($this->once())
            ->method('searchIds')
            ->willReturn(IdSearchResult::fromIds([$documentId], new Criteria(), $context));
        $documentRepository
            ->expects($this->once())
            ->method('search')
            ->with($criteria, $context)
            ->willReturn(new EntitySearchResult('document', 1, new DocumentCollection([$document]), null, $criteria, $context));
        $this->documentRepository = $documentRepository;

        $mediaService = $this->createMock(MediaService::class);
        $mediaService
            ->expects($this->exactly(2))
            ->method('loadFile')
            ->willReturnOnConsecutiveCalls('pdf-content', 'xml-content');
        $this->mediaService = $mediaService;

        $attachments = $this->createBuilder()->buildAttachments($context, $mailTemplate, $extension, $eventConfig, $orderId);

        static::assertCount(2, $attachments);
        static::assertArrayHasKey('id', $attachments[0]);
        static::assertArrayHasKey('id', $attachments[1]);
        static::assertSame($pdfFile->getId(), $attachments[0]['id']);
        static::assertSame('pdf-content', $attachments[0]['content']);
        static::assertSame($xmlFile->getId(), $attachments[1]['id']);
        static::assertSame('xml-content', $attachments[1]['content']);
    }

    public function testBuildTemplateDocumentAttachmentsWithHtmlOnlySelectionAttachesNothingWithoutWarning(): void
    {
        $context = Context::createDefaultContext();
        $mailTemplate = new MailTemplateEntity();
        $documentId = Uuid::randomHex();
        $orderId = Uuid::randomHex();
        $extension = new MailSendSubscriberConfig(false);
        $eventConfig = [
            'documentType' => 'invoice',
            'fileFormats' => ['html'],
        ];

        $pdfMedia = new MediaEntity();
        $pdfMedia->setId(Uuid::randomHex());
        $pdfMedia->setFileName('invoice');
        $pdfMedia->setFileExtension('pdf');
        $pdfMedia->setMimeType('application/pdf');

        $pdfFile = new DocumentFileEntity();
        $pdfFile->setId(Uuid::randomHex());
        $pdfFile->setDocumentId($documentId);
        $pdfFile->setMediaId($pdfMedia->getId());
        $pdfFile->setDocumentFormat('pdf');
        $pdfFile->setMedia($pdfMedia);

        $htmlFile = $this->createHtmlDocumentFile($documentId);

        $document = new DocumentEntity();
        $document->setId($documentId);
        $document->setDocumentFiles(new DocumentFileCollection([$pdfFile, $htmlFile]));

        $documentRepository = $this->createMock(EntityRepository::class);
        $documentRepository
            ->expects($this->once())
            ->method('searchIds')
            ->willReturn(IdSearchResult::fromIds([$documentId], new Criteria(), $context));
        $documentRepository
            ->method('search')
            ->willReturn(new EntitySearchResult('document', 1, new DocumentCollection([$document]), null, new Criteria(), $context));
        $this->documentRepository = $documentRepository;

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->expects($this->never())->method('loadFile');
        $this->mediaService = $mediaService;

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $this->logger = $logger;

        $attachments = $this->createBuilder()->buildAttachments($context, $mailTemplate, $extension, $eventConfig, $orderId);

        static::assertSame([], $attachments);
    }

    public function testBuildTemplateDocumentAttachmentsWithHtmlAndPdfSelectionAttachesOnlyPdf(): void
    {
        $context = Context::createDefaultContext();
        $mailTemplate = new MailTemplateEntity();
        $documentId = Uuid::randomHex();
        $orderId = Uuid::randomHex();
        $extension = new MailSendSubscriberConfig(false);
        $eventConfig = [
            'documentType' => 'invoice',
            'fileFormats' => ['pdf', 'html'],
        ];

        $pdfMedia = new MediaEntity();
        $pdfMedia->setId(Uuid::randomHex());
        $pdfMedia->setFileName('invoice');
        $pdfMedia->setFileExtension('pdf');
        $pdfMedia->setMimeType('application/pdf');

        $pdfFile = new DocumentFileEntity();
        $pdfFile->setId(Uuid::randomHex());
        $pdfFile->setDocumentId($documentId);
        $pdfFile->setMediaId($pdfMedia->getId());
        $pdfFile->setDocumentFormat('pdf');
        $pdfFile->setMedia($pdfMedia);

        $htmlFile = $this->createHtmlDocumentFile($documentId);

        $document = new DocumentEntity();
        $document->setId($documentId);
        $document->setDocumentFiles(new DocumentFileCollection([$pdfFile, $htmlFile]));

        $documentRepository = $this->createMock(EntityRepository::class);
        $documentRepository
            ->expects($this->once())
            ->method('searchIds')
            ->willReturn(IdSearchResult::fromIds([$documentId], new Criteria(), $context));
        $documentRepository
            ->method('search')
            ->willReturn(new EntitySearchResult('document', 1, new DocumentCollection([$document]), null, new Criteria(), $context));
        $this->documentRepository = $documentRepository;

        $mediaService = $this->createMock(MediaService::class);
        $mediaService
            ->expects($this->once())
            ->method('loadFile')
            ->with($pdfMedia->getId(), $context)
            ->willReturn('pdf-content');
        $this->mediaService = $mediaService;

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $this->logger = $logger;

        $attachments = $this->createBuilder()->buildAttachments($context, $mailTemplate, $extension, $eventConfig, $orderId);

        static::assertCount(1, $attachments);
        static::assertArrayHasKey('id', $attachments[0]);
        static::assertSame($pdfFile->getId(), $attachments[0]['id']);
        static::assertSame('pdf-content', $attachments[0]['content']);
    }

    public function testBuildTemplateDocumentAttachmentsLogsWhenOnlyTheAccessibleHtmlWasGenerated(): void
    {
        $context = Context::createDefaultContext();
        $mailTemplate = new MailTemplateEntity();
        $documentId = Uuid::randomHex();

        // pre-resolved document ids carry no requested formats, so nothing can be reported as missing
        $extension = new MailSendSubscriberConfig(false, [$documentId]);

        $document = new DocumentEntity();
        $document->setId($documentId);
        $document->setDocumentFiles(new DocumentFileCollection([$this->createHtmlDocumentFile($documentId)]));

        $documentRepository = $this->createMock(EntityRepository::class);
        $documentRepository
            ->expects($this->once())
            ->method('search')
            ->willReturnCallback(static fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult(
                'document',
                1,
                new DocumentCollection([$document]),
                null,
                $criteria,
                $context,
            ));
        $this->documentRepository = $documentRepository;

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->expects($this->never())->method('loadFile');
        $this->mediaService = $mediaService;

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('warning')
            ->with(
                static::anything(),
                static::callback(static function (array $logContext) use ($documentId): bool {
                    static::assertSame($documentId, $logContext['documentId']);
                    static::assertSame([], $logContext['requestedFormats']);
                    static::assertSame(['html'], $logContext['availableFormats']);

                    return true;
                })
            );
        $this->logger = $logger;

        $attachments = $this->createBuilder()->buildAttachments($context, $mailTemplate, $extension, [], Uuid::randomHex());

        static::assertSame([], $attachments);
    }

    public function testBuildTemplateDocumentAttachmentsDoesNotLogForADocumentWithoutFiles(): void
    {
        $context = Context::createDefaultContext();
        $mailTemplate = new MailTemplateEntity();
        $documentId = Uuid::randomHex();

        $document = new DocumentEntity();
        $document->setId($documentId);
        $document->setDocumentFiles(new DocumentFileCollection([]));

        $documentGenerator = static::createStub(DocumentGenerator::class);
        $documentGenerator->method('readDocument')->willReturn(null);
        $this->documentGenerator = $documentGenerator;

        $documentRepository = static::createStub(EntityRepository::class);
        $documentRepository
            ->method('search')
            ->willReturnCallback(static fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult(
                'document',
                1,
                new DocumentCollection([$document]),
                null,
                $criteria,
                $context,
            ));
        $this->documentRepository = $documentRepository;

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $this->logger = $logger;

        $attachments = $this->createBuilder()->buildAttachments(
            $context,
            $mailTemplate,
            new MailSendSubscriberConfig(false, [$documentId]),
            [],
            Uuid::randomHex(),
        );

        static::assertSame([], $attachments);
    }

    private function createPdfDocumentFile(string $documentId, bool $private, string $mediaFolderId): DocumentFileEntity
    {
        $pdfMedia = new MediaEntity();
        $pdfMedia->setId(Uuid::randomHex());
        $pdfMedia->setFileName('invoice');
        $pdfMedia->setFileExtension('pdf');
        $pdfMedia->setMimeType('application/pdf');
        $pdfMedia->setPrivate($private);
        $pdfMedia->setMediaFolderId($mediaFolderId);

        $pdfFile = new DocumentFileEntity();
        $pdfFile->setId(Uuid::randomHex());
        $pdfFile->setDocumentId($documentId);
        $pdfFile->setMediaId($pdfMedia->getId());
        $pdfFile->setDocumentFormat('pdf');
        $pdfFile->setMedia($pdfMedia);

        return $pdfFile;
    }

    /**
     * @return EntityRepository<DocumentCollection>&Stub
     */
    private function createDocumentRepository(string $documentId, DocumentFileEntity $documentFile, Context $context): EntityRepository&Stub
    {
        $document = new DocumentEntity();
        $document->setId($documentId);
        $document->setDocumentFiles(new DocumentFileCollection([$documentFile]));

        $criteria = (new Criteria([$documentId]))->addAssociation('documentFiles.media');
        $criteria->setTitle('send-mail::load-document-files');

        $documentRepository = static::createStub(EntityRepository::class);
        $documentRepository
            ->method('search')
            ->willReturn(new EntitySearchResult('document', 1, new DocumentCollection([$document]), null, $criteria, $context));

        return $documentRepository;
    }

    private function createHtmlDocumentFile(string $documentId): DocumentFileEntity
    {
        $htmlMedia = new MediaEntity();
        $htmlMedia->setId(Uuid::randomHex());
        $htmlMedia->setFileName('invoice');
        $htmlMedia->setFileExtension('html');
        $htmlMedia->setMimeType('text/html');

        $htmlFile = new DocumentFileEntity();
        $htmlFile->setId(Uuid::randomHex());
        $htmlFile->setDocumentId($documentId);
        $htmlFile->setMediaId($htmlMedia->getId());
        $htmlFile->setDocumentFormat('html');
        $htmlFile->setMedia($htmlMedia);

        return $htmlFile;
    }

    private function createBuilder(): MailAttachmentsBuilder
    {
        return new MailAttachmentsBuilder(
            $this->mediaService,
            $this->mediaRepository,
            $this->documentGenerator,
            $this->documentRepository,
            $this->logger,
            new DocumentResolver($this->documentRepository),
            new DocumentMediaGuard(StaticEntityRepository::of(MediaFolderCollection::class, [[$this->documentFolderId]])),
        );
    }
}
