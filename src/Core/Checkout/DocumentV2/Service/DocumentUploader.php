<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\DocumentV2\Service;

use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigCollection;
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
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\Log\Package;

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

        return $this->documentPersister->persistUploaded(
            $uploadRequest,
            $file,
            $this->loadDisplayInCustomerAccount($uploadRequest, $context),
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
