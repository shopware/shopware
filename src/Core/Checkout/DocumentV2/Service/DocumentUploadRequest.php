<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\DocumentV2\Service;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('after-sales')]
final readonly class DocumentUploadRequest
{
    public function __construct(
        public string $orderId,
        public string $orderVersionId,
        public string $documentType,
        public string $format,
        public ?string $documentNumber = null,
        public ?string $mediaId = null,
        public ?string $fileName = null,
        public ?string $referencedDocumentId = null,
    ) {
    }
}
