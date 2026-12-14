<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\DocumentV2\Service;

use Shopware\Core\Checkout\DocumentV2\Config\DocumentConfigLoader;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentEntity;
use Shopware\Core\Checkout\DocumentV2\DocumentV2Exception;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentPersister;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Content\Media\File\MediaFile;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('after-sales')]
final readonly class DocumentUploader
{
    /**
     * @param EntityRepository<OrderCollection> $orderRepository
     * @param EntityRepository<DocumentCollection> $documentRepository
     * @param EntityRepository<MediaCollection> $mediaRepository
     */
    public function __construct(
        private DocumentPersister $documentPersister,
        private DocumentConfigLoader $documentConfigLoader,
        private EntityRepository $orderRepository,
        private EntityRepository $documentRepository,
        private EntityRepository $mediaRepository,
        private DocumentMediaGuard $documentMediaGuard,
    ) {
    }

    /**
     * @throws DocumentV2Exception
     */
    public function upload(DocumentUploadRequest $uploadRequest, ?MediaFile $file, Context $context): DocumentEntity
    {
        if ($uploadRequest->mediaId !== null) {
            $this->assertMediaIsUsable($uploadRequest->mediaId, $context);
        }

        $displayInCustomerAccount = $this->loadDisplayInCustomerAccount($uploadRequest, $context);

        if ($uploadRequest->referencedDocumentId !== null) {
            $this->assertReferencedDocumentExists($uploadRequest->referencedDocumentId, $uploadRequest->orderId, $context);
        }

        return $this->documentPersister->persistUploaded($uploadRequest, $file, $displayInCustomerAccount, $context);
    }

    /**
     * @throws DocumentV2Exception
     */
    private function loadDisplayInCustomerAccount(DocumentUploadRequest $uploadRequest, Context $context): bool
    {
        $order = $this->orderRepository
            ->search(
                (new Criteria([$uploadRequest->orderId]))->addFields(['versionId', 'salesChannelId']),
                $context->createWithVersionId($uploadRequest->orderVersionId),
            )
            ->getEntities()
            ->first();

        $salesChannelId = $order?->get('salesChannelId');

        if (!\is_string($salesChannelId) || $order?->get('versionId') !== $uploadRequest->orderVersionId) {
            throw DocumentV2Exception::orderNotFound($uploadRequest->orderId);
        }

        $config = $this->documentConfigLoader->loadConfig($uploadRequest->documentType, $salesChannelId, $context);

        return $config->displayInCustomerAccount;
    }

    /**
     * @throws DocumentV2Exception
     */
    private function assertReferencedDocumentExists(string $referencedDocumentId, string $orderId, Context $context): void
    {
        $criteria = (new Criteria([$referencedDocumentId]))
            ->addFilter(new EqualsFilter('orderId', $orderId));

        if ($this->documentRepository->searchIds($criteria, $context)->firstId() === null) {
            throw DocumentV2Exception::documentNotFound($referencedDocumentId);
        }
    }

    /**
     * @throws DocumentV2Exception
     */
    private function assertMediaIsUsable(string $mediaId, Context $context): void
    {
        if (!$context->isAllowed('media:read')) {
            throw DocumentV2Exception::missingPrivileges(['media:read']);
        }

        $media = $context->scope(
            Context::SYSTEM_SCOPE,
            fn (Context $scoped) => $this->mediaRepository
                ->search(new Criteria([$mediaId]), $scoped)
                ->getEntities()
                ->first(),
        );

        if ($media === null) {
            throw DocumentV2Exception::mediaNotFound($mediaId);
        }

        $this->documentMediaGuard->assertServable($media, $context);
    }
}
