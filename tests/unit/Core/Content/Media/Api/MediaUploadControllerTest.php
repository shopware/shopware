<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Api\MediaUploadController;
use Shopware\Core\Content\Media\File\FileNameProvider;
use Shopware\Core\Content\Media\File\FileSaver;
use Shopware\Core\Content\Media\File\MediaFile;
use Shopware\Core\Content\Media\MediaAiOrigin;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Framework\Api\Response\ResponseFactoryInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(MediaUploadController::class)]
class MediaUploadControllerTest extends TestCase
{
    public static bool $simulateFailedTempnam = false;

    /**
     * @var list<string>
     */
    public static array $createdTempFiles = [];

    private FileSaver&Stub $fileSaver;

    private MediaService&Stub $mediaService;

    private FileNameProvider&Stub $fileNameProvider;

    private ResponseFactoryInterface&Stub $responseFactory;

    protected function setUp(): void
    {
        $this->fileSaver = static::createStub(FileSaver::class);
        $this->mediaService = static::createStub(MediaService::class);
        $this->fileNameProvider = static::createStub(FileNameProvider::class);
        $this->responseFactory = static::createStub(ResponseFactoryInterface::class);
    }

    protected function tearDown(): void
    {
        self::$simulateFailedTempnam = false;

        foreach (self::$createdTempFiles as $tempFile) {
            if (is_file($tempFile)) {
                unlink($tempFile);
            }
        }

        self::$createdTempFiles = [];
    }

    public function testRemoveNonPrintingCharactersInFileNameBeforeUpload(): void
    {
        $invalidFileName = 'file­name.png';
        $mediaId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $request = new Request(['fileName' => $invalidFileName]);

        $uploadFile = new MediaFile(
            '/tmp/foo/bar/baz',
            'image/png',
            'png',
            1000,
            Uuid::randomHex()
        );

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->expects($this->once())
            ->method('fetchFile')
            ->willReturn($uploadFile);

        $fileSaver = $this->createMock(FileSaver::class);
        $fileSaver->expects($this->once())
            ->method('persistFileToMedia')
            ->with($uploadFile, 'filename.png', $mediaId, $context);

        $mediaUploadController = new MediaUploadController(
            $mediaService,
            $fileSaver,
            $this->fileNameProvider,
            new MediaDefinition(),
            new EventDispatcher(),
            new StaticEntityRepository([], new MediaDefinition()),
        );

        $mediaUploadController->upload($request, $mediaId, $context, $this->responseFactory);
    }

    public function testSavesTheAiOriginSentWithTheUpload(): void
    {
        $mediaId = Uuid::randomHex();
        $context = Context::createDefaultContext();
        $mediaRepository = new StaticEntityRepository([], new MediaDefinition());
        $this->mediaService->method('fetchFile')->willReturn(new MediaFile('/tmp/foo', 'image/png', 'png', 1000, Uuid::randomHex()));

        $controller = new MediaUploadController($this->mediaService, $this->fileSaver, $this->fileNameProvider, new MediaDefinition(), new EventDispatcher(), $mediaRepository);
        $controller->upload(new Request(['fileName' => 'image', 'aiOrigin' => 'ai_generated']), $mediaId, $context, $this->responseFactory);

        static::assertSame([[['id' => $mediaId, 'aiOrigin' => MediaAiOrigin::Generated->value]]], $mediaRepository->updates);
    }

    public function testRejectsAnUnknownAiOriginBeforeUploading(): void
    {
        $mediaService = $this->createMock(MediaService::class);
        $mediaService->expects($this->never())->method('fetchFile');
        $controller = new MediaUploadController($mediaService, $this->fileSaver, $this->fileNameProvider, new MediaDefinition(), new EventDispatcher(), new StaticEntityRepository([], new MediaDefinition()));

        $this->expectExceptionObject(MediaException::invalidRequestParameter('aiOrigin'));

        $controller->upload(new Request(['fileName' => 'image', 'aiOrigin' => 'yes']), Uuid::randomHex(), Context::createDefaultContext(), $this->responseFactory);
    }

    public function testRemoveNonPrintingCharactersInFileNameBeforeRename(): void
    {
        $invalidFileName = 'file­name.png';
        $mediaId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $request = new Request([], ['fileName' => $invalidFileName]);

        $fileSaver = $this->createMock(FileSaver::class);
        $fileSaver->expects($this->once())
            ->method('renameMedia')
            ->with($mediaId, 'filename.png', $context);

        $mediaUploadController = new MediaUploadController(
            $this->mediaService,
            $fileSaver,
            $this->fileNameProvider,
            new MediaDefinition(),
            new EventDispatcher(),
            new StaticEntityRepository([], new MediaDefinition()),
        );

        $mediaUploadController->renameMediaFile($request, $mediaId, $context, $this->responseFactory);
    }

    public function testRemoveNonPrintingCharactersInFileNameBeforeProvideName(): void
    {
        $invalidFileName = 'file­name.png';
        $mediaId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $request = new Request([
            'fileName' => $invalidFileName,
            'extension' => 'jpg',
            'mediaId' => $mediaId,
        ]);

        $fileNameProvider = $this->createMock(FileNameProvider::class);
        $fileNameProvider->expects($this->once())
            ->method('provide')
            ->with('filename.png', 'jpg', $mediaId, $context);

        $mediaUploadController = new MediaUploadController(
            $this->mediaService,
            $this->fileSaver,
            $fileNameProvider,
            new MediaDefinition(),
            new EventDispatcher(),
            new StaticEntityRepository([], new MediaDefinition()),
        );

        $mediaUploadController->provideName($request, $context);
    }

    public function testRenameThrowsWhenEmptyFileName(): void
    {
        $mediaId = Uuid::randomHex();
        $context = Context::createDefaultContext();
        $request = new Request([], ['fileName' => '']);

        $this->expectExceptionObject(MediaException::emptyMediaFilename());

        $controller = new MediaUploadController(
            $this->mediaService,
            $this->fileSaver,
            $this->fileNameProvider,
            new MediaDefinition(),
            new EventDispatcher(),
            new StaticEntityRepository([], new MediaDefinition()),
        );

        $controller->renameMediaFile($request, $mediaId, $context, $this->responseFactory);
    }

    public function testProvideNameThrowsWhenEmptyFileName(): void
    {
        $context = Context::createDefaultContext();
        $request = new Request(['fileName' => '', 'extension' => 'jpg']);

        $this->expectExceptionObject(MediaException::emptyMediaFilename());

        $controller = new MediaUploadController(
            $this->mediaService,
            $this->fileSaver,
            $this->fileNameProvider,
            new MediaDefinition(),
            new EventDispatcher(),
            new StaticEntityRepository([], new MediaDefinition()),
        );

        $controller->provideName($request, $context);
    }

    public function testProvideNameThrowsWhenMissingExtension(): void
    {
        $context = Context::createDefaultContext();
        $request = new Request(['fileName' => 'test', 'extension' => '']);

        $this->expectExceptionObject(MediaException::missingFileExtension());

        $controller = new MediaUploadController(
            $this->mediaService,
            $this->fileSaver,
            $this->fileNameProvider,
            new MediaDefinition(),
            new EventDispatcher(),
            new StaticEntityRepository([], new MediaDefinition()),
        );

        $controller->provideName($request, $context);
    }

    public function testUploadThrowsWhenTempFileCannotBeCreated(): void
    {
        self::$simulateFailedTempnam = true;

        $this->expectExceptionObject(MediaException::cannotCreateTempFile());

        $controller = new MediaUploadController(
            $this->mediaService,
            $this->fileSaver,
            $this->fileNameProvider,
            new MediaDefinition(),
            new EventDispatcher(),
            new StaticEntityRepository([], new MediaDefinition()),
        );

        $controller->upload(new Request(), Uuid::randomHex(), Context::createDefaultContext(), $this->responseFactory);
    }

    public function testUploadThrowsOnIllegalFileName(): void
    {
        $this->expectExceptionObject(MediaException::illegalFileName("\xFF\xFE", 'Path encoding is invalid'));

        $controller = new MediaUploadController(
            $this->mediaService,
            $this->fileSaver,
            $this->fileNameProvider,
            new MediaDefinition(),
            new EventDispatcher(),
            new StaticEntityRepository([], new MediaDefinition()),
        );

        $controller->upload(new Request(['fileName' => "\xFF\xFE"]), Uuid::randomHex(), Context::createDefaultContext(), $this->responseFactory);
    }

    public function testUploadDoesNotCreateTempFileForIllegalFileName(): void
    {
        $controller = new MediaUploadController(
            $this->mediaService,
            $this->fileSaver,
            $this->fileNameProvider,
            new MediaDefinition(),
            new EventDispatcher(),
            new StaticEntityRepository([], new MediaDefinition()),
        );

        try {
            $controller->upload(new Request(['fileName' => "\xFF\xFE"]), Uuid::randomHex(), Context::createDefaultContext(), $this->responseFactory);
            static::fail('Expected an illegal file name exception');
        } catch (MediaException $e) {
            static::assertSame(MediaException::illegalFileName("\xFF\xFE", 'Path encoding is invalid')->getMessage(), $e->getMessage());
        }

        static::assertSame([], self::$createdTempFiles);
    }

    public function testRenameThrowsOnIllegalFileName(): void
    {
        $this->expectExceptionObject(MediaException::illegalFileName("\xFF\xFE", 'Path encoding is invalid'));

        $controller = new MediaUploadController(
            $this->mediaService,
            $this->fileSaver,
            $this->fileNameProvider,
            new MediaDefinition(),
            new EventDispatcher(),
            new StaticEntityRepository([], new MediaDefinition()),
        );

        $controller->renameMediaFile(new Request([], ['fileName' => "\xFF\xFE"]), Uuid::randomHex(), Context::createDefaultContext(), $this->responseFactory);
    }

    public function testProvideNameThrowsOnIllegalFileName(): void
    {
        $this->expectExceptionObject(MediaException::illegalFileName("\xFF\xFE", 'Path encoding is invalid'));

        $controller = new MediaUploadController(
            $this->mediaService,
            $this->fileSaver,
            $this->fileNameProvider,
            new MediaDefinition(),
            new EventDispatcher(),
            new StaticEntityRepository([], new MediaDefinition()),
        );

        $controller->provideName(new Request(['fileName' => "\xFF\xFE", 'extension' => 'png']), Context::createDefaultContext());
    }
}

namespace Shopware\Core\Content\Media\Api;

use Shopware\Tests\Unit\Core\Content\Media\Api\MediaUploadControllerTest;

function tempnam(string $dir, string $prefix): string|false
{
    if (MediaUploadControllerTest::$simulateFailedTempnam) {
        return false;
    }

    $tempFile = \tempnam($dir, $prefix);

    if (\is_string($tempFile)) {
        MediaUploadControllerTest::$createdTempFiles[] = $tempFile;
    }

    return $tempFile;
}
