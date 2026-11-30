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
                static::assertSame(['versionId', 'salesChannelId'], $criteria->getFields());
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

    public function testUploadStoresTheFileInTheDocumentFolder(): void
    {
        $mediaId = Uuid::randomHex();
        $file = new MediaFile('/tmp/upload', DocumentFormat::PDF->mimeType(), DocumentFormat::PDF->value, 10);
        $documentRepository = $this->createDocumentRepository();

        $fileNameProvider = $this->createMock(FileNameProvider::class);
        $fileNameProvider->expects($this->once())
            ->method('provide')
            ->with('1000', DocumentFormat::PDF->value, null, static::isInstanceOf(Context::class))
            ->willReturn('1000_(1)');

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->expects($this->once())
            ->method('saveMediaFile')
            ->with($file, '1000_(1)', static::isInstanceOf(Context::class), DocumentPersister::MEDIA_FOLDER)
            ->willReturn($mediaId);

        $uploader = $this->createUploader(
            documentRepository: $documentRepository,
            mediaService: $mediaService,
            fileNameProvider: $fileNameProvider,
        );

        $uploader->upload($this->createUploadRequest(), $file, Context::createDefaultContext());

        static::assertSame($mediaId, $documentRepository->creates[0][0]['documentMediaFileId']);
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

    public function testUploadRequiresMediaIdOrFile(): void
    {
        $documentRepository = $this->createDocumentRepository();
        $uploader = $this->createUploader(documentRepository: $documentRepository);

        $this->expectExceptionObject(DocumentV2Exception::invalidRequestParameter('mediaId'));

        try {
            $uploader->upload($this->createUploadRequest(), null, Context::createDefaultContext());
        } finally {
            static::assertSame([], $documentRepository->creates);
        }
    }

    private function createUploadRequest(
        ?string $orderId = null,
        ?string $orderVersionId = null,
        ?string $mediaId = null,
    ): DocumentUploadRequest {
        return new DocumentUploadRequest(
            orderId: $orderId ?? Uuid::randomHex(),
            orderVersionId: $orderVersionId ?? Uuid::randomHex(),
            documentType: DocumentType::INVOICE->value,
            format: DocumentFormat::PDF->value,
            documentNumber: '1000',
            mediaId: $mediaId,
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
        ?FileNameProvider $fileNameProvider = null,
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
                static::createStub(MediaService::class),
                $documentTypeRegistry,
                static::createStub(FileNameProvider::class),
                static::createStub(EventDispatcherInterface::class),
            ),
            $baseConfigRepository ?? $this->createBaseConfigRepository(global: null, salesChannel: null),
            $orderRepository ?? StaticEntityRepository::of(OrderCollection::class, [
                static function (Criteria $criteria, Context $context): OrderCollection {
                    $order = new OrderEntity();
                    $order->setId(Uuid::randomHex());
                    $order->setVersionId($context->getVersionId());
                    $order->setSalesChannelId(Uuid::randomHex());

                    return new OrderCollection([$order]);
                },
            ]),
            $mediaService ?? static::createStub(MediaService::class),
            $fileNameProvider ?? static::createStub(FileNameProvider::class),
            new StaticEntityRepository([new MediaCollection([$media])]),
            new DocumentMediaGuard(StaticEntityRepository::of(MediaFolderCollection::class, [[]])),
        );
    }

    /**
     * @return StaticEntityRepository<DocumentCollection>
     */
    private function createDocumentRepository(): StaticEntityRepository
    {
        return StaticEntityRepository::of(DocumentCollection::class, [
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
