<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\DocumentV2\Service;

use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentEntity;
use Shopware\Core\Checkout\DocumentV2\DocumentV2Exception;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentPersister;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Content\Media\File\FileNameProvider;
use Shopware\Core\Content\Media\File\MediaFile;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('after-sales')]
final readonly class DocumentUploader
{
    /**
     * @param EntityRepository<DocumentBaseConfigCollection> $documentBaseConfigRepository
     * @param EntityRepository<OrderCollection> $orderRepository
     * @param EntityRepository<MediaCollection> $mediaRepository
     */
    public function __construct(
        private DocumentPersister $documentPersister,
        private EntityRepository $documentBaseConfigRepository,
        private EntityRepository $orderRepository,
        private MediaService $mediaService,
        private FileNameProvider $fileNameProvider,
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

        $mediaId = $uploadRequest->mediaId ?? $this->storeFile($file, $uploadRequest, $context);

        return $this->documentPersister->persistUploaded(
            $uploadRequest->documentType,
            $uploadRequest->orderId,
            $uploadRequest->orderVersionId,
            $uploadRequest->documentNumber ?? '',
            $uploadRequest->format,
            $mediaId,
            $uploadRequest->referencedDocumentId,
            $displayInCustomerAccount,
            $context,
        );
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

        if ($order === null || $order->get('versionId') !== $uploadRequest->orderVersionId) {
            throw DocumentV2Exception::orderNotFound($uploadRequest->orderId);
        }

        $salesChannelId = $order->get('salesChannelId');

        $configCriteria = (new Criteria())
            ->addFilter(
                new EqualsFilter('typeName', $uploadRequest->documentType),
                new OrFilter([
                    new EqualsFilter('global', true),
                    new EqualsFilter('salesChannels.salesChannelId', $salesChannelId),
                ]),
            );

        $configs = $this->documentBaseConfigRepository->search($configCriteria, $context)->getEntities();

        return $configs->filterByProperty('global', false)->first()?->getDisplayInCustomerAccount()
            ?? $configs->filterByProperty('global', true)->first()?->getDisplayInCustomerAccount()
            ?? false;
    }

    /**
     * @throws DocumentV2Exception
     */
    private function storeFile(?MediaFile $file, DocumentUploadRequest $uploadRequest, Context $context): string
    {
        if ($file === null) {
            throw DocumentV2Exception::invalidRequestParameter('mediaId');
        }

        $fileName = $uploadRequest->fileName ?? $uploadRequest->documentNumber ?? Uuid::randomHex();

        // Media is written under system scope because the route-level document:create
        // ACL check already authorizes the caller to create document media.
        return $context->scope(
            Context::SYSTEM_SCOPE,
            fn (Context $scopedContext): string => $this->mediaService->saveMediaFile(
                $file,
                $this->fileNameProvider->provide($fileName, $file->getFileExtension(), null, $scopedContext),
                $scopedContext,
                DocumentPersister::MEDIA_FOLDER,
            ),
        );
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
