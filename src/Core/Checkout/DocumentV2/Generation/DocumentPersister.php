<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\DocumentV2\Generation;

use Shopware\Core\Checkout\Document\Aggregate\DocumentType\DocumentTypeCollection;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentFile\DocumentFileCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentEntity;
use Shopware\Core\Checkout\DocumentV2\DocumentFormat;
use Shopware\Core\Checkout\DocumentV2\DocumentType;
use Shopware\Core\Checkout\DocumentV2\DocumentV2Exception;
use Shopware\Core\Checkout\DocumentV2\Event\DocumentGeneratedEvent;
use Shopware\Core\Checkout\DocumentV2\Provider\DocumentMetaProvider;
use Shopware\Core\Checkout\DocumentV2\Provider\RenderData\DocumentMetaRenderData;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentUploadRequest;
use Shopware\Core\Checkout\DocumentV2\Struct\ReferencedDocument;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderInput;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderState;
use Shopware\Core\Checkout\DocumentV2\Type\DocumentTypeRegistry;
use Shopware\Core\Content\Media\File\FileNameProvider;
use Shopware\Core\Content\Media\File\MediaFile;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Persists a document and one document_file per requested format, either freshly generated
 * ({@see self::persist()}) or uploaded by a user ({@see self::persistUploaded()}), plus the
 * accessible html version whenever it was rendered as a dependency of a requested format.
 *
 * One document row represents the shared document number and order snapshot, while each
 * requested output format is stored as a separate document_file linked to the same document.
 *
 * Media is written under {@see Context::SYSTEM_SCOPE}.
 *
 * @internal
 */
#[Package('after-sales')]
final readonly class DocumentPersister
{
    final public const MEDIA_FOLDER = 'document';

    /**
     * @param EntityRepository<DocumentCollection> $documentRepository
     * @param EntityRepository<DocumentFileCollection> $documentFileRepository
     * @param EntityRepository<DocumentTypeCollection> $documentTypeRepository
     */
    public function __construct(
        private EntityRepository $documentRepository,
        private EntityRepository $documentFileRepository,
        private EntityRepository $documentTypeRepository,
        private MediaService $mediaService,
        private DocumentTypeRegistry $documentTypeRegistry,
        private FileNameProvider $fileNameProvider,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * @param list<string> $requestedFormats
     *
     * @throws DocumentV2Exception
     */
    public function persist(
        DocumentGenerationRequest $generationRequest,
        RenderInput $input,
        RenderState $state,
        array $requestedFormats,
        ?ReferencedDocument $resolvedReference,
        Context $context,
    ): DocumentEntity {
        $documentId = Uuid::randomHex();

        $this->assertDocumentNumberIsUnique($generationRequest->documentType, $input->documentNumber, $context);

        $persistedFiles = $this->writeMediaFiles(
            $state,
            $this->withAccessibleHtml($requestedFormats, $state),
            $context,
        );

        $meta = $input->requireData(DocumentMetaProvider::KEY, DocumentMetaRenderData::class);
        $documentFiles = [];

        foreach ($persistedFiles as $format => $mediaId) {
            $documentFiles[] = [
                'id' => Uuid::randomHex(),
                'documentId' => $documentId,
                'documentFormat' => $format,
                'mediaId' => $mediaId,
            ];
        }

        return $this->writeDocument(
            [
                'id' => $documentId,
                'orderId' => $generationRequest->orderId,
                'orderVersionId' => $input->order->getVersionId(),
                'documentTypeId' => $this->getDocumentTypeId($generationRequest->documentType, $context), // remove with v6.9.0
                'typeName' => $generationRequest->documentType,
                'documentMediaFileId' => $this->resolvePrimaryMediaId($persistedFiles), // remove with v6.9.0
                'documentA11yMediaFileId' => $persistedFiles[DocumentFormat::HTML->value] ?? null, // remove with v6.9.0
                'referencedDocumentId' => $resolvedReference?->id,
                'deepLinkCode' => Random::getAlphanumericString(32),
                'config' => [
                    'documentNumber' => $input->documentNumber,
                    'displayInCustomerAccount' => $meta->config->displayInCustomerAccount,
                ],
            ],
            $documentFiles,
            $generationRequest->documentType,
            $input->documentNumber,
            $context,
        );
    }

    /**
     * Persists a user-uploaded document, bypassing rendering. The uploaded file, or the referenced media,
     * is used as-is for the single requested format.
     *
     * @throws DocumentV2Exception
     */
    public function persistUploaded(
        DocumentUploadRequest $uploadRequest,
        ?MediaFile $file,
        bool $displayInCustomerAccount,
        Context $context,
    ): DocumentEntity {
        $documentId = Uuid::randomHex();

        if ($uploadRequest->documentNumber !== null) {
            $this->assertDocumentNumberIsUnique($uploadRequest->documentType, $uploadRequest->documentNumber, $context);
        }

        $mediaId = $uploadRequest->mediaId ?? $this->writeUploadedFile($file, $uploadRequest, $context);

        return $this->writeDocument(
            [
                'id' => $documentId,
                'orderId' => $uploadRequest->orderId,
                'orderVersionId' => $uploadRequest->orderVersionId,
                'documentTypeId' => $this->getDocumentTypeId($uploadRequest->documentType, $context),
                'typeName' => $uploadRequest->documentType,
                'documentMediaFileId' => $mediaId,
                'referencedDocumentId' => $uploadRequest->referencedDocumentId,
                'static' => true,
                'deepLinkCode' => Random::getAlphanumericString(32),
                'config' => [
                    // Omit an empty document number so the generated document_number column stays NULL
                    ...($uploadRequest->documentNumber === null ? [] : ['documentNumber' => $uploadRequest->documentNumber]),
                    'displayInCustomerAccount' => $displayInCustomerAccount,
                ],
            ],
            [
                [
                    'id' => Uuid::randomHex(),
                    'documentId' => $documentId,
                    'documentFormat' => $uploadRequest->format,
                    'mediaId' => $mediaId,
                ],
            ],
            $uploadRequest->documentType,
            $uploadRequest->documentNumber ?? '',
            $context,
        );
    }

    /**
     * @throws DocumentV2Exception
     */
    private function assertDocumentNumberIsUnique(string $documentType, string $documentNumber, Context $context): void
    {
        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('documentNumber', $documentNumber))
            ->addFilter(new EqualsFilter('typeName', $documentType))
            ->setLimit(1);

        $exists = $this->documentRepository->searchIds($criteria, $context)->firstId() !== null;

        if ($exists) {
            throw DocumentV2Exception::documentNumberAlreadyExists($documentNumber, $documentType);
        }
    }

    /**
     * @param array<string, mixed> $documentData
     * @param list<array<string, mixed>> $documentFiles
     *
     * @throws DocumentV2Exception
     */
    private function writeDocument(
        array $documentData,
        array $documentFiles,
        string $documentType,
        string $documentNumber,
        Context $context
    ): DocumentEntity {
        $this->documentRepository->create([$documentData], $context);
        $this->documentFileRepository->create($documentFiles, $context);

        $document = $this->documentRepository->search(
            (new Criteria([$documentData['id']]))->addAssociation('documentFiles.media'),
            $context,
        )->getEntities()->first();

        if (!$document instanceof DocumentEntity) {
            throw DocumentV2Exception::documentNotPersisted($documentNumber);
        }

        $this->eventDispatcher->dispatch(new DocumentGeneratedEvent(
            $document->getId(),
            $document->getOrderId(),
            $document->getOrderVersionId(),
            $documentType,
            $documentNumber,
            $context,
        ));

        return $document;
    }

    /**
     * v1 surfaces attach and download the primary file by default, so html is only used when the document has no other file
     *
     * @param array<string, string> $persistedFiles map<format, mediaId>
     *
     * @deprecated tag:v6.9.0 - Will be removed once `document.document_media_file_id` is removed
     */
    private function resolvePrimaryMediaId(array $persistedFiles): ?string
    {
        if (isset($persistedFiles[DocumentFormat::PDF->value])) {
            return $persistedFiles[DocumentFormat::PDF->value];
        }

        $htmlMediaId = $persistedFiles[DocumentFormat::HTML->value] ?? null;

        unset($persistedFiles[DocumentFormat::HTML->value]);

        return array_values($persistedFiles)[0] ?? $htmlMediaId;
    }

    /**
     * html is the document's accessible version, so it is persisted even when it was
     * only rendered as a dependency of a requested format.
     *
     * @param list<string> $requestedFormats
     *
     * @return list<string>
     */
    private function withAccessibleHtml(array $requestedFormats, RenderState $state): array
    {
        if (\in_array(DocumentFormat::HTML->value, $requestedFormats, true) || !$state->has(DocumentFormat::HTML->value)) {
            return $requestedFormats;
        }

        return [...$requestedFormats, DocumentFormat::HTML->value];
    }

    /**
     * @param list<string> $requestedFormats
     *
     * @return array<string, string> map<format, mediaId>
     */
    private function writeMediaFiles(RenderState $state, array $requestedFormats, Context $context): array
    {
        $persisted = [];

        foreach ($requestedFormats as $format) {
            $result = $state->require($format);

            $persisted[$format] = $context->scope(
                Context::SYSTEM_SCOPE,
                function (Context $scoped) use ($result): string {
                    $fileName = $this->fileNameProvider->provide(
                        $result->fileName,
                        $result->fileExtension,
                        null,
                        $scoped,
                    );

                    return $this->mediaService->saveFile(
                        $result->content,
                        $result->fileExtension,
                        $result->mimeType,
                        $fileName,
                        $scoped,
                        self::MEDIA_FOLDER,
                    );
                },
            );
        }

        return $persisted;
    }

    /**
     * @throws DocumentV2Exception
     */
    private function writeUploadedFile(?MediaFile $file, DocumentUploadRequest $uploadRequest, Context $context): string
    {
        if ($file === null) {
            throw DocumentV2Exception::invalidRequestParameter('mediaId');
        }

        $fileName = $uploadRequest->fileName ?? $uploadRequest->documentNumber ?? Uuid::randomHex();

        return $context->scope(
            Context::SYSTEM_SCOPE,
            fn (Context $scoped): string => $this->mediaService->saveMediaFile(
                $file,
                $this->fileNameProvider->provide($fileName, $file->getFileExtension(), null, $scoped),
                $scoped,
                self::MEDIA_FOLDER,
            ),
        );
    }

    /**
     * @throws DocumentV2Exception
     *
     * @deprecated tag:v6.9.0 - Will be removed once `document.document_type_id` is removed
     */
    private function getDocumentTypeId(string $documentType, Context $context): string
    {
        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('technicalName', $documentType))
            ->setLimit(1);

        $id = $this->documentTypeRepository->searchIds($criteria, $context)->firstId();

        if ($id !== null) {
            return $id;
        }

        if (!$this->documentTypeRegistry->supports($documentType)) {
            throw DocumentV2Exception::invalidDocumentType($documentType);
        }

        $sentinelId = $this->documentTypeRepository->searchIds(
            (new Criteria())->addFilter(new EqualsFilter('technicalName', DocumentType::APP_PROVIDED->value))->setLimit(1),
            $context,
        )->firstId();

        if ($sentinelId === null) {
            throw DocumentV2Exception::invalidDocumentType($documentType);
        }

        return $sentinelId;
    }
}
