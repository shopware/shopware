<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\Upload;

use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailCollection;
use Shopware\Core\Content\Media\AiOrigin\AiOriginDetector;
use Shopware\Core\Content\Media\AiOrigin\ExifReader;
use Shopware\Core\Content\Media\AiOrigin\Format\JpegReader;
use Shopware\Core\Content\Media\AiOrigin\MediaAiOrigin;
use Shopware\Core\Content\Media\AiOrigin\Processor\XmpDigitalSourceTypeProcessor;
use Shopware\Core\Content\Media\Core\Application\AbstractMediaPathStrategy;
use Shopware\Core\Content\Media\Core\Params\MediaLocationStruct;
use Shopware\Core\Content\Media\Event\BeforeMediaFileReplacedEvent;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Content\Media\MediaType\ImageType;
use Shopware\Core\Content\Media\TypeDetector\TypeDetector;
use Shopware\Core\Content\Media\Upload\FileMetadataResult;
use Shopware\Core\Content\Media\Upload\MediaFileCleanupService;
use Shopware\Core\Content\Media\Upload\MediaFileExtensionValidator;
use Shopware\Core\Content\Media\Upload\PresignedMediaUploadService;
use Shopware\Core\Content\Media\Upload\PresignedUploadFinalizePayload;
use Shopware\Core\Content\Media\Upload\PresignedUploadPreparePayload;
use Shopware\Core\Content\Media\Upload\PresignedUrlGeneratorInterface;
use Shopware\Core\Content\Media\Upload\PresignedUrlResult;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Tests\Unit\Core\Content\Media\AiOrigin\_fixtures\ProvenanceImageBuilder as Image;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(PresignedMediaUploadService::class)]
class PresignedMediaUploadServiceTest extends TestCase
{
    private PresignedUrlGeneratorInterface&MockObject $presignedUrlGenerator;

    private EventDispatcherInterface&MockObject $eventDispatcher;

    private AbstractMediaPathStrategy&Stub $mediaPathStrategy;

    private MediaFileCleanupService&MockObject $mediaFileCleanup;

    private MediaFileExtensionValidator&MockObject $extensionValidator;

    protected function setUp(): void
    {
        $this->presignedUrlGenerator = $this->createMock(PresignedUrlGeneratorInterface::class);
        $this->eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $this->mediaPathStrategy = static::createStub(AbstractMediaPathStrategy::class);
        $this->mediaFileCleanup = $this->createMock(MediaFileCleanupService::class);
        $this->extensionValidator = $this->createMock(MediaFileExtensionValidator::class);

        $this->eventDispatcher->method('dispatch')->willReturnCallback(
            static fn (object $event) => $event,
        );
    }

    public function testPrepareCreatesMediaAndReturnsPresignedUrl(): void
    {
        // isFileNameTaken search — no duplicates.
        [$repo, $service] = $this->createService([new MediaCollection()]);

        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->mediaFileCleanup->expects($this->never())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');

        $context = Context::createDefaultContext();
        $expiresAt = new \DateTimeImmutable('+5 minutes');

        $this->presignedUrlGenerator->expects($this->once())
            ->method('generate')
            ->with(
                static::callback(fn (MediaLocationStruct $location): bool => $location->fileName === 'test-file' && $location->extension === 'jpg' && $location->uploadedAt !== null),
                'image/jpeg',
                false
            )
            ->willReturn(new PresignedUrlResult(
                url: 'https://s3.example.com/presigned-url',
                path: 'media/ab/cd/test-file.jpg',
                expiresAt: $expiresAt,
            ));

        $payload = new PresignedUploadPreparePayload(
            fileName: 'test-file',
            extension: 'jpg',
            mimeType: 'image/jpeg',
        );

        $result = $service->prepare($payload, $context);

        static::assertCount(1, $repo->creates);
        $created = $repo->creates[0][0];
        static::assertArrayHasKey('id', $created);
        static::assertFalse($created['private']);
        static::assertInstanceOf(\DateTime::class, $created['uploadedAt']);

        static::assertSame($created['id'], $result->mediaId);
        static::assertSame('https://s3.example.com/presigned-url', $result->url);
        static::assertSame('media/ab/cd/test-file.jpg', $result->path);
        static::assertSame($expiresAt->format(\DateTimeInterface::ATOM), $result->expiresAt);
        static::assertFalse($result->isDuplicate);
    }

    public function testPrepareWithMediaFolderId(): void
    {
        [$repo, $service] = $this->createService([new MediaCollection()]);

        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->mediaFileCleanup->expects($this->never())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');

        $this->presignedUrlGenerator->expects($this->once())
            ->method('generate')
            ->willReturn(new PresignedUrlResult(
                url: 'https://s3.example.com/url',
                path: 'media/path.jpg',
                expiresAt: new \DateTimeImmutable('+5 minutes'),
            ));

        $payload = new PresignedUploadPreparePayload(
            fileName: 'test',
            extension: 'jpg',
            mimeType: 'image/jpeg',
            mediaFolderId: 'folder-123',
        );

        $service->prepare($payload, Context::createDefaultContext());

        static::assertCount(1, $repo->creates);
        static::assertSame('folder-123', $repo->creates[0][0]['mediaFolderId']);
    }

    public function testPrepareDeletesMediaOnGenerateFailure(): void
    {
        [$repo, $service] = $this->createService([new MediaCollection()]);

        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->mediaFileCleanup->expects($this->never())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');

        $this->presignedUrlGenerator->expects($this->once())
            ->method('generate')
            ->willThrowException(MediaException::presignedUploadNotSupported());

        $this->expectException(MediaException::class);

        $payload = new PresignedUploadPreparePayload(
            fileName: 'test',
            extension: 'jpg',
            mimeType: 'image/jpeg',
        );

        try {
            $service->prepare($payload, Context::createDefaultContext());
        } finally {
            static::assertCount(1, $repo->creates);
            static::assertCount(1, $repo->deletes);
            static::assertCount(0, $repo->updates);
        }
    }

    public function testPrepareReplaceDoesNotPersistUploadedAtWhenGenerateFails(): void
    {
        $mediaId = '0189b0a1-0000-0000-0000-0000000000aa';
        $media = $this->buildMedia($mediaId);
        $media->assign(['path' => 'media/ab/cd/old-file.png', 'fileName' => 'old-file', 'fileExtension' => 'png']);

        // 1st search: findMedia (replace branch).
        [$repo, $service] = $this->createService([new MediaCollection([$media])]);

        $this->eventDispatcher->expects($this->once())->method('dispatch')->with(static::isInstanceOf(BeforeMediaFileReplacedEvent::class));
        $this->mediaFileCleanup->expects($this->never())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');

        $this->presignedUrlGenerator->expects($this->once())
            ->method('generate')
            ->willThrowException(MediaException::presignedUploadNotSupported());

        $this->expectException(MediaException::class);

        $payload = new PresignedUploadPreparePayload(
            fileName: 'test',
            extension: 'jpg',
            mimeType: 'image/jpeg',
            mediaId: $mediaId,
        );

        try {
            $service->prepare($payload, Context::createDefaultContext());
        } finally {
            // Invariant: a failed replace-prepare must leave the entity untouched. In particular
            // uploadedAt must not be persisted, otherwise the stored value would diverge from the
            // actual path column.
            static::assertCount(0, $repo->updates);
            static::assertCount(0, $repo->creates);
            static::assertCount(0, $repo->deletes);
        }
    }

    public function testPrepareReplacePersistsUploadedAtOnlyAfterPresignSucceeds(): void
    {
        $mediaId = '0189b0a1-0000-0000-0000-0000000000bb';
        $originalUploadedAt = new \DateTime('2024-01-01 00:00:00');

        $media = $this->buildMedia($mediaId);
        $media->setUploadedAt($originalUploadedAt);
        $media->assign(['path' => 'media/ab/cd/old-file.png', 'fileName' => 'old-file', 'fileExtension' => 'png']);

        [$repo, $service] = $this->createService([new MediaCollection([$media])]);

        $this->eventDispatcher->expects($this->once())->method('dispatch')->with(static::isInstanceOf(BeforeMediaFileReplacedEvent::class));
        $this->mediaFileCleanup->expects($this->never())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');

        $this->presignedUrlGenerator->expects($this->once())
            ->method('generate')
            ->willReturn(new PresignedUrlResult(
                url: 'https://s3.example.com/replace',
                path: 'media/ab/cd/replace.jpg',
                expiresAt: new \DateTimeImmutable('+5 minutes'),
            ));

        $payload = new PresignedUploadPreparePayload(
            fileName: 'replace',
            extension: 'jpg',
            mimeType: 'image/jpeg',
            mediaId: $mediaId,
        );

        $service->prepare($payload, Context::createDefaultContext());

        static::assertCount(1, $repo->updates);
        $update = $repo->updates[0][0];
        static::assertSame($mediaId, $update['id']);
        static::assertInstanceOf(\DateTime::class, $update['uploadedAt']);
        static::assertGreaterThan($originalUploadedAt, $update['uploadedAt']);
    }

    /**
     * @return iterable<string, array{int|null}>
     */
    public static function declaredFileSizes(): iterable
    {
        yield 'a declared size' => [5000];
        yield 'no declared size' => [null];
    }

    #[DataProvider('declaredFileSizes')]
    public function testAListenerCanStopAReplaceInPrepareBeforeAnythingIsStored(?int $fileSize): void
    {
        $context = Context::createDefaultContext();
        $mediaId = '0189b0a1-0000-0000-0000-0000000000cc';

        $events = [];
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(BeforeMediaFileReplacedEvent::class, static function (BeforeMediaFileReplacedEvent $event) use (&$events): void {
            $events[] = $event;

            throw new \RuntimeException('The new file is not allowed.');
        });

        $media = $this->buildMedia($mediaId);
        $media->assign(['path' => 'media/ab/cd/old-file.png', 'fileName' => 'old-file', 'fileExtension' => 'png']);

        [$repo, $service] = $this->createService([new MediaCollection([$media])], $eventDispatcher);

        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->extensionValidator->expects($this->once())->method('validate');
        $this->presignedUrlGenerator->expects($this->never())->method('generate');
        $this->mediaFileCleanup->expects($this->never())->method('removeOldMediaData');

        try {
            $service->prepare(new PresignedUploadPreparePayload(fileName: 'manual', extension: 'csv', mimeType: 'text/csv; charset=utf-8', mediaId: $mediaId, fileSize: $fileSize), $context);

            static::fail('The replace was not stopped.');
        } catch (\RuntimeException $exception) {
            static::assertSame('The new file is not allowed.', $exception->getMessage());
        }

        // uploadedAt stays as it was
        static::assertSame([], $repo->updates);

        static::assertCount(1, $events);
        static::assertSame($mediaId, $events[0]->mediaId);
        static::assertSame('csv', $events[0]->fileExtension);
        static::assertSame('text/csv', $events[0]->mimeType);
        static::assertSame($fileSize, $events[0]->fileSize);
        static::assertSame($context, $events[0]->getContext());
    }

    public function testPrepareForAMediaWithoutFileDispatchesNoReplaceEvent(): void
    {
        $mediaId = '0189b0a1-0000-0000-0000-0000000000dd';

        [, $service] = $this->createService([new MediaCollection([$this->buildMedia($mediaId)])]);

        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->mediaFileCleanup->expects($this->never())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');
        $this->presignedUrlGenerator->expects($this->once())
            ->method('generate')
            ->willReturn(new PresignedUrlResult(
                url: 'https://s3.example.com/upload',
                path: 'media/ab/cd/manual.png',
                expiresAt: new \DateTimeImmutable('+5 minutes'),
            ));

        $service->prepare(new PresignedUploadPreparePayload(fileName: 'manual', extension: 'png', mimeType: 'image/png', mediaId: $mediaId), Context::createDefaultContext());
    }

    public function testFinalizeVerifiesAndUpdatesMedia(): void
    {
        $context = Context::createDefaultContext();
        $mediaId = '0189b0a1-0000-0000-0000-000000000001';
        $path = 'media/ab/cd/test-file.jpg';

        $media = $this->buildMedia($mediaId);

        // 1st search: findMediaWithThumbnails. 2nd search: ensureFileNameIsUnique (non-replace).
        [$repo, $service] = $this->createService([
            new MediaCollection([$media]),
            new MediaCollection(),
        ]);

        $this->mediaPathStrategy->method('generate')->willReturn([$mediaId => $path]);

        $this->presignedUrlGenerator->expects($this->once())
            ->method('getFileMetadata')
            ->with($path, false)
            ->willReturn(new FileMetadataResult(
                size: 12345,
                lastModified: new \DateTimeImmutable(),
                etag: 'd41d8cd98f00b204e9800998ecf8427e',
                contentType: 'image/jpeg',
            ));

        $this->eventDispatcher->expects($this->exactly(3))->method('dispatch');
        $this->mediaFileCleanup->expects($this->once())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');

        $payload = new PresignedUploadFinalizePayload(
            fileName: 'test-file',
            extension: 'jpg',
            mimeType: 'image/jpeg',
            path: $path,
            width: 1920,
            height: 1080,
        );

        $service->finalize($mediaId, $payload, $context);

        static::assertCount(1, $repo->updates);
        $update = $repo->updates[0][0];
        static::assertSame($mediaId, $update['id']);
        static::assertSame('image/jpeg', $update['mimeType']);
        static::assertSame('jpg', $update['fileExtension']);
        static::assertSame(12345, $update['fileSize']);
        static::assertSame('test-file', $update['fileName']);
        static::assertArrayHasKey('uploadedAt', $update);
        static::assertSame('d41d8cd98f00b204e9800998ecf8427e', $update['metaData']['hash']);
        static::assertSame(1920, $update['metaData']['width']);
        static::assertSame(1080, $update['metaData']['height']);
        static::assertSame(\IMAGETYPE_JPEG, $update['metaData']['type']);
    }

    public function testFinalizeReadsTheStoredImageFromTheStorageToDetectItsAiOrigin(): void
    {
        $path = 'media/ab/cd/generated.jpg';
        $storage = $this->createMock(FilesystemOperator::class);
        $storage->expects($this->once())->method('readStream')->with($path)->willReturn($this->streamOf(Image::jpeg(xmpPackets: [Image::xmp(Image::TRAINED)])));

        $aiOrigin = $this->finalizeImageAndGetAiOrigin($path, $storage);

        static::assertSame(MediaAiOrigin::Generated->value, $aiOrigin);
    }

    public function testFinalizeSucceedsWhenTheStoredImageCannotBeRead(): void
    {
        $path = 'media/ab/cd/generated.jpg';
        $storage = static::createStub(FilesystemOperator::class);
        $storage->method('readStream')->willThrowException(UnableToReadFile::fromLocation($path));

        $aiOrigin = $this->finalizeImageAndGetAiOrigin($path, $storage);

        static::assertNull($aiOrigin);
    }

    public function testFinalizeSucceedsWhenTheAiOriginDetectionFails(): void
    {
        $path = 'media/ab/cd/generated.jpg';
        $storage = static::createStub(FilesystemOperator::class);
        $detector = static::createStub(AiOriginDetector::class);
        $detector->method('detectFromStorage')->willThrowException(new \RuntimeException('detection failed'));

        $aiOrigin = $this->finalizeImageAndGetAiOrigin($path, $storage, $detector);

        static::assertNull($aiOrigin);
    }

    public function testFinalizeStripsCharsetFromContentTypeBeforePersisting(): void
    {
        $context = Context::createDefaultContext();
        $mediaId = '0189b0a1-0000-0000-0000-00000000abcd';
        $path = 'media/ab/cd/umlauts.txt';

        $media = $this->buildMedia($mediaId);

        [$repo, $service] = $this->createService([
            new MediaCollection([$media]),
            new MediaCollection(),
        ]);

        $this->mediaPathStrategy->method('generate')->willReturn([$mediaId => $path]);

        $this->eventDispatcher->expects($this->exactly(3))->method('dispatch');
        $this->mediaFileCleanup->expects($this->once())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');

        // S3 stores the canonical Content-Type incl. charset; the persisted entity mimeType must stay bare.
        $this->presignedUrlGenerator->expects($this->once())
            ->method('getFileMetadata')
            ->with($path, false)
            ->willReturn(new FileMetadataResult(
                size: 42,
                lastModified: new \DateTimeImmutable(),
                etag: 'd41d8cd98f00b204e9800998ecf8427e',
                contentType: 'text/plain; charset=utf-8',
            ));

        $payload = new PresignedUploadFinalizePayload(
            fileName: 'umlauts',
            extension: 'txt',
            mimeType: 'text/plain',
            path: $path,
        );

        $service->finalize($mediaId, $payload, $context);

        static::assertCount(1, $repo->updates);
        static::assertSame('text/plain', $repo->updates[0][0]['mimeType']);
    }

    public function testFinalizeRollsBackOrphanUploadOnDuplicateFileName(): void
    {
        // Two concurrent prepares for the same filename both pass isFileNameTaken (neither had a
        // file yet). The slower finalize is the "loser" of the race — ensureFileNameIsUnique must
        // throw AND the already-uploaded S3 object + the orphan media entity must be cleaned up.
        $mediaId = '0189b0a1-0000-0000-0000-00000000cccc';
        $path = 'media/ab/cd/collision.jpg';

        $media = $this->buildMedia($mediaId);

        $collidingMedia = $this->buildMedia('0189b0a1-0000-0000-0000-0000000000cc');
        $collidingMedia->assign([
            'path' => 'media/existing/collision.jpg',
            'fileName' => 'collision',
            'fileExtension' => 'jpg',
        ]);

        [$repo, $service] = $this->createService([
            // 1st search: findMediaWithThumbnails.
            new MediaCollection([$media]),
            // 2nd search: ensureFileNameIsUnique (the winner is already persisted with this name).
            new MediaCollection([$collidingMedia]),
        ]);

        $this->mediaPathStrategy->method('generate')->willReturn([$mediaId => $path]);

        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->mediaFileCleanup->expects($this->never())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');

        // Finalize never reaches verifyFileOnStorage/persistMediaData because uniqueness rejects first.
        $this->presignedUrlGenerator->expects($this->never())->method('getFileMetadata');

        // The last S3 object AND media entity must be cleaned up. Path has been validated, so
        // deleting on the submitted path is safe.
        $this->presignedUrlGenerator->expects($this->once())
            ->method('deleteFromStorage')
            ->with($path, false);

        $this->expectException(MediaException::class);

        $payload = new PresignedUploadFinalizePayload(
            fileName: 'collision',
            extension: 'jpg',
            mimeType: 'image/jpeg',
            path: $path,
        );

        try {
            $service->finalize($mediaId, $payload, Context::createDefaultContext());
        } finally {
            static::assertCount(1, $repo->deletes, 'orphan media entity must be removed on race loss');
            $deleted = $repo->deletes[0][0] ?? [];
            static::assertSame($mediaId, $deleted['id'] ?? null);
        }
    }

    public function testFinalizeThrowsWhenFileNotFoundInS3(): void
    {
        $mediaId = '0189b0a1-0000-0000-0000-000000000002';
        $path = 'media/ab/cd/test-file.jpg';

        $media = $this->buildMedia($mediaId);

        [, $service] = $this->createService([
            new MediaCollection([$media]),
            new MediaCollection(),
        ]);

        $this->mediaPathStrategy->method('generate')->willReturn([$mediaId => $path]);

        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->mediaFileCleanup->expects($this->never())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');

        $this->presignedUrlGenerator->expects($this->once())
            ->method('getFileMetadata')
            ->with($path, false)
            ->willReturn(null);

        // Validation passed (path matches) — cleanup on the validated path is safe.
        $this->presignedUrlGenerator->expects($this->once())
            ->method('deleteFromStorage')
            ->with($path, false);

        $this->expectExceptionObject(MediaException::presignedUploadFinalizeFailed($mediaId));

        $payload = new PresignedUploadFinalizePayload(
            fileName: 'test-file',
            extension: 'jpg',
            mimeType: 'image/jpeg',
            path: $path,
        );

        $service->finalize($mediaId, $payload, Context::createDefaultContext());
    }

    public function testFinalizeKeepsMediaAndStoredFileWhenCallerLacksDeletePrivilege(): void
    {
        $mediaId = '0189b0a1-0000-0000-0000-0000000000dd';
        $path = 'media/ab/cd/test-file.jpg';

        [$repo, $service] = $this->createService([
            new MediaCollection([$this->buildMedia($mediaId)]),
            new MediaCollection(),
        ]);

        $this->mediaPathStrategy->method('generate')->willReturn([$mediaId => $path]);
        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->mediaFileCleanup->expects($this->never())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');
        $this->presignedUrlGenerator->expects($this->once())->method('getFileMetadata')->willReturn(null);
        $this->presignedUrlGenerator->expects($this->never())->method('deleteFromStorage');

        $source = new AdminApiSource(userId: null, integrationId: Uuid::randomHex());
        $source->setPermissions(['media:read', 'media:update']);

        $payload = new PresignedUploadFinalizePayload(
            fileName: 'test-file',
            extension: 'jpg',
            mimeType: 'image/jpeg',
            path: $path,
        );

        try {
            $service->finalize($mediaId, $payload, Context::createDefaultContext($source));
            static::fail('finalize must rethrow the storage verification failure');
        } catch (MediaException $e) {
            static::assertEquals(MediaException::presignedUploadFinalizeFailed($mediaId), $e);
        }

        static::assertSame([], $repo->deletes);
    }

    public function testFinalizeThrowsOnPathMismatchWithoutDeletingSubmittedPath(): void
    {
        $mediaId = '0189b0a1-0000-0000-0000-000000000003';

        $media = $this->buildMedia($mediaId);

        [, $service] = $this->createService([new MediaCollection([$media])]);

        $this->mediaPathStrategy->method('generate')
            ->willReturn([$mediaId => 'media/ab/cd/test-file.jpg']);

        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->mediaFileCleanup->expects($this->never())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');

        // Security invariant: the submitted path must not be touched when validation fails,
        // otherwise an attacker could trigger deletion of an arbitrary victim file by pointing
        // $payload->path at it.
        $this->presignedUrlGenerator->expects($this->never())->method('deleteFromStorage');
        $this->presignedUrlGenerator->expects($this->never())->method('getFileMetadata');

        $this->expectExceptionObject(MediaException::presignedUploadFinalizeFailed($mediaId));

        $payload = new PresignedUploadFinalizePayload(
            fileName: 'test-file',
            extension: 'jpg',
            mimeType: 'image/jpeg',
            path: 'media/tampered/path/evil.jpg',
        );

        $service->finalize($mediaId, $payload, Context::createDefaultContext());
    }

    public function testFinalizeThrowsOnDisallowedExtensionWithoutDeletingSubmittedPath(): void
    {
        $mediaId = '0189b0a1-0000-0000-0000-000000000004';

        $media = $this->buildMedia($mediaId);

        [, $service] = $this->createService([new MediaCollection([$media])]);

        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->mediaFileCleanup->expects($this->never())->method('dispatchThumbnailGeneration');

        $this->extensionValidator->expects($this->once())
            ->method('validate')
            ->with('php', false, static::anything(), $mediaId)
            ->willThrowException(MediaException::fileExtensionNotSupported($mediaId, 'php'));

        // Security invariant: even if the attacker submits a valid victim path, a finalize with a
        // disallowed extension must not cause a storage deletion.
        $this->presignedUrlGenerator->expects($this->never())->method('deleteFromStorage');
        $this->presignedUrlGenerator->expects($this->never())->method('getFileMetadata');

        $this->expectExceptionObject(MediaException::fileExtensionNotSupported($mediaId, 'php'));

        $payload = new PresignedUploadFinalizePayload(
            fileName: 'malicious',
            extension: 'php',
            mimeType: 'application/x-php',
            path: 'media/ab/cd/victims-legit-file.jpg',
        );

        $service->finalize($mediaId, $payload, Context::createDefaultContext());
    }

    public function testPrepareRejectsMismatchingContentTypeBeforeCreatingMedia(): void
    {
        [$repo, $service] = $this->createService();

        $exception = MediaException::invalidFile('The content type "text/html" does not match the file extension "jpg"');

        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->mediaFileCleanup->expects($this->never())->method('dispatchThumbnailGeneration');

        $this->extensionValidator->expects($this->once())
            ->method('validateContentType')
            ->with('jpg', 'text/html')
            ->willThrowException($exception);

        $this->presignedUrlGenerator->expects($this->never())->method('generate');

        $payload = new PresignedUploadPreparePayload(
            fileName: 'disguised',
            extension: 'jpg',
            mimeType: 'text/html',
        );

        $this->expectExceptionObject($exception);

        try {
            $service->prepare($payload, Context::createDefaultContext());
        } finally {
            static::assertSame([], $repo->creates);
        }
    }

    public function testFinalizeRejectsMismatchingContentTypeWithoutDeletingSubmittedPath(): void
    {
        $mediaId = '0189b0a1-0000-0000-0000-000000000005';

        [, $service] = $this->createService([new MediaCollection([$this->buildMedia($mediaId)])]);

        $exception = MediaException::invalidFile('The content type "text/html" does not match the file extension "jpg"');

        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->mediaFileCleanup->expects($this->never())->method('dispatchThumbnailGeneration');

        $this->extensionValidator->expects($this->once())
            ->method('validateContentType')
            ->with('jpg', 'text/html')
            ->willThrowException($exception);

        $this->presignedUrlGenerator->expects($this->never())->method('deleteFromStorage');
        $this->presignedUrlGenerator->expects($this->never())->method('getFileMetadata');

        $this->expectExceptionObject($exception);

        $payload = new PresignedUploadFinalizePayload(
            fileName: 'disguised',
            extension: 'jpg',
            mimeType: 'text/html',
            path: 'media/ab/cd/victims-legit-file.jpg',
        );

        $service->finalize($mediaId, $payload, Context::createDefaultContext());
    }

    public function testFinalizeWithoutDimensionsStoresOnlyHash(): void
    {
        $mediaId = '0189b0a1-0000-0000-0000-000000000005';
        $path = 'media/ab/cd/video.mp4';

        $media = $this->buildMedia($mediaId);

        [$repo, $service] = $this->createService([
            new MediaCollection([$media]),
            new MediaCollection(),
        ]);

        $this->mediaPathStrategy->method('generate')->willReturn([$mediaId => $path]);

        $this->eventDispatcher->expects($this->exactly(3))->method('dispatch');
        $this->mediaFileCleanup->expects($this->once())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');

        $this->presignedUrlGenerator->expects($this->once())
            ->method('getFileMetadata')
            ->willReturn(new FileMetadataResult(
                size: 50_000_000,
                lastModified: new \DateTimeImmutable(),
                etag: 'abc123def456',
                contentType: 'video/mp4',
            ));

        $payload = new PresignedUploadFinalizePayload(
            fileName: 'video',
            extension: 'mp4',
            mimeType: 'video/mp4',
            path: $path,
        );

        $service->finalize($mediaId, $payload, Context::createDefaultContext());

        static::assertCount(1, $repo->updates);
        $update = $repo->updates[0][0];
        static::assertSame(50_000_000, $update['fileSize']);
        static::assertSame(['hash' => 'abc123def456'], $update['metaData']);
    }

    public function testIsAvailableDelegatesToGenerator(): void
    {
        [, $service] = $this->createService();

        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->mediaFileCleanup->expects($this->never())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->never())->method('validate');

        $this->presignedUrlGenerator->expects($this->exactly(2))
            ->method('isSupported')
            ->willReturn(true, false);

        static::assertTrue($service->isAvailable());
        static::assertFalse($service->isAvailable());
    }

    public function testFinalizeReplaceRemovesOldMediaData(): void
    {
        $context = Context::createDefaultContext();
        $mediaId = '0189b0a1-0000-0000-0000-000000000010';
        $oldPath = 'media/ab/cd/old-file.png';
        $newPath = 'media/ef/gh/test-file.jpg';

        $media = $this->buildMedia($mediaId);
        $media->assign(['path' => $oldPath, 'fileName' => 'old-file', 'fileExtension' => 'png']);

        [$repo, $service] = $this->createService([new MediaCollection([$media])]);

        $this->mediaPathStrategy->method('generate')->willReturn([$mediaId => $newPath]);

        $this->eventDispatcher->expects($this->exactly(4))->method('dispatch');
        $this->extensionValidator->expects($this->once())->method('validate');

        $this->presignedUrlGenerator->expects($this->once())
            ->method('getFileMetadata')
            ->with($newPath, false)
            ->willReturn(new FileMetadataResult(
                size: 5000,
                lastModified: new \DateTimeImmutable(),
                etag: 'replace-hash-123',
                contentType: 'image/jpeg',
            ));

        $this->mediaFileCleanup->expects($this->once())
            ->method('removeOldMediaData')
            ->with($media, $context);

        $this->mediaFileCleanup->expects($this->once())
            ->method('dispatchThumbnailGeneration')
            ->with($mediaId, $context);

        $payload = new PresignedUploadFinalizePayload(
            fileName: 'test-file',
            extension: 'jpg',
            mimeType: 'image/jpeg',
            path: $newPath,
            width: 800,
            height: 600,
        );

        $service->finalize($mediaId, $payload, $context);

        static::assertCount(1, $repo->updates);
        $update = $repo->updates[0][0];
        static::assertSame($mediaId, $update['id']);
        static::assertSame('image/jpeg', $update['mimeType']);
        static::assertSame('jpg', $update['fileExtension']);
        static::assertSame(5000, $update['fileSize']);
        static::assertSame('replace-hash-123', $update['metaData']['hash']);
    }

    public function testFinalizeReplaceSamePathDeletesThumbnails(): void
    {
        $context = Context::createDefaultContext();
        $mediaId = '0189b0a1-0000-0000-0000-000000000011';
        $path = 'media/ab/cd/same-file.jpg';

        $media = $this->buildMedia($mediaId);
        $media->assign(['path' => $path, 'fileName' => 'same-file', 'fileExtension' => 'jpg']);

        [, $service] = $this->createService([new MediaCollection([$media])]);

        $this->mediaPathStrategy->method('generate')->willReturn([$mediaId => $path]);

        $this->eventDispatcher->expects($this->exactly(4))->method('dispatch');
        $this->extensionValidator->expects($this->once())->method('validate');

        $this->presignedUrlGenerator->expects($this->once())
            ->method('getFileMetadata')
            ->willReturn(new FileMetadataResult(
                size: 3000,
                lastModified: new \DateTimeImmutable(),
                etag: 'same-path-hash',
                contentType: 'image/jpeg',
            ));

        $this->mediaFileCleanup->expects($this->never())->method('removeOldMediaData');
        $this->mediaFileCleanup->expects($this->once())
            ->method('deleteThumbnails')
            ->with($media, $context);

        $payload = new PresignedUploadFinalizePayload(
            fileName: 'same-file',
            extension: 'jpg',
            mimeType: 'image/jpeg',
            path: $path,
            width: 640,
            height: 480,
        );

        $service->finalize($mediaId, $payload, $context);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function rejectedUploads(): iterable
    {
        yield 'an upload on a new path is removed' => ['media/ef/gh/manual.xlsx', 1];
        yield 'an upload on the old path stays, it overwrote the old file' => ['media/ab/cd/manual.pdf', 0];
    }

    #[DataProvider('rejectedUploads')]
    public function testAListenerCanStopAReplaceBeforeTheOldFileIsRemoved(string $newPath, int $deletes): void
    {
        $context = Context::createDefaultContext();
        $mediaId = '0189b0a1-0000-0000-0000-000000000012';

        $media = $this->buildMedia($mediaId);
        $media->assign(['path' => 'media/ab/cd/manual.pdf', 'fileName' => 'manual', 'fileExtension' => 'pdf']);

        $events = [];
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(BeforeMediaFileReplacedEvent::class, static function (BeforeMediaFileReplacedEvent $event) use (&$events): void {
            $events[] = $event;

            throw new \RuntimeException('The new file is not allowed.');
        });

        [$repo, $service] = $this->createService([new MediaCollection([$media])], $eventDispatcher);

        $this->mediaPathStrategy->method('generate')->willReturn([$mediaId => $newPath]);
        $this->presignedUrlGenerator->expects($this->once())->method('getFileMetadata')->willReturn(new FileMetadataResult(
            size: 5000,
            lastModified: new \DateTimeImmutable(),
            contentType: 'text/csv; charset=utf-8',
        ));

        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->extensionValidator->expects($this->once())->method('validate');
        $this->mediaFileCleanup->expects($this->never())->method('removeOldMediaData');
        $this->mediaFileCleanup->expects($this->never())->method('deleteThumbnails');
        $this->presignedUrlGenerator->expects($this->exactly($deletes))->method('deleteFromStorage')->with($newPath, false);

        try {
            $service->finalize($mediaId, new PresignedUploadFinalizePayload(fileName: 'manual', extension: 'csv', mimeType: 'text/csv', path: $newPath), $context);

            static::fail('The replace was not stopped.');
        } catch (\RuntimeException $exception) {
            static::assertSame('The new file is not allowed.', $exception->getMessage());
        }

        static::assertSame([], $repo->updates);

        static::assertCount(1, $events);
        static::assertSame($mediaId, $events[0]->mediaId);
        static::assertSame('csv', $events[0]->fileExtension);
        static::assertSame('text/csv', $events[0]->mimeType);
        static::assertSame(5000, $events[0]->fileSize);
        static::assertSame($context, $events[0]->getContext());
    }

    public function testPreparePrivateUploadIsSignedAsPrivate(): void
    {
        // isFileNameTaken search — no duplicates.
        [$repo, $service] = $this->createService([new MediaCollection()]);

        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->mediaFileCleanup->expects($this->never())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');

        $this->presignedUrlGenerator->expects($this->once())
            ->method('generate')
            ->with(static::anything(), 'application/pdf', true)
            ->willReturn(new PresignedUrlResult(
                url: 'https://private-bucket.s3.example.com/presigned-url',
                path: 'media/ab/cd/secret.pdf',
                expiresAt: new \DateTimeImmutable('+5 minutes'),
            ));

        $payload = new PresignedUploadPreparePayload(
            fileName: 'secret',
            extension: 'pdf',
            mimeType: 'application/pdf',
            private: true,
        );

        $result = $service->prepare($payload, Context::createDefaultContext());

        static::assertTrue($repo->creates[0][0]['private']);
        static::assertSame('https://private-bucket.s3.example.com/presigned-url', $result->url);
    }

    public function testFinalizePrivateUploadIsVerifiedAsPrivate(): void
    {
        $context = Context::createDefaultContext();
        $mediaId = '0189b0a1-0000-0000-0000-0000000000dd';
        $path = 'media/ab/cd/secret.pdf';

        $media = $this->buildMedia($mediaId, true);

        // 1st search: findMediaWithThumbnails. 2nd search: ensureFileNameIsUnique (non-replace).
        [, $service] = $this->createService([
            new MediaCollection([$media]),
            new MediaCollection(),
        ]);

        $this->mediaPathStrategy->method('generate')->willReturn([$mediaId => $path]);

        $this->eventDispatcher->expects($this->exactly(3))->method('dispatch');
        $this->mediaFileCleanup->expects($this->once())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');

        $this->presignedUrlGenerator->expects($this->once())
            ->method('getFileMetadata')
            ->with($path, true)
            ->willReturn(new FileMetadataResult(
                size: 2048,
                lastModified: new \DateTimeImmutable(),
                etag: 'd41d8cd98f00b204e9800998ecf8427e',
                contentType: 'application/pdf',
            ));

        $payload = new PresignedUploadFinalizePayload(
            fileName: 'secret',
            extension: 'pdf',
            mimeType: 'application/pdf',
            path: $path,
        );

        $service->finalize($mediaId, $payload, $context);
    }

    public function testFinalizeFindsPrivateMediaThatOnlySystemScopeSees(): void
    {
        $mediaId = '0189b0a1-0000-0000-0000-0000000000ee';
        $path = 'media/ab/cd/label.pdf';

        [$repo, $service] = $this->createService([
            $this->visibleInSystemScopeOnly($this->buildMedia($mediaId, true)),
            new MediaCollection(),
        ]);

        $this->mediaPathStrategy->method('generate')->willReturn([$mediaId => $path]);

        $this->eventDispatcher->expects($this->exactly(3))->method('dispatch');
        $this->mediaFileCleanup->expects($this->once())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');

        $this->presignedUrlGenerator->expects($this->once())->method('getFileMetadata')->willReturn(new FileMetadataResult(
            size: 2048,
            lastModified: new \DateTimeImmutable(),
            etag: 'd41d8cd98f00b204e9800998ecf8427e',
            contentType: 'application/pdf',
        ));

        $payload = new PresignedUploadFinalizePayload(
            fileName: 'label',
            extension: 'pdf',
            mimeType: 'application/pdf',
            path: $path,
        );

        $service->finalize($mediaId, $payload, Context::createDefaultContext(new AdminApiSource(null)));

        static::assertCount(1, $repo->updates);
        static::assertSame($mediaId, $repo->updates[0][0]['id']);
    }

    public function testPrepareReplaceFindsPrivateMediaThatOnlySystemScopeSees(): void
    {
        $mediaId = '0189b0a1-0000-0000-0000-0000000000ff';

        [, $service] = $this->createService([
            $this->visibleInSystemScopeOnly($this->buildMedia($mediaId, true)),
        ]);

        $this->eventDispatcher->expects($this->never())->method('dispatch');
        $this->mediaFileCleanup->expects($this->never())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');

        $this->presignedUrlGenerator->expects($this->once())
            ->method('generate')
            ->with(static::anything(), 'application/pdf', true)
            ->willReturn(new PresignedUrlResult(
                url: 'https://private-bucket.s3.example.com/replace',
                path: 'media/ab/cd/label.pdf',
                expiresAt: new \DateTimeImmutable('+5 minutes'),
            ));

        $payload = new PresignedUploadPreparePayload(
            fileName: 'label',
            extension: 'pdf',
            mimeType: 'application/pdf',
            mediaId: $mediaId,
        );

        $result = $service->prepare($payload, Context::createDefaultContext(new AdminApiSource(null)));

        static::assertSame($mediaId, $result->mediaId);
    }

    private function finalizeImageAndGetAiOrigin(string $path, FilesystemOperator $storage, ?AiOriginDetector $aiOriginDetector = null): mixed
    {
        $mediaId = '0189b0a1-0000-0000-0000-000000000001';
        $typeDetector = static::createStub(TypeDetector::class);
        $typeDetector->method('detect')->willReturn(new ImageType());

        [$repo, $service] = $this->createService(
            [new MediaCollection([$this->buildMedia($mediaId)]), new MediaCollection()],
            typeDetector: $typeDetector,
            storage: $storage,
            aiOriginDetector: $aiOriginDetector,
        );

        $this->mediaPathStrategy->method('generate')->willReturn([$mediaId => $path]);
        $this->eventDispatcher->expects($this->exactly(3))->method('dispatch');
        $this->mediaFileCleanup->expects($this->once())->method('dispatchThumbnailGeneration');
        $this->extensionValidator->expects($this->once())->method('validate');
        $this->presignedUrlGenerator->expects($this->once())->method('getFileMetadata')->willReturn(new FileMetadataResult(
            size: 12345,
            lastModified: new \DateTimeImmutable(),
            etag: 'etag',
            contentType: 'image/jpeg',
        ));

        $service->finalize(
            $mediaId,
            new PresignedUploadFinalizePayload(fileName: 'generated', extension: 'jpg', mimeType: 'image/jpeg', path: $path),
            Context::createDefaultContext(),
        );

        static::assertCount(1, $repo->updates);

        return $repo->updates[0][0]['aiOrigin'];
    }

    private function streamOf(string $bytes): mixed
    {
        $stream = fopen('php://memory', 'r+b');
        static::assertIsResource($stream);
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    /**
     * @param list<MediaCollection|\Closure(Criteria, Context): MediaCollection> $searches
     *
     * @return array{StaticEntityRepository<MediaCollection>, PresignedMediaUploadService}
     */
    private function createService(
        array $searches = [],
        ?EventDispatcherInterface $eventDispatcher = null,
        ?TypeDetector $typeDetector = null,
        ?FilesystemOperator $storage = null,
        ?AiOriginDetector $aiOriginDetector = null,
    ): array {
        $repo = new StaticEntityRepository($searches);
        $exifReader = new ExifReader();

        $service = new PresignedMediaUploadService(
            $repo,
            $this->presignedUrlGenerator,
            $eventDispatcher ?? $this->eventDispatcher,
            $typeDetector ?? static::createStub(TypeDetector::class),
            $this->mediaFileCleanup,
            $this->extensionValidator,
            $this->mediaPathStrategy,
            new NullLogger(),
            new NativeClock(),
            $aiOriginDetector ?? new AiOriginDetector(
                [new JpegReader($exifReader)],
                [new XmpDigitalSourceTypeProcessor()],
                $storage ?? static::createStub(FilesystemOperator::class),
                static::createStub(FilesystemOperator::class),
                new MockHttpClient(),
            ),
        );

        return [$repo, $service];
    }

    /**
     * Stands in for MediaVisibilityRestrictionSubscriber.
     *
     * @return \Closure(Criteria, Context): MediaCollection
     */
    private function visibleInSystemScopeOnly(MediaEntity $media): \Closure
    {
        return static fn (Criteria $criteria, Context $context): MediaCollection => new MediaCollection(
            $context->getScope() === Context::SYSTEM_SCOPE ? [$media] : []
        );
    }

    private function buildMedia(string $mediaId, bool $private = false): MediaEntity
    {
        $media = new MediaEntity();
        $media->setId($mediaId);
        $media->setUploadedAt(new \DateTime());
        $media->setPrivate($private);
        $media->setThumbnails(new MediaThumbnailCollection());

        return $media;
    }
}
