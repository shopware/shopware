<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\DocumentV2\Generation;

use Shopware\Core\Checkout\DocumentV2\Config\DocumentConfigLoader;
use Shopware\Core\Checkout\DocumentV2\Config\DocumentNumberGenerator;
use Shopware\Core\Checkout\DocumentV2\DocumentEntity;
use Shopware\Core\Checkout\DocumentV2\DocumentV2Exception;
use Shopware\Core\Checkout\DocumentV2\Event\Hooks\DocumentGenerationHook;
use Shopware\Core\Checkout\DocumentV2\Provider\AbstractDocumentDataProvider;
use Shopware\Core\Checkout\DocumentV2\Provider\DocumentDataProviderRegistry;
use Shopware\Core\Checkout\DocumentV2\Provider\ReferencesDocument;
use Shopware\Core\Checkout\DocumentV2\Provider\RendersReferencedSnapshot;
use Shopware\Core\Checkout\DocumentV2\Renderer\DocumentRendererRegistry;
use Shopware\Core\Checkout\DocumentV2\Struct\AbstractRenderData;
use Shopware\Core\Checkout\DocumentV2\Struct\ProviderInput;
use Shopware\Core\Checkout\DocumentV2\Struct\ReferencedDocument;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderedDocument;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderInput;
use Shopware\Core\Checkout\DocumentV2\Struct\RenderState;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Script\Execution\ScriptExecutor;

/**
 * @final
 *
 * @experimental stableVersion:v6.8.0 feature:DOCUMENT_GENERATION_REWORK
 */
#[Package('after-sales')]
readonly class DocumentGenerator
{
    /**
     * @internal
     *
     * @param EntityRepository<OrderCollection> $orderRepository
     */
    public function __construct(
        private DocumentDataProviderRegistry $documentDataProviderRegistry,
        private DocumentRendererRegistry $documentRendererRegistry,
        private DocumentNumberGenerator $documentNumberGenerator,
        private DocumentPersister $documentPersister,
        private DocumentDependencyResolver $dependencyResolver,
        private ReferencedDocumentResolver $referencedDocumentResolver,
        private EntityRepository $orderRepository,
        private ScriptExecutor $scriptExecutor,
        private DocumentConfigLoader $documentConfigLoader,
    ) {
    }

    /**
     * Generates one logical document with one or more persisted document_file artifacts.
     *
     * The request must contain at least one format.
     *
     * For example, if the caller requests only `zugferd_embedded_pdf`, its dependencies
     * `pdf` and `zugferd_xml` are rendered as well but not persisted as document_files.
     * The one exception is `html`: whenever it is rendered along the way, it is persisted
     * as the document's accessible version.
     *
     * @throws DocumentV2Exception
     */
    public function generate(DocumentGenerationRequest $generationRequest, Context $apiContext): DocumentEntity
    {
        [
            'generationRequest' => $generationRequest,
            'renderInput' => $renderInput,
            'renderState' => $renderState,
            'requestedFormats' => $requestedFormats,
            'resolvedReference' => $resolvedReference,
        ] = $this->generateDocument($generationRequest, $apiContext);

        return $this->documentPersister->persist(
            $generationRequest,
            $renderInput,
            $renderState,
            $requestedFormats,
            $resolvedReference,
            $apiContext,
        );
    }

    /**
     * Generates one logical document and returns the first requested format as a RenderedDocument.
     *
     * @throws DocumentV2Exception
     */
    public function preview(
        DocumentGenerationRequest $generationRequest,
        Context $apiContext,
    ): RenderedDocument {
        [
            'renderState' => $renderState,
            'requestedFormats' => $requestedFormats,
        ] = $this->generateDocument($generationRequest, $apiContext, true);

        $result = $renderState->require($requestedFormats[0]);

        $document = new RenderedDocument(
            name: $result->fileName . '.' . $result->fileExtension,
            fileExtension: $result->fileExtension,
            contentType: $result->mimeType,
        );
        $document->setContent($result->content);

        return $document;
    }

    /**
     * @throws DocumentV2Exception
     *
     * @return array{
     *     generationRequest: DocumentGenerationRequest,
     *     renderInput: RenderInput,
     *     renderState: RenderState,
     *     requestedFormats: list<string>,
     *     resolvedReference: ?ReferencedDocument
     * }
     */
    private function generateDocument(
        DocumentGenerationRequest $generationRequest,
        Context $apiContext,
        bool $preview = false,
    ): array {
        if ($generationRequest->requestedFormats === []) {
            throw DocumentV2Exception::missingFormats();
        }

        $requestedFormats = $this->normalizeRequestedFormats($generationRequest->requestedFormats);

        $renderPlan = $this->dependencyResolver->resolve(
            $generationRequest->documentType,
            $requestedFormats,
        );

        $providers = $this->documentDataProviderRegistry->getByDocumentType(
            $generationRequest->documentType,
        );

        $criteria = new Criteria([$generationRequest->orderId]);

        foreach ($providers as $provider) {
            $provider->enrichOrderCriteria($criteria);
        }

        [$orderVersionId, $resolvedReference] = $this->resolveOrderVersion(
            $providers,
            $generationRequest,
            $preview,
            $apiContext,
        );

        [$orderVersionContext, $languageAwareContext, $salesChannelId] = $this->createGenerationContexts(
            $generationRequest->orderId,
            $orderVersionId,
            $apiContext,
        );

        $this->documentConfigLoader->load(
            $generationRequest->documentType,
            $salesChannelId,
            $languageAwareContext,
        );

        if (!$preview && !($resolvedReference !== null && $this->anyProviderImplements($providers, RendersReferencedSnapshot::class))) {
            $orderVersionId = $this->orderRepository->createVersion(
                $generationRequest->orderId,
                $apiContext,
                'document',
            );

            $orderVersionContext = $orderVersionContext->createWithVersionId($orderVersionId);
        }

        $order = $this->loadOrder($criteria, $generationRequest->orderId, $orderVersionContext);

        $documentNumber = $generationRequest->documentNumber ?? $this->documentNumberGenerator->generate(
            $generationRequest,
            $order,
            $apiContext,
            $preview,
        );

        $generationRequest = $generationRequest->withDocumentNumber($documentNumber);

        $this->scriptExecutor->execute(new DocumentGenerationHook(
            $order->getId(),
            $orderVersionId,
            $order->getSalesChannelId(),
            $generationRequest->documentType,
            $documentNumber,
            $requestedFormats,
            $languageAwareContext,
        ));

        $providerData = $this->collectProviderData(
            $providers,
            new ProviderInput($order, $generationRequest, $resolvedReference),
            $languageAwareContext,
        );

        $renderState = new RenderState();
        $renderInput = new RenderInput(
            documentType: $generationRequest->documentType,
            documentNumber: $documentNumber,
            order: $order,
            data: $providerData,
        );

        foreach ($renderPlan as $format) {
            $renderer = $this->documentRendererRegistry->getRenderer($format);

            $result = $renderer->renderToString(
                $renderInput,
                $renderState,
                $languageAwareContext,
            );

            $renderState->add($result);
        }

        return [
            'generationRequest' => $generationRequest,
            'renderInput' => $renderInput,
            'renderState' => $renderState,
            'requestedFormats' => $requestedFormats,
            'resolvedReference' => $resolvedReference,
        ];
    }

    /**
     * @param list<AbstractDocumentDataProvider> $providers
     *
     * @throws DocumentV2Exception
     *
     * @return array{string, ?ReferencedDocument}
     */
    private function resolveOrderVersion(
        array $providers,
        DocumentGenerationRequest $generationRequest,
        bool $preview,
        Context $apiContext,
    ): array {
        $resolvedReference = null;

        if ($this->anyProviderImplements($providers, ReferencesDocument::class)) {
            $resolvedReference = $this->referencedDocumentResolver->resolve(
                $generationRequest->orderId,
                $generationRequest->referencedDocumentId,
            );

            if ($this->anyProviderImplements($providers, RendersReferencedSnapshot::class)) {
                return [$resolvedReference->orderVersionId, $resolvedReference];
            }
        } elseif ($generationRequest->referencedDocumentId !== null) {
            throw DocumentV2Exception::referencedDocumentNotSupported(
                $generationRequest->documentType,
                $generationRequest->referencedDocumentId,
            );
        }

        return [$preview ? Defaults::LIVE_VERSION : $apiContext->getVersionId(), $resolvedReference];
    }

    /**
     * @param list<AbstractDocumentDataProvider> $providers
     * @param class-string $marker
     */
    private function anyProviderImplements(array $providers, string $marker): bool
    {
        foreach ($providers as $provider) {
            if ($provider instanceof $marker) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<AbstractDocumentDataProvider> $providers
     *
     * @return array<string, AbstractRenderData>
     */
    private function collectProviderData(
        array $providers,
        ProviderInput $input,
        Context $context,
    ): array {
        $data = [];

        foreach ($providers as $provider) {
            $data[$provider->getKey()] = $provider->provideRenderingData(
                $input,
                $context,
            );
        }

        return $data;
    }

    /**
     * @throws DocumentV2Exception
     *
     * @return array{0: Context, 1: Context, 2: string}
     */
    private function createGenerationContexts(
        string $orderId,
        string $orderVersionId,
        Context $apiContext,
    ): array {
        $orderVersionContext = $apiContext->createWithVersionId($orderVersionId);
        $languageAwareContext = clone $apiContext;

        [$languageIdChain, $salesChannelId] = $this->loadOrderLanguageIdChainAndSalesChannelId($orderId, $orderVersionContext);

        $langChain = ['languageIdChain' => $languageIdChain];

        $orderVersionContext->assign($langChain);
        $languageAwareContext->assign($langChain);

        return [
            $orderVersionContext,
            $languageAwareContext,
            $salesChannelId,
        ];
    }

    /**
     * @throws DocumentV2Exception
     */
    private function loadOrder(Criteria $criteria, string $orderId, Context $orderVersionContext): OrderEntity
    {
        $criteria->setTitle('document-v2-generator::load-order');

        $order = $this->orderRepository->search(
            $criteria,
            $orderVersionContext
        )->getEntities()->first();

        if (!$order instanceof OrderEntity) {
            throw DocumentV2Exception::orderNotFound($orderId);
        }

        return $order;
    }

    /**
     * @throws DocumentV2Exception
     *
     * @return array{0: list<string>, 1: string}
     */
    private function loadOrderLanguageIdChainAndSalesChannelId(string $orderId, Context $context): array
    {
        $criteria = (new Criteria([$orderId]))
            ->setTitle('document-v2-generator::load-order-language')
            ->addFields(['languageId', 'language.parentId', 'salesChannelId']);

        $order = $this->orderRepository
            ->search($criteria, $context)
            ->getEntities()
            ->first();

        $languageId = $order?->get('languageId');
        $salesChannelId = $order?->get('salesChannelId');

        if ($order === null || !\is_string($languageId) || !\is_string($salesChannelId)) {
            throw DocumentV2Exception::orderNotFound($orderId);
        }

        $language = $order->get('language');
        $parentId = $language instanceof Entity ? $language->get('parentId') : null;

        $languageIdChain = array_values(array_unique(array_filter(
            [$languageId, $parentId, Defaults::LANGUAGE_SYSTEM],
            \is_string(...),
        )));

        return [$languageIdChain, $salesChannelId];
    }

    /**
     * @param list<string> $requestedFormats
     *
     * @throws DocumentV2Exception
     *
     * @return list<string>
     */
    private function normalizeRequestedFormats(array $requestedFormats): array
    {
        $requestedFormats = array_values(array_unique(array_filter($requestedFormats)));

        if ($requestedFormats === []) {
            throw DocumentV2Exception::missingFormats();
        }

        return $requestedFormats;
    }
}
