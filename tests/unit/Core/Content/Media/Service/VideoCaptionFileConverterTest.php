<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\File\FileNameProvider;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Content\Media\Service\VideoCaptionFileConverter;
use Shopware\Core\Content\Media\VideoCaption\SrtToWebVttConverter;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(VideoCaptionFileConverter::class)]
class VideoCaptionFileConverterTest extends TestCase
{
    private const SRT_FILE_ID = '0190a0000000700000000000000000c1';
    private const FOLDER_ID = '0190a0000000700000000000000000d1';

    private Context $context;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();
    }

    public function testStoresAWebVttCopyNextToTheSubRipFile(): void
    {
        $repository = new StaticEntityRepository([new MediaCollection([$this->srtFile()])]);

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->method('loadFile')->willReturn("1\n00:00:00,500 --> 00:00:02,500\nHello\n");

        $fileNameProvider = static::createStub(FileNameProvider::class);
        $fileNameProvider->method('provide')->willReturn('small-en_(1)');

        $saved = [];
        $mediaService->expects($this->once())->method('saveFile')->willReturnCallback(
            static function (string $blob, string $extension, string $contentType, string $fileName, Context $context, ?string $folder, ?string $mediaId, bool $private) use (&$saved): string {
                $saved = [$blob, $extension, $contentType, $fileName, $mediaId, $private];

                return (string) $mediaId;
            }
        );

        $converter = new VideoCaptionFileConverter($repository, $mediaService, $fileNameProvider, new SrtToWebVttConverter());

        $targetId = $converter->convertToWebVtt(self::SRT_FILE_ID, $this->context);

        static::assertNotSame(self::SRT_FILE_ID, $targetId);
        static::assertSame(
            [[['id' => $targetId, 'mediaFolderId' => self::FOLDER_ID, 'private' => false]]],
            $repository->creates,
        );
        static::assertSame(
            ["WEBVTT\n\n00:00:00.500 --> 00:00:02.500\nHello\n", 'vtt', 'text/vtt', 'small-en_(1)', $targetId, false],
            $saved,
        );
    }

    public function testKeepsTheCopyOfAPrivateSubRipFilePrivate(): void
    {
        $source = $this->srtFile();
        $source->setPrivate(true);

        $repository = new StaticEntityRepository([new MediaCollection([$source])]);

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->method('loadFile')->willReturn("1\n00:00:00,500 --> 00:00:02,500\nHello\n");

        $savedAsPrivate = null;
        $mediaService->expects($this->once())->method('saveFile')->willReturnCallback(
            static function (string $blob, string $extension, string $contentType, string $fileName, Context $context, ?string $folder, ?string $mediaId, bool $private) use (&$savedAsPrivate): string {
                $savedAsPrivate = $private;

                return (string) $mediaId;
            }
        );

        $converter = new VideoCaptionFileConverter(
            $repository,
            $mediaService,
            static::createStub(FileNameProvider::class),
            new SrtToWebVttConverter(),
        );

        $targetId = $converter->convertToWebVtt(self::SRT_FILE_ID, $this->context);

        static::assertSame(
            [[['id' => $targetId, 'mediaFolderId' => self::FOLDER_ID, 'private' => true]]],
            $repository->creates,
        );
        static::assertTrue($savedAsPrivate);
    }

    public function testThrowsWhenTheMediaDoesNotExist(): void
    {
        $this->expectExceptionObject(MediaException::mediaNotFound(self::SRT_FILE_ID));

        $this->converter(new MediaCollection())->convertToWebVtt(self::SRT_FILE_ID, $this->context);
    }

    public function testThrowsWhenTheMediaIsNoSubRipFile(): void
    {
        $file = $this->srtFile();
        $file->setFileExtension('vtt');

        $this->expectExceptionObject(MediaException::mediaFileTypeNotSupported(self::SRT_FILE_ID, 'srt'));

        $this->converter(new MediaCollection([$file]))->convertToWebVtt(self::SRT_FILE_ID, $this->context);
    }

    public function testThrowsWhenTheFileWasNeverUploaded(): void
    {
        $file = new MediaEntity();
        $file->setId(self::SRT_FILE_ID);
        $file->setFileExtension('srt');

        $this->expectExceptionObject(MediaException::missingFile(self::SRT_FILE_ID));

        $this->converter(new MediaCollection([$file]))->convertToWebVtt(self::SRT_FILE_ID, $this->context);
    }

    public function testThrowsWhenTheFileIsTooLarge(): void
    {
        $file = $this->srtFile();
        $file->setFileSize(5 * 1024 * 1024 + 1);

        $this->expectExceptionObject(MediaException::fileSizeLimitExceeded());

        $this->converter(new MediaCollection([$file]))->convertToWebVtt(self::SRT_FILE_ID, $this->context);
    }

    public function testDoesNotCreateMediaForAFileWithoutCaptions(): void
    {
        $repository = new StaticEntityRepository([new MediaCollection([$this->srtFile()])]);

        $mediaService = static::createStub(MediaService::class);
        $mediaService->method('loadFile')->willReturn('not a caption file');

        $converter = new VideoCaptionFileConverter(
            $repository,
            $mediaService,
            static::createStub(FileNameProvider::class),
            new SrtToWebVttConverter(),
        );

        try {
            $converter->convertToWebVtt(self::SRT_FILE_ID, $this->context);
            static::fail('Expected the conversion to be rejected');
        } catch (MediaException $exception) {
            static::assertSame(MediaException::MEDIA_INVALID_FILE, $exception->getErrorCode());
        }

        static::assertSame([], $repository->creates);
    }

    private function converter(MediaCollection $searchResult): VideoCaptionFileConverter
    {
        return new VideoCaptionFileConverter(
            new StaticEntityRepository([$searchResult]),
            static::createStub(MediaService::class),
            static::createStub(FileNameProvider::class),
            new SrtToWebVttConverter(),
        );
    }

    private function srtFile(): MediaEntity
    {
        $file = new MediaEntity();
        $file->setId(self::SRT_FILE_ID);
        $file->setFileName('small-en');
        $file->setFileExtension('srt');
        $file->setMimeType('application/x-subrip');
        $file->setFileSize(1024);
        $file->setMediaFolderId(self::FOLDER_ID);

        return $file;
    }
}
