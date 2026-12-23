<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\DocumentV2\Controller;

use Shopware\Core\Checkout\DocumentV2\Config\DocumentNumberGenerator;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentV2Exception;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentArchiveGenerator;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentGenerationRequest;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentGenerationRequestResolver;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentGenerator;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentReader;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentUploader;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentUploadRequest;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentUploadRequestResolver;
use Shopware\Core\Checkout\DocumentV2\Type\DocumentTypeRegistry;
use Shopware\Core\Content\Media\Exception\IllegalFileNameException;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Content\Media\Util\PathHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\NumberRange\NumberRangeCollection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @experimental stableVersion:v6.8.0 feature:DOCUMENT_GENERATION_REWORK
 */
#[Package('after-sales')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
final class DocumentV2Controller extends AbstractController
{
    private const DOCUMENT_FILE_ASSOCIATIONS = [
        'documentFiles.media',
        'documentMediaFile',
        'documentA11yMediaFile',
        'documentType',
    ];

    /**
     * @internal
     *
     * @param EntityRepository<DocumentCollection> $documentRepository
     * @param EntityRepository<NumberRangeCollection> $numberRangeRepository
     */
    public function __construct(
        private readonly DocumentGenerator $documentGenerator,
        private readonly DocumentReader $documentReader,
        private readonly DocumentTypeRegistry $documentTypeRegistry,
        private readonly DocumentArchiveGenerator $documentArchiveGenerator,
        private readonly EntityRepository $documentRepository,
        private readonly DocumentUploader $documentUploader,
        private readonly MediaService $mediaService,
        private readonly EntityRepository $numberRangeRepository,
        private readonly Filesystem $filesystem = new Filesystem(),
    ) {
    }

    #[Route(
        path: '/api/_action/order/document-v2/available-types',
        name: 'api.action.order.document-v2.available-types',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['document:read']],
        methods: [Request::METHOD_GET],
    )]
    public function availableTypes(): JsonResponse
    {
        $documentTypes = [];

        foreach ($this->documentTypeRegistry->getTechnicalNames() as $documentType) {
            $entry = [
                'formats' => $this->documentTypeRegistry->getSupportedFormats($documentType),
            ];

            $label = $this->documentTypeRegistry->getAppLabel($documentType);

            if ($label !== []) {
                $entry['label'] = $label;
            }

            $documentTypes[$documentType] = $entry;
        }

        return new JsonResponse([
            'documentTypes' => $documentTypes,
        ]);
    }

    #[Route(
        path: '/api/_action/order/document-v2/create',
        name: 'api.action.order.document-v2.create',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['document:create']],
        methods: [Request::METHOD_POST],
    )]
    public function create(
        #[MapRequestPayload(resolver: DocumentGenerationRequestResolver::class)]
        DocumentGenerationRequest $generationRequest,
        Context $context,
    ): JsonResponse {
        $document = $this->documentGenerator->generate(
            $generationRequest,
            $context,
        );

        return new JsonResponse([
            'deepLinkCode' => $document->getDeepLinkCode(),
            'documentId' => $document->getId(),
            'documentNumber' => $document->getDocumentNumber(),
            'formats' => $generationRequest->requestedFormats,
        ]);
    }

    #[Route(
        path: '/api/_action/order/document-v2/preview',
        name: 'api.action.order.document-v2.preview',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['document:read']],
        methods: [Request::METHOD_POST],
    )]
    public function preview(
        #[MapRequestPayload(resolver: DocumentGenerationRequestResolver::class)]
        DocumentGenerationRequest $generationRequest,
        Context $context,
    ): Response {
        $preview = $this->documentGenerator->preview(
            $generationRequest,
            $context,
        );

        return $this->createResponse(
            $preview->getName(),
            $preview->getContent(),
            $preview->getContentType(),
        );
    }

    #[Route(
        path: '/api/_action/order/document-v2/upload',
        name: 'api.action.order.document-v2.upload',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['document:create']],
        methods: [Request::METHOD_POST],
    )]
    public function upload(
        #[MapRequestPayload(resolver: DocumentUploadRequestResolver::class)]
        DocumentUploadRequest $uploadRequest,
        Request $request,
        Context $context,
    ): JsonResponse {
        $tempFile = $uploadRequest->mediaId === null ? $this->filesystem->tempnam(sys_get_temp_dir(), '') : null;

        try {
            $document = $this->documentUploader->upload(
                $uploadRequest,
                $tempFile !== null ? $this->mediaService->fetchFile($request, $tempFile) : null,
                $context,
            );
        } finally {
            if ($tempFile !== null) {
                $this->filesystem->remove($tempFile);
            }
        }

        return new JsonResponse([
            'documentId' => $document->getId(),
            'deepLinkCode' => $document->getDeepLinkCode(),
            'formats' => [$uploadRequest->format],
        ]);
    }

    #[Route(
        path: '/api/_action/order/document-v2/{documentId}/download/{format}',
        name: 'api.action.order.document-v2.download',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['document:read']],
        methods: [Request::METHOD_GET],
    )]
    public function download(
        string $documentId,
        string $format,
        Context $context,
    ): Response {
        $document = $this->documentReader->read($documentId, $context, format: $format);

        return $this->createResponse(
            $document->getName(),
            $document->getContent(),
            $document->getContentType(),
            HeaderUtils::DISPOSITION_ATTACHMENT,
        );
    }

    #[Route(
        path: '/api/_action/order/document-v2/download-archive',
        name: 'api.action.order.document-v2.download.archive',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['document:read']],
        methods: [Request::METHOD_POST],
    )]
    public function downloadArchive(Request $request, Context $context): Response
    {
        $documentIds = $request->getPayload()->all()['documentIds'] ?? null;

        if (!\is_array($documentIds) || $documentIds === []) {
            throw DocumentV2Exception::invalidRequestParameter('documentIds');
        }

        $documentIds = array_values(array_unique(array_filter($documentIds, \is_string(...))));

        if ($documentIds === []) {
            throw DocumentV2Exception::invalidRequestParameter('documentIds');
        }

        if (\count($documentIds) > DocumentArchiveGenerator::MAX_DOCUMENTS) {
            throw DocumentV2Exception::documentArchiveLimitExceeded(
                \count($documentIds),
                DocumentArchiveGenerator::MAX_DOCUMENTS,
            );
        }

        $documents = $this->loadDocuments($documentIds, $context);

        if ($documents->count() === 0) {
            throw DocumentV2Exception::documentArchiveUnavailable($documentIds);
        }

        $archive = $this->documentArchiveGenerator->archive($documents, $context);

        if ($archive === null) {
            throw DocumentV2Exception::documentArchiveUnavailable($documentIds);
        }

        return $this->createResponse(
            $archive->getName(),
            $archive->getContent(),
            $archive->getContentType(),
            HeaderUtils::DISPOSITION_ATTACHMENT,
        );
    }

    #[Route(
        path: '/api/_action/order/document-v2/number-range-pattern-collisions',
        name: 'api.action.order.document-v2.number-range-pattern-collisions',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['number_range:read']],
        methods: [Request::METHOD_GET],
    )]
    public function numberRangePatternCollisions(Request $request, Context $context): JsonResponse
    {
        $numberRangeTypeId = $request->query->getString('numberRangeTypeId');
        $pattern = $request->query->getString('pattern');
        $numberRangeId = $request->query->getString('numberRangeId') ?: null;

        if (!Uuid::isValid($numberRangeTypeId)) {
            throw DocumentV2Exception::invalidRequestParameter('numberRangeTypeId');
        } elseif ($pattern === '') {
            throw DocumentV2Exception::invalidRequestParameter('pattern');
        } elseif ($numberRangeId !== null && !Uuid::isValid($numberRangeId)) {
            throw DocumentV2Exception::invalidRequestParameter('numberRangeId');
        }

        $criteria = (new Criteria())
            ->setLimit(100)
            ->addFilter(
                new EqualsFilter('typeId', $numberRangeTypeId),
                new EqualsFilter('pattern', $pattern),
                new PrefixFilter('type.technicalName', DocumentNumberGenerator::NUMBER_RANGE_DOCUMENT_TYPE_PREFIX),
            );

        if ($numberRangeId !== null) {
            $criteria->addFilter(new NotEqualsFilter('id', $numberRangeId));
        }

        $collisions = [];
        foreach ($this->numberRangeRepository->search($criteria, $context)->getEntities() as $numberRange) {
            $collisions[] = [
                'id' => $numberRange->getId(),
                'name' => $numberRange->getTranslation('name') ?? $numberRange->getName(),
            ];
        }

        return new JsonResponse(['collisions' => $collisions]);
    }

    /**
     * @param list<string> $documentIds
     */
    private function loadDocuments(array $documentIds, Context $context): DocumentCollection
    {
        $criteria = (new Criteria($documentIds))
            ->addAssociations(self::DOCUMENT_FILE_ASSOCIATIONS)
            ->addAssociation('order');

        return $this->documentRepository->search($criteria, $context)->getEntities();
    }

    private function createResponse(
        string $filename,
        string $content,
        string $contentType,
        string $dispositionType = HeaderUtils::DISPOSITION_INLINE,
    ): Response {
        $response = new Response($content);

        try {
            $filenameFallback = PathHelper::stripNonAsciiAndControlChars($filename, '_');
        } catch (IllegalFileNameException) {
            $filenameFallback = '';
        }

        $disposition = HeaderUtils::makeDisposition(
            $dispositionType,
            $filename,
            $filenameFallback
        );

        $response->headers->set('Content-Type', $contentType);
        $response->headers->set('Content-Disposition', $disposition);

        return $response;
    }
}
