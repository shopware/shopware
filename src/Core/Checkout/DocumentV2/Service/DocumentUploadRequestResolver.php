<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\DocumentV2\Service;

use Shopware\Core\Checkout\DocumentV2\Type\DocumentTypeRegistry;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\Constraint\Uuid;
use Shopware\Core\Framework\Validation\DataValidationDefinition;
use Shopware\Core\Framework\Validation\DataValidator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Type;

/**
 * @internal
 */
#[Package('after-sales')]
readonly class DocumentUploadRequestResolver implements ValueResolverInterface
{
    public function __construct(
        private DataValidator $dataValidator,
        private DocumentTypeRegistry $documentTypeRegistry,
    ) {
    }

    /**
     * @return \Generator<DocumentUploadRequest>
     */
    public function resolve(Request $request, ArgumentMetadata $argument): \Generator
    {
        if ($argument->getType() !== DocumentUploadRequest::class) {
            return;
        }

        /** @var array{
         *     orderId: string,
         *     orderVersionId: string,
         *     documentType: string,
         *     format: string,
         *     documentNumber?: mixed,
         *     mediaId?: mixed,
         *     fileName?: mixed,
         *     referencedDocumentId?: mixed,
         *     url?: mixed
         * } $payload
         */
        $payload = $request->getContentTypeFormat() === 'json' ? $request->toArray() : $request->query->all();

        $this->validate($payload);

        $this->documentTypeRegistry->validateFormats($payload['documentType'], [$payload['format']]);

        yield new DocumentUploadRequest(
            orderId: $payload['orderId'],
            orderVersionId: $payload['orderVersionId'],
            documentType: $payload['documentType'],
            format: $payload['format'],
            documentNumber: $this->extractOptionalString($payload, 'documentNumber'),
            mediaId: $this->extractOptionalString($payload, 'mediaId'),
            fileName: $this->extractOptionalString($payload, 'fileName'),
            referencedDocumentId: $this->extractOptionalString($payload, 'referencedDocumentId'),
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function validate(array $payload): void
    {
        $definition = (new DataValidationDefinition())
            ->add('orderId', new NotBlank(), new Type('string'), new Uuid())
            ->add('orderVersionId', new NotBlank(), new Type('string'), new Uuid())
            ->add('documentType', new NotBlank(), new Type('string'))
            ->add('format', new NotBlank(), new Type('string'))
            ->add('documentNumber', new Type('string'))
            ->add('mediaId', new Type('string'), new Uuid())
            ->add('fileName', new Type('string'))
            ->add('referencedDocumentId', new Type('string'), new Uuid())
            ->add('url', new Type('string'));

        $this->dataValidator->validate($payload, $definition);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function extractOptionalString(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        if (!\is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' ? $value : null;
    }
}
