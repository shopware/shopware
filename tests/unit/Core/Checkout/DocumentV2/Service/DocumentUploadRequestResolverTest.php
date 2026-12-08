<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\DocumentV2\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\DocumentV2\DocumentFormat;
use Shopware\Core\Checkout\DocumentV2\DocumentType;
use Shopware\Core\Checkout\DocumentV2\DocumentV2Exception;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentUploadRequest;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentUploadRequestResolver;
use Shopware\Core\Checkout\DocumentV2\Type\DocumentTypeRegistry;
use Shopware\Core\Framework\App\Feature\AppFeatureStorage;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Tests\Unit\Core\Checkout\DocumentV2\Fixtures\StaticDocumentType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(DocumentUploadRequestResolver::class)]
class DocumentUploadRequestResolverTest extends TestCase
{
    private const ORDER_ID = '018f5972f9ea72a0be49f7c39f72a2a0';

    private const ORDER_VERSION_ID = '018f5972f9ea72a0be49f7c39f72a2a1';

    public function testResolveBuildsUploadRequestFromJsonPayload(): void
    {
        $result = $this->resolve($this->createJsonRequest([
            'documentNumber' => ' 1000 ',
            'mediaId' => '018f5972f9ea72a0be49f7c39f72a2a2',
            'referencedDocumentId' => '018f5972f9ea72a0be49f7c39f72a2a3',
        ]));

        static::assertEquals(new DocumentUploadRequest(
            orderId: self::ORDER_ID,
            orderVersionId: self::ORDER_VERSION_ID,
            documentType: DocumentType::INVOICE->value,
            format: DocumentFormat::PDF->value,
            documentNumber: '1000',
            mediaId: '018f5972f9ea72a0be49f7c39f72a2a2',
            referencedDocumentId: '018f5972f9ea72a0be49f7c39f72a2a3',
        ), $result);
    }

    public function testResolveBuildsUploadRequestFromQueryOfABinaryUpload(): void
    {
        $request = Request::create(
            '/api/_action/order/document-v2/upload?' . http_build_query([
                ...$this->createRequiredPayload(),
                'fileName' => 'invoice',
                'mediaId' => '',
            ]),
            Request::METHOD_POST,
            server: ['CONTENT_TYPE' => DocumentFormat::PDF->mimeType()],
            content: 'uploaded invoice',
        );

        static::assertEquals(new DocumentUploadRequest(
            orderId: self::ORDER_ID,
            orderVersionId: self::ORDER_VERSION_ID,
            documentType: DocumentType::INVOICE->value,
            format: DocumentFormat::PDF->value,
            fileName: 'invoice',
        ), $this->resolve($request));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function invalidPayloadProvider(): iterable
    {
        yield 'missing orderId' => [['orderId' => '']];
        yield 'missing orderVersionId' => [['orderVersionId' => '']];
        yield 'missing documentType' => [['documentType' => '']];
        yield 'missing format' => [['format' => '']];
        yield 'malformed orderId' => [['orderId' => 'foo']];
        yield 'malformed orderVersionId' => [['orderVersionId' => 'foo']];
        yield 'malformed mediaId' => [['mediaId' => 'foo']];
        yield 'malformed referencedDocumentId' => [['referencedDocumentId' => 'foo']];
        yield 'url that is not a string' => [['url' => 123]];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidPayloadProvider')]
    public function testResolveRejectsInvalidPayload(array $payload): void
    {
        $this->expectException(ConstraintViolationException::class);

        $this->resolve($this->createJsonRequest($payload));
    }

    public function testResolveRejectsUnsupportedFormat(): void
    {
        $this->expectExceptionObject(DocumentV2Exception::unsupportedDocumentFormat(
            DocumentFormat::HTML->value,
            DocumentType::INVOICE->value,
        ));

        $this->resolve($this->createJsonRequest(['format' => DocumentFormat::HTML->value]));
    }

    public function testResolveIgnoresOtherArgumentTypes(): void
    {
        $result = iterator_to_array($this->createResolver()->resolve(
            $this->createJsonRequest([]),
            new ArgumentMetadata('other', \stdClass::class, false, false, null),
        ));

        static::assertSame([], $result);
    }

    private function resolve(Request $request): DocumentUploadRequest
    {
        $result = iterator_to_array($this->createResolver()->resolve(
            $request,
            new ArgumentMetadata('uploadRequest', DocumentUploadRequest::class, false, false, null),
        ));

        static::assertCount(1, $result);

        return $result[0];
    }

    private function createResolver(): DocumentUploadRequestResolver
    {
        $storage = static::createStub(AppFeatureStorage::class);
        $storage->method('forActiveApps')->willReturn([]);

        return new DocumentUploadRequestResolver(
            new DataValidator(Validation::createValidatorBuilder()->getValidator()),
            new DocumentTypeRegistry([
                new StaticDocumentType(DocumentType::INVOICE->value, [DocumentFormat::PDF->value]),
            ], $storage),
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createJsonRequest(array $payload): Request
    {
        return Request::create(
            '/api/_action/order/document-v2/upload',
            Request::METHOD_POST,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([...$this->createRequiredPayload(), ...$payload], \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array<string, string>
     */
    private function createRequiredPayload(): array
    {
        return [
            'orderId' => self::ORDER_ID,
            'orderVersionId' => self::ORDER_VERSION_ID,
            'documentType' => DocumentType::INVOICE->value,
            'format' => DocumentFormat::PDF->value,
        ];
    }
}
