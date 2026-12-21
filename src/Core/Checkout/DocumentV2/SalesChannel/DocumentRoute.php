<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\DocumentV2\SalesChannel;

use Shopware\Core\Checkout\Customer\Service\EmailIdnConverter;
use Shopware\Core\Checkout\Customer\Service\GuestAuthenticator;
use Shopware\Core\Checkout\Document\DocumentException;
use Shopware\Core\Checkout\Document\Renderer\ZugferdRenderer;
use Shopware\Core\Checkout\Document\Service\AbstractDocumentTypeRenderer;
use Shopware\Core\Checkout\Document\Service\DocumentGenerator;
use Shopware\Core\Checkout\Document\Service\PdfRenderer;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentDefinition;
use Shopware\Core\Checkout\DocumentV2\DocumentEntity;
use Shopware\Core\Checkout\DocumentV2\Extension\DocumentRouteExtension;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentReader;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderedDocument;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Media\Exception\IllegalFileNameException;
use Shopware\Core\Content\Media\Util\PathHelper;
use Shopware\Core\Framework\Adapter\Request\RequestParamHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Deprecation\BCChange\ClassMoved;
use Shopware\Core\Framework\Deprecation\BCChange\VisibilityChange;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Framework\RateLimiter\Exception\RateLimitExceededException;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\RateLimiter\RateLimitKey;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Package('after-sales')]
#[ClassMoved(version: 'v6.9.0', previousClassName: 'Shopware\Core\Checkout\Document\SalesChannel\DocumentRoute')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID]])]
final class DocumentRoute extends AbstractDocumentRoute
{
    public const ACCEPT_WILDCARD = '*/*';

    /**
     * @internal
     *
     * @param EntityRepository<DocumentCollection> $documentRepository
     * @param AbstractDocumentTypeRenderer[] $renderers
     */
    public function __construct(
        private readonly DocumentGenerator $documentGenerator,
        private readonly DocumentReader $documentReader,
        private readonly EntityRepository $documentRepository,
        private readonly RateLimiter $rateLimiter,
        private readonly GuestAuthenticator $guestAuthenticator,
        private readonly iterable $renderers,
        private readonly ExtensionDispatcher $extensions,
    ) {
    }

    public function getDecorated(): AbstractDocumentRoute
    {
        throw new DecorationPatternException(self::class);
    }

    #[Route(
        path: '/store-api/document/download/{documentId}/{deepLinkCode}',
        name: 'store-api.document.download',
        methods: [Request::METHOD_GET, Request::METHOD_POST],
        defaults: [PlatformRequest::ATTRIBUTE_ENTITY => DocumentDefinition::ENTITY_NAME]
    )]
    public function download(
        string $documentId,
        Request $request,
        SalesChannelContext $context,
        string $deepLinkCode = '',
        ?string $fileType = null,
        ?string $format = null,
    ): Response {
        return $this->extensions->publish(
            name: DocumentRouteExtension::NAME,
            extension: new DocumentRouteExtension($documentId, $request, $context, $deepLinkCode, $fileType, $format),
            function: $this->_download(...),
        );
    }

    /**
     * @return list<string>
     */
    #[VisibilityChange(version: 'v6.8.0', newVisibility: 'private', description: 'Only download() negotiates the file type.')]
    public function resolveRequest(Request $request, ?string $fileType): array
    {
        $supportedTypesMapping = $this->getSupportedFileTypes();

        /*
         * handle param fileType
         */
        if ($fileType !== null) {
            if (!Feature::isActive('v6.8.0.0')) {
                return [$fileType];
            }

            if (!isset($supportedTypesMapping[$fileType])) {
                throw DocumentException::documentFileTypeNotSupported($fileType);
            }

            return [$fileType];
        }

        /*
         * handle Accept header
         */
        $this->registerFileTypes($supportedTypesMapping, $request);

        $requestedTypesMapping = $this->getRequestedFileTypes($request);

        $supportedRequestedFormats = array_filter(
            $requestedTypesMapping,
            static fn (string $fileType): bool => isset($supportedTypesMapping[$fileType]),
            \ARRAY_FILTER_USE_KEY
        );

        if ($supportedRequestedFormats === []) {
            throw DocumentException::documentAcceptHeaderMimeTypesNotSupported(
                array_values($requestedTypesMapping),
                array_values($supportedTypesMapping)
            );
        }

        return array_keys($supportedRequestedFormats);
    }

    private function _download(
        string $documentId,
        Request $request,
        SalesChannelContext $context,
        string $deepLinkCode,
        ?string $fileType,
        ?string $format,
    ): Response {
        $documentEntity = $this->checkAuth($documentId, $deepLinkCode, $request, $context);

        $download = $request->query->getBoolean('download');

        $documentFiles = $documentEntity->getDocumentFiles();
        $isDocumentV2 = $documentFiles !== null && $documentFiles->count() > 0;

        if ($isDocumentV2 && $format === null && $request->query->has('format')) {
            $format = $request->query->getString('format');
        }

        if (!$isDocumentV2) {
            $fileTypes = $this->resolveRequest($request, $fileType);

            $document = $this->readDocument(
                $documentId,
                $context->getContext(),
                $deepLinkCode,
                $fileTypes,
            );

            if ($document === null) {
                if (!Feature::isActive('v6.8.0.0')) {
                    /*
                     * this response code needs to be removed also in the api-schema-docs:
                     * src/Core/Framework/Api/ApiDefinition/Generator/Schema/StoreApi/paths/document.json
                     */
                    return new JsonResponse(null, Response::HTTP_NO_CONTENT);
                }

                throw DocumentException::documentFileTypeUnavailable(
                    $documentId,
                    $fileTypes
                );
            }

            return $this->createResponse(
                $document->getName(),
                $document->getContent(),
                $download,
                $document->getContentType()
            );
        }

        $document = $this->documentReader->read($documentId, $context->getContext(), $deepLinkCode, $format);

        return $this->createResponse(
            $document->getName(),
            $document->getContent(),
            $download,
            $document->getContentType()
        );
    }

    private function createResponse(string $filename, string $content, bool $forceDownload, string $contentType): Response
    {
        $response = new Response($content);

        try {
            $filenameFallback = PathHelper::stripNonAsciiAndControlChars($filename, '_');
        } catch (IllegalFileNameException) {
            $filenameFallback = '';
        }

        $disposition = HeaderUtils::makeDisposition(
            $forceDownload ? HeaderUtils::DISPOSITION_ATTACHMENT : HeaderUtils::DISPOSITION_INLINE,
            $filename,
            // only printable ascii
            $filenameFallback
        );

        $response->headers->set('Content-Type', $contentType);
        $response->headers->set('Content-Disposition', $disposition);

        return $response;
    }

    private function checkAuth(string $documentId, string $deepLinkCode, Request $request, SalesChannelContext $context): DocumentEntity
    {
        $criteria = (new Criteria([$documentId]))
            ->addAssociations(['order.orderCustomer.customer', 'order.billingAddress', 'documentFiles']);

        $document = $this->documentRepository->search($criteria, $context->getContext())->getEntities()->first();

        if (!$document) {
            throw DocumentException::documentNotFound($documentId);
        }

        $order = $document->getOrder();

        if (!$order) {
            throw DocumentException::orderNotFound($document->getOrderId());
        }

        $orderCustomer = $order->getOrderCustomer();
        $contextCustomer = $context->getCustomer();

        if ($orderCustomer === null || $orderCustomer->getCustomerId() === null) {
            throw DocumentException::customerNotLoggedIn();
        }

        $isGuestContext = $contextCustomer === null || $contextCustomer->getGuest();
        $isOwner = $orderCustomer->getCustomerId() === $contextCustomer?->getId();

        if ($isGuestContext && $deepLinkCode === '') {
            throw DocumentException::customerNotLoggedIn();
        }

        if ($isOwner) {
            return $document;
        }

        if (!$orderCustomer->getCustomer()?->getGuest()) {
            if (Feature::isActive('v6.8.0.0')) {
                // always throws here: the validator rejects an order that was not placed by a guest
                $this->guestAuthenticator->validate($order, $request);
            }

            throw DocumentException::customerNotLoggedIn();
        }

        $cacheKey = strtolower($documentId) . '-' . RateLimitKey::getNetworkKey($request->getClientIp());

        try {
            $this->rateLimiter->ensureAccepted(RateLimiter::GUEST_LOGIN, $cacheKey);
        } catch (RateLimitExceededException $exception) {
            throw DocumentException::documentAuthThrottledException($exception->getWaitTime());
        }

        if ($document->getDeepLinkCode() !== $deepLinkCode) {
            throw DocumentException::documentNotFound($documentId);
        }

        if (!Feature::isActive('v6.8.0.0')) {
            // feature flag due to different exceptions
            Feature::silent('v6.8.0.0', fn () => $this->checkGuestAuth($order, $orderCustomer, $request));

            $this->rateLimiter->reset(RateLimiter::GUEST_LOGIN, $cacheKey);

            return $document;
        }

        $this->guestAuthenticator->validate($order, $request);
        $this->rateLimiter->reset(RateLimiter::GUEST_LOGIN, $cacheKey);

        return $document;
    }

    /**
     * @deprecated tag:v6.8.0 - was replaced by GuestAuthenticator::validateGuestAuthentication
     */
    private function checkGuestAuth(
        OrderEntity $order,
        OrderCustomerEntity $orderCustomer,
        Request $request
    ): void {
        $isOrderByGuest = $orderCustomer->getCustomer() !== null && $orderCustomer->getCustomer()->getGuest();

        if (!$isOrderByGuest) {
            throw DocumentException::customerNotLoggedIn();
        }

        $email = RequestParamHelper::get($request, 'email', false);
        $zipcode = RequestParamHelper::get($request, 'zipcode', false);

        // Verify email and zip code with this order
        if ($email && $zipcode) {
            $billingAddress = $order->getBillingAddress();
            if ($billingAddress === null
                || !\is_string($email)
                || !\is_string($zipcode)
                || strtolower(EmailIdnConverter::encode($email)) !== strtolower(EmailIdnConverter::encode($orderCustomer->getEmail()))
                || strtoupper($zipcode) !== strtoupper($billingAddress->getZipcode() ?: '')) {
                throw DocumentException::wrongGuestCredentials();
            }
        } else {
            throw DocumentException::guestNotAuthenticated();
        }
    }

    /**
     * @return array<string, string> - fileType => mimeType mapping
     */
    private function getSupportedFileTypes(): array
    {
        $supportedFileTypes = [];
        $renderers = $this->renderers instanceof \Traversable ? iterator_to_array($this->renderers) : $this->renderers;

        foreach ($renderers as $fileType => $renderer) {
            $supportedFileTypes[$fileType] = $renderer->getContentType();
        }

        /*
         * Zugferd xml is not rendered by a file renderer
         * its generated in the document renderer itself
         * therefor it's not registered by document_type.renderer key="xml" and needs to be done manually
         *
         */
        $supportedFileTypes[ZugferdRenderer::FILE_EXTENSION] = ZugferdRenderer::FILE_CONTENT_TYPE;

        return $supportedFileTypes;
    }

    /**
     * @param array<string, string> $supportedFileTypes
     */
    private function registerFileTypes(array $supportedFileTypes, Request $request): void
    {
        foreach ($supportedFileTypes as $fileType => $mimeType) {
            $request->setFormat($fileType, [$mimeType]);
        }
    }

    /**
     * @return array<string, string>
     */
    private function getRequestedFileTypes(Request $request): array
    {
        $requestedFileTypes = $request->getAcceptableContentTypes();
        $fileTypes = [];

        if ($requestedFileTypes === []) {
            return $this->getDefaultFileTypes();
        }

        foreach ($requestedFileTypes as $mimeType) {
            if ($mimeType === self::ACCEPT_WILDCARD) {
                return $this->getDefaultFileTypes();
            }

            if ($fileType = $request->getFormat($mimeType)) {
                $fileTypes[$fileType] = $mimeType;
            } else {
                // keep unmapped mime type for exception output
                $fileTypes[$mimeType] = $mimeType;
            }
        }

        return $fileTypes;
    }

    /**
     * @return array<string, string>
     */
    private function getDefaultFileTypes(): array
    {
        return [PdfRenderer::FILE_EXTENSION => PdfRenderer::FILE_CONTENT_TYPE];
    }

    /**
     * @param list<string> $fileTypes - ordered list of fileTypes
     *                                storefront path param: single entry
     *                                accept header: multiple entries are possible in order of preference
     */
    private function readDocument(
        string $documentId,
        Context $context,
        string $deepLinkCode,
        array $fileTypes,
    ): ?RenderedDocument {
        $document = null;

        foreach ($fileTypes as $fileType) {
            $document = $this->documentGenerator->readDocument(
                $documentId,
                $context,
                $deepLinkCode,
                $fileType
            );

            if ($document !== null) {
                break;
            }
        }

        return $document;
    }
}
