<?php declare(strict_types=1);

namespace Shopware\Core\Content\Flow\Dispatching\Action;

use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Document\FileGenerator\FileTypes;
use Shopware\Core\Checkout\Document\Renderer\InvoiceRenderer;
use Shopware\Core\Checkout\Document\Service\DocumentGenerator;
use Shopware\Core\Checkout\Document\Struct\DocumentGenerateOperation;
use Shopware\Core\Checkout\DocumentV2\DocumentType;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentGenerationRequest;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentGenerator as DocumentV2Generator;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Flow\Dispatching\Aware\OrderDeliveryAware;
use Shopware\Core\Content\Flow\Dispatching\DelayableAction;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Event\OrderAware;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Clock\Clock;

/**
 * @internal
 */
#[Package('after-sales')]
class GenerateDocumentAction extends FlowAction implements DelayableAction
{
    /**
     * @internal
     */
    public function __construct(
        private readonly DocumentGenerator $documentGenerator,
        private readonly DocumentV2Generator $documentV2Generator,
        private readonly LoggerInterface $logger
    ) {
    }

    public static function getName(): string
    {
        return 'action.generate.document';
    }

    /**
     * @return list<string>
     */
    public function requirements(): array
    {
        return [OrderAware::class];
    }

    public function handleFlow(StorableFlow $flow): void
    {
        if (!$flow->hasData(OrderAware::ORDER_ID)) {
            return;
        }

        $this->generate($flow, $flow->getConfig(), $flow->getData(OrderAware::ORDER_ID));
    }

    /**
     * @param array<string, mixed> $eventConfig
     */
    private function generate(StorableFlow $flow, array $eventConfig, string $orderId): void
    {
        if (Feature::isActive('DOCUMENT_GENERATION_REWORK')) {
            $this->generateDocumentV2($eventConfig, $flow, $orderId);

            return;
        }

        if (\array_key_exists('documentType', $eventConfig)) {
            $this->generateDocument($eventConfig, $flow, $orderId);

            return;
        }

        $documentsConfig = $eventConfig['documentTypes'];

        if (!$documentsConfig) {
            return;
        }

        // Invoice document should be created first
        foreach ($documentsConfig as $index => $config) {
            if ($config['documentType'] === InvoiceRenderer::TYPE) {
                $this->generateDocument($config, $flow, $orderId);
                unset($documentsConfig[$index]);

                break;
            }
        }

        foreach ($documentsConfig as $config) {
            $this->generateDocument($config, $flow, $orderId);
        }
    }

    /**
     * @param array<string, mixed> $eventConfig
     */
    private function generateDocument(array $eventConfig, StorableFlow $flow, string $orderId): void
    {
        $documentType = $eventConfig['documentType'];
        $documentRangerType = $eventConfig['documentRangerType'];

        if (!$documentType || !$documentRangerType) {
            return;
        }

        $fileType = $eventConfig['fileType'] ?? FileTypes::PDF;
        $config = $eventConfig['config'] ?? [];
        $static = $eventConfig['static'] ?? false;

        $shipmentId = $this->getFlowShipmentId($flow, $documentType);
        if ($shipmentId !== null) {
            $config['custom']['orderDeliveryId'] = $shipmentId;
        }

        $operation = new DocumentGenerateOperation($orderId, $fileType, $config, null, $static);

        $result = $this->documentGenerator->generate($documentType, [$orderId => $operation], $flow->getContext());

        foreach ($result->getErrors() as $error) {
            $this->logger->error($error->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $eventConfig
     */
    private function generateDocumentV2(array $eventConfig, StorableFlow $flow, string $orderId): void
    {
        $documentType = $eventConfig['documentType'] ?? null;
        $fileFormats = $eventConfig['fileFormats'] ?? [];

        if (!$documentType || !$fileFormats) {
            return;
        }

        $generationRequest = new DocumentGenerationRequest(
            $orderId,
            $documentType,
            $fileFormats,
            deliveryDate: $documentType === DocumentType::DELIVERY_NOTE->value ? Clock::get()->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT) : null,
            orderDeliveryId: $this->getFlowShipmentId($flow, $documentType),
        );

        try {
            $this->documentV2Generator->generate($generationRequest, $flow->getContext());
        } catch (\Throwable $exception) {
            $this->logger->error($exception->getMessage());
        }
    }

    private function getFlowShipmentId(StorableFlow $flow, string $documentType): ?string
    {
        if ($documentType !== DocumentType::DELIVERY_NOTE->value) {
            return null;
        }

        $orderDelivery = $flow->getData(OrderDeliveryAware::ORDER_DELIVERY);
        if (!$orderDelivery instanceof OrderDeliveryEntity) {
            return null;
        }

        $order = $flow->getData(OrderAware::ORDER);
        $shipments = $order instanceof OrderEntity ? $order->getDeliveries()?->getShipments() : null;
        if ($shipments === null || $shipments->count() < 2 || !$shipments->has($orderDelivery->getId())) {
            return null;
        }

        return $orderDelivery->getId();
    }
}
