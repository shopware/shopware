<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\DocumentV2\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Document\Aggregate\DocumentType\DocumentTypeCollection;
use Shopware\Core\Checkout\Document\Aggregate\DocumentType\DocumentTypeDefinition;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigCollection;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigEntity;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentFile\DocumentFileCollection;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentFile\DocumentFileDefinition;
use Shopware\Core\Checkout\DocumentV2\Config\DocumentConfigLoader;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentDefinition;
use Shopware\Core\Checkout\DocumentV2\DocumentEntity;
use Shopware\Core\Checkout\DocumentV2\DocumentFormat;
use Shopware\Core\Checkout\DocumentV2\DocumentType;
use Shopware\Core\Checkout\DocumentV2\DocumentV2Exception;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentPersister;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentMediaGuard;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentUploader;
use Shopware\Core\Checkout\DocumentV2\Service\DocumentUploadRequest;
use Shopware\Core\Checkout\DocumentV2\Type\DocumentTypeRegistry;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\TestOrder\TestOrderDocumentNumberGenerator;
use Shopware\Core\Content\Media\Aggregate\MediaFolder\MediaFolderCollection;
use Shopware\Core\Content\Media\File\FileNameProvider;
use Shopware\Core\Content\Media\File\MediaFile;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\App\Feature\AppFeatureStorage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Tests\Unit\Core\Checkout\DocumentV2\Fixtures\StaticDocumentType;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(DocumentUploader::class)]
class DocumentUploaderTest extends TestCase
{
    /**
     * @return iterable<string, array{global: ?bool, salesChannel: ?bool, expected: bool}>
     */
    public static function displayInCustomerAccountProvider(): iterable
    {
        yield 'not configured' => ['global' => null, 'salesChannel' => null, 'expected' => false];
        yield 'enabled globally' => ['global' => true, 'salesChannel' => null, 'expected' => true];
        yield 'disabled for the sales channel' => ['global' => true, 'salesChannel' => false, 'expected' => false];
    }

    #[DataProvider('displayInCustomerAccountProvider')]
    public function testUploadAppliesDisplayInCustomerAccountOfTheOrderSalesChannel(?bool $global, ?bool $salesChannel, bool $expected): void
    {
        $orderId = Uuid::randomHex();
        $orderVersionId = Uuid::randomHex();
        $documentRepository = $this->createDocumentRepository();

        $orderRepository = StaticEntityRepository::of(OrderCollection::class, [
            static function (Criteria $criteria, Context $context) use ($orderId, $orderVersionId): OrderCollection {
                static::assertSame([$orderId], $criteria->getIds());
                static::assertSame([], $criteria->getFields(), 'a test order needs its number and flag, so the full order is loaded');
                static::assertSame($orderVersionId, $context->getVersionId());

                $order = new OrderEntity();
                $order->setId($orderId);
                $order->setVersionId($orderVersionId);
                $order->setSalesChannelId(Uuid::randomHex());

                return new OrderCollection([$order]);
            },
        ]);

        $uploader = $this->createUploader(
            documentRepository: $documentRepository,
            baseConfigRepository: $this->createBaseConfigRepository($global, $salesChannel),
            orderRepository: $orderRepository,
        );

        $uploader->upload(
            $this->createUploadRequest(orderId: $orderId, orderVersionId: $orderVersionId, mediaId: Uuid::randomHex()),
            null,
            Context::createDefaultContext(),
        );

        static::assertSame(
            ['documentNumber' => '1000', 'displayInCustomerAccount' => $expected],
            $documentRepository->creates[0][0]['config'],
        );
    }

    /**
     * @return iterable<string, array{isTest: bool, givenNumber: ?string, expectedNumber: ?string}>
     */
    public static function uploadedDocumentNumberProvider(): iterable
    {
        yield 'a test order without a number gets a TEST number' => ['isTest' => true, 'givenNumber' => null, 'expectedNumber' => 'TEST-10001'];
        yield 'a number given for a test order wins' => ['isTest' => true, 'givenNumber' => 'CUSTOM-1', 'expectedNumber' => 'CUSTOM-1'];
        yield 'a live order without a number keeps none' => ['isTest' => false, 'givenNumber' => null, 'expectedNumber' => null];
    }

    #[DataProvider('uploadedDocumentNumberProvider')]
    public function testUploadNumbersTheDocumentOfATestOrder(bool $isTest, ?string $givenNumber, ?string $expectedNumber): void
    {
        $documentRepository = StaticEntityRepository::of(DocumentCollection::class, [
            // only a document number is checked for uniqueness
            ...($expectedNumber === null ? [] : [[]]),
            static function (Criteria $criteria, Context $context, StaticEntityRepository $repository): DocumentCollection {
                $document = new DocumentEntity();
                $document->setId($repository->creates[0][0]['id']);
                $document->setOrderId($repository->creates[0][0]['orderId']);
                $document->setOrderVersionId($repository->creates[0][0]['orderVersionId']);

                return new DocumentCollection([$document]);
            },
        ], new DocumentDefinition());

        $orderRepository = StaticEntityRepository::of(OrderCollection::class, [
            static function (Criteria $criteria, Context $context) use ($isTest): OrderCollection {
                $order = new OrderEntity();
                $order->setId(Uuid::randomHex());
                $order->setVersionId($context->getVersionId());
                $order->setSalesChannelId(Uuid::randomHex());
                $order->setOrderNumber('10001');
                $order->setIsTest($isTest);

                return new OrderCollection([$order]);
            },
        ]);

        $uploader = $this->createUploader(documentRepository: $documentRepository, orderRepository: $orderRepository);

        $uploader->upload(
            $this->createUploadRequest(documentNumber: $givenNumber, mediaId: Uuid::randomHex()),
            null,
            Context::createDefaultContext(),
        );

        static::assertSame($expectedNumber, $documentRepository->creates[0][0]['config']['documentNumber'] ?? null);
    }

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function unknownOrderProvider(): iterable
    {
        yield 'order does not exist' => [false];
        yield 'order version does not exist' => [true];
    }

    #[DataProvider('unknownOrderProvider')]
    public function testUploadChecksTheOrderBeforeStoringTheFile(bool $liveOrderExists): void
    {
        $orderId = Uuid::randomHex();
        $documentRepository = $this->createDocumentRepository();

        $liveOrder = new OrderEntity();
        $liveOrder->setId($orderId);
        $liveOrder->setVersionId(Defaults::LIVE_VERSION);
        $liveOrder->setSalesChannelId(Uuid::randomHex());

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->expects($this->never())->method('saveMediaFile');

        $uploader = $this->createUploader(
            documentRepository: $documentRepository,
            orderRepository: new StaticEntityRepository([new OrderCollection($liveOrderExists ? [$liveOrder] : [])]),
            mediaService: $mediaService,
        );

        $this->expectExceptionObject(DocumentV2Exception::orderNotFound($orderId));

        try {
            $uploader->upload(
                $this->createUploadRequest(orderId: $orderId),
                new MediaFile('/tmp/upload', DocumentFormat::PDF->mimeType(), DocumentFormat::PDF->value, 10),
                Context::createDefaultContext(),
            );
        } finally {
            static::assertSame([], $documentRepository->creates);
        }
    }

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function referencedDocumentProvider(): iterable
    {
        yield 'referenced document belongs to the order' => [true];
        yield 'referenced document is missing or belongs to another order' => [false];
    }

    #[DataProvider('referencedDocumentProvider')]
    public function testUploadChecksTheReferencedDocumentBeforeStoringTheFile(bool $exists): void
    {
        $orderId = Uuid::randomHex();
        $referencedDocumentId = Uuid::randomHex();

        $documentRepository = $this->createDocumentRepository();
        array_unshift($documentRepository->searches, static function (Criteria $criteria) use ($orderId, $referencedDocumentId, $exists): array {
            static::assertSame([$referencedDocumentId], $criteria->getIds());
            static::assertEquals([new EqualsFilter('orderId', $orderId)], $criteria->getFilters());

            return $exists ? [$referencedDocumentId] : [];
        });

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->expects($exists ? $this->once() : $this->never())
            ->method('saveMediaFile')
            ->willReturn(Uuid::randomHex());

        $uploader = $this->createUploader(documentRepository: $documentRepository, mediaService: $mediaService);

        if (!$exists) {
            $this->expectExceptionObject(DocumentV2Exception::documentNotFound($referencedDocumentId));
        }

        try {
            $uploader->upload(
                $this->createUploadRequest(orderId: $orderId, referencedDocumentId: $referencedDocumentId),
                new MediaFile('/tmp/upload', DocumentFormat::PDF->mimeType(), DocumentFormat::PDF->value, 10),
                Context::createDefaultContext(),
            );
        } finally {
            static::assertSame($exists ? $referencedDocumentId : null, $documentRepository->creates[0][0]['referencedDocumentId'] ?? null);
        }
    }

    private function createUploadRequest(
        ?string $orderId = null,
        ?string $orderVersionId = null,
        ?string $documentNumber = '1000',
        ?string $mediaId = null,
        ?string $referencedDocumentId = null,
    ): DocumentUploadRequest {
        return new DocumentUploadRequest(
            orderId: $orderId ?? Uuid::randomHex(),
            orderVersionId: $orderVersionId ?? Uuid::randomHex(),
            documentType: DocumentType::INVOICE->value,
            format: DocumentFormat::PDF->value,
            documentNumber: $documentNumber,
            mediaId: $mediaId,
            referencedDocumentId: $referencedDocumentId,
        );
    }

    /**
     * @param StaticEntityRepository<DocumentCollection> $documentRepository
     * @param StaticEntityRepository<DocumentBaseConfigCollection>|null $baseConfigRepository
     * @param StaticEntityRepository<OrderCollection>|null $orderRepository
     */
    private function createUploader(
        StaticEntityRepository $documentRepository,
        ?StaticEntityRepository $baseConfigRepository = null,
        ?StaticEntityRepository $orderRepository = null,
        ?MediaService $mediaService = null,
    ): DocumentUploader {
        $media = new MediaEntity();
        $media->setId(Uuid::randomHex());
        $media->setPrivate(false);

        $documentTypeRegistry = $this->createDocumentTypeRegistry();

        return new DocumentUploader(
            new DocumentPersister(
                $documentRepository,
                StaticEntityRepository::of(DocumentFileCollection::class, [], new DocumentFileDefinition()),
                StaticEntityRepository::of(DocumentTypeCollection::class, [[Uuid::randomHex()]], new DocumentTypeDefinition()),
                $mediaService ?? static::createStub(MediaService::class),
                $documentTypeRegistry,
                static::createStub(FileNameProvider::class),
                static::createStub(EventDispatcherInterface::class),
            ),
            new DocumentConfigLoader(
                $baseConfigRepository ?? $this->createBaseConfigRepository(global: null, salesChannel: null),
                new StaticEntityRepository([]),
                new StaticEntityRepository([]),
                static::createStub(SystemConfigService::class),
                $documentTypeRegistry,
            ),
            $orderRepository ?? StaticEntityRepository::of(OrderCollection::class, [
                static function (Criteria $criteria, Context $context): OrderCollection {
                    $order = new OrderEntity();
                    $order->setId(Uuid::randomHex());
                    $order->setVersionId($context->getVersionId());
                    $order->setSalesChannelId(Uuid::randomHex());

                    return new OrderCollection([$order]);
                },
            ]),
            $documentRepository,
            new StaticEntityRepository([new MediaCollection([$media])]),
            new DocumentMediaGuard(StaticEntityRepository::of(MediaFolderCollection::class, [[]])),
            new TestOrderDocumentNumberGenerator(StaticEntityRepository::of(DocumentCollection::class, [new DocumentCollection()])),
        );
    }

    /**
     * @param list<string> $existingDocumentIds
     *
     * @return StaticEntityRepository<DocumentCollection>
     */
    private function createDocumentRepository(array $existingDocumentIds = []): StaticEntityRepository
    {
        return StaticEntityRepository::of(DocumentCollection::class, [
            $existingDocumentIds,
            static function (Criteria $criteria, Context $context, StaticEntityRepository $repository): DocumentCollection {
                $document = new DocumentEntity();
                $document->setId($repository->creates[0][0]['id']);
                $document->setOrderId($repository->creates[0][0]['orderId']);
                $document->setOrderVersionId($repository->creates[0][0]['orderVersionId']);

                return new DocumentCollection([$document]);
            },
        ], new DocumentDefinition());
    }

    /**
     * @return StaticEntityRepository<DocumentBaseConfigCollection>
     */
    private function createBaseConfigRepository(?bool $global, ?bool $salesChannel): StaticEntityRepository
    {
        return StaticEntityRepository::of(DocumentBaseConfigCollection::class, [
            static function (Criteria $criteria) use ($global, $salesChannel): DocumentBaseConfigCollection {
                $typeFilter = $criteria->getFilters()[0];
                static::assertInstanceOf(EqualsFilter::class, $typeFilter);
                static::assertSame('typeName', $typeFilter->getField());
                static::assertSame(DocumentType::INVOICE->value, $typeFilter->getValue());

                $globalConfig = new DocumentBaseConfigEntity();
                $globalConfig->setId(Uuid::randomHex());
                $globalConfig->setGlobal(true);
                $globalConfig->setPageSize('A4');
                $globalConfig->setPageOrientation('portrait');
                $globalConfig->setItemsPerPage(10);
                $globalConfig->setDisplayInCustomerAccount($global);

                $salesChannelConfig = new DocumentBaseConfigEntity();
                $salesChannelConfig->setId(Uuid::randomHex());
                $salesChannelConfig->setGlobal(false);
                $salesChannelConfig->setDisplayInCustomerAccount($salesChannel);

                return new DocumentBaseConfigCollection([$globalConfig, $salesChannelConfig]);
            },
        ]);
    }

    private function createDocumentTypeRegistry(): DocumentTypeRegistry
    {
        $storage = static::createStub(AppFeatureStorage::class);
        $storage->method('forActiveApps')->willReturn([]);

        return new DocumentTypeRegistry([
            new StaticDocumentType(DocumentType::INVOICE->value, [DocumentFormat::PDF->value]),
        ], $storage);
    }
}
