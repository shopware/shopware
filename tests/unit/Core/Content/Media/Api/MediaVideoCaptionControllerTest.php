<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Api\MediaVideoCaptionController;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Content\Media\MediaType\VideoType;
use Shopware\Core\Content\Media\Service\VideoCaptionFileConverter;
use Shopware\Core\Content\Media\Service\VideoCaptionService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(MediaVideoCaptionController::class)]
class MediaVideoCaptionControllerTest extends TestCase
{
    private const VIDEO_ID = '0190a0000000700000000000000000a1';
    private const CAPTION_FILE_ID = '0190a0000000700000000000000000b1';

    public function testPassesNormalizedCaptionsToTheService(): void
    {
        $video = new MediaEntity();
        $video->setId(self::VIDEO_ID);
        $video->setMimeType('video/mp4');
        $video->setMediaType(new VideoType());

        $file = new MediaEntity();
        $file->setId(self::CAPTION_FILE_ID);
        $file->setFileName('captions');
        $file->setFileExtension('vtt');
        $file->setMimeType('text/vtt');

        $repository = new StaticEntityRepository([
            new MediaCollection([$video]),
            new MediaCollection([$file]),
            new MediaCollection(),
        ]);

        $response = (new MediaVideoCaptionController(new VideoCaptionService($repository), static::createStub(MediaService::class), static::createStub(VideoCaptionFileConverter::class)))->assignVideoCaptions(
            self::VIDEO_ID,
            new Request([], ['captions' => [
                ['mediaId' => self::CAPTION_FILE_ID, 'language' => 'de-DE', 'label' => '  Deutsch  '],
            ]]),
            Context::createDefaultContext(),
        );

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        static::assertSame([
            ['mediaId' => self::CAPTION_FILE_ID, 'language' => 'de-DE', 'label' => 'Deutsch', 'default' => false],
        ], $repository->updates[0][0]['metaData']['video']['captions']);
    }

    public function testServesTheTextOfACaptionFile(): void
    {
        $file = new MediaEntity();
        $file->setId(self::CAPTION_FILE_ID);
        $file->setFileName('captions');
        $file->setFileExtension('vtt');
        $file->setMimeType('text/vtt');

        $mediaService = static::createStub(MediaService::class);
        $mediaService->method('loadFile')->willReturn("WEBVTT\n\n00:00.000 --> 00:02.000\nHello");

        $controller = new MediaVideoCaptionController(
            new VideoCaptionService(new StaticEntityRepository([new MediaCollection([$file])])),
            $mediaService,
            static::createStub(VideoCaptionFileConverter::class),
        );

        $response = $controller->getVideoCaptionFile(self::CAPTION_FILE_ID, Context::createDefaultContext());

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame("WEBVTT\n\n00:00.000 --> 00:02.000\nHello", $response->getContent());
        static::assertSame('text/vtt; charset=utf-8', $response->headers->get('Content-Type'));
    }

    public function testDoesNotServeMediaThatIsNoCaptionFile(): void
    {
        $image = new MediaEntity();
        $image->setId(self::CAPTION_FILE_ID);
        $image->setFileName('image');
        $image->setFileExtension('png');
        $image->setMimeType('image/png');

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->expects($this->never())->method('loadFile');

        $controller = new MediaVideoCaptionController(
            new VideoCaptionService(new StaticEntityRepository([new MediaCollection([$image])])),
            $mediaService,
            static::createStub(VideoCaptionFileConverter::class),
        );

        $this->expectExceptionObject(MediaException::mediaFileTypeNotSupported(self::CAPTION_FILE_ID, 'vtt'));

        $controller->getVideoCaptionFile(self::CAPTION_FILE_ID, Context::createDefaultContext());
    }

    public function testReturnsTheIdOfTheConvertedCaptionFile(): void
    {
        $converter = static::createStub(VideoCaptionFileConverter::class);
        $converter->method('convertToWebVtt')->willReturn('new-web-vtt-id');

        $controller = new MediaVideoCaptionController(
            new VideoCaptionService(StaticEntityRepository::of(MediaCollection::class, [])),
            static::createStub(MediaService::class),
            $converter,
        );

        $response = $controller->convertCaptionFile(self::CAPTION_FILE_ID, Context::createDefaultContext());

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame('{"mediaId":"new-web-vtt-id"}', $response->getContent());
    }

    public function testBlankLabelIsStoredAsNull(): void
    {
        $video = new MediaEntity();
        $video->setId(self::VIDEO_ID);
        $video->setMimeType('video/mp4');

        $file = new MediaEntity();
        $file->setId(self::CAPTION_FILE_ID);
        $file->setFileName('captions');
        $file->setFileExtension('vtt');
        $file->setMimeType('text/vtt');

        $repository = new StaticEntityRepository([
            new MediaCollection([$video]),
            new MediaCollection([$file]),
            new MediaCollection(),
        ]);

        (new MediaVideoCaptionController(new VideoCaptionService($repository), static::createStub(MediaService::class), static::createStub(VideoCaptionFileConverter::class)))->assignVideoCaptions(
            self::VIDEO_ID,
            new Request([], ['captions' => [
                ['mediaId' => self::CAPTION_FILE_ID, 'language' => 'en', 'label' => '   ', 'default' => true],
            ]]),
            Context::createDefaultContext(),
        );

        static::assertNull($repository->updates[0][0]['metaData']['video']['captions'][0]['label']);
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidPayloadProvider')]
    public function testRejectsInvalidPayload(array $payload, string $parameter): void
    {
        $repository = StaticEntityRepository::of(MediaCollection::class, []);

        $this->expectExceptionObject(MediaException::invalidRequestParameter($parameter));

        (new MediaVideoCaptionController(new VideoCaptionService($repository), static::createStub(MediaService::class), static::createStub(VideoCaptionFileConverter::class)))->assignVideoCaptions(
            self::VIDEO_ID,
            new Request([], $payload),
            Context::createDefaultContext(),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidPayloadProvider(): iterable
    {
        yield 'captions are required so an empty body cannot wipe them by accident' => [
            [],
            'captions',
        ];

        yield 'captions must be a list' => [
            ['captions' => 'en'],
            'captions',
        ];

        yield 'every caption must be an object' => [
            ['captions' => ['en']],
            'captions',
        ];

        yield 'the caption file must be referenced by a valid id' => [
            ['captions' => [['mediaId' => 'not-a-uuid', 'language' => 'en']]],
            'captions.mediaId',
        ];

        yield 'the language is required' => [
            ['captions' => [['mediaId' => self::CAPTION_FILE_ID]]],
            'captions.language',
        ];

        yield 'the language must be a language tag because it ends up in the srclang attribute' => [
            ['captions' => [['mediaId' => self::CAPTION_FILE_ID, 'language' => 'en"><script>']]],
            'captions.language',
        ];

        yield 'the label must be text' => [
            ['captions' => [['mediaId' => self::CAPTION_FILE_ID, 'language' => 'en', 'label' => ['Deutsch']]]],
            'captions.label',
        ];

        yield 'the label must fit into 255 characters' => [
            ['captions' => [['mediaId' => self::CAPTION_FILE_ID, 'language' => 'en', 'label' => str_repeat('a', 256)]]],
            'captions.label',
        ];

        yield 'the default flag must be a boolean' => [
            ['captions' => [['mediaId' => self::CAPTION_FILE_ID, 'language' => 'en', 'default' => 'yes']]],
            'captions.default',
        ];
    }
}
