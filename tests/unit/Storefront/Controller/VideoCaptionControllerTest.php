<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Content\Media\Service\VideoCaptionService;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Controller\VideoCaptionController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(VideoCaptionController::class)]
class VideoCaptionControllerTest extends TestCase
{
    private const VIDEO_ID = '0190a0000000700000000000000000a1';
    private const CAPTION_FILE_ID = '0190a0000000700000000000000000b1';
    private const CAPTIONS = "WEBVTT\n\n00:00.000 --> 00:02.000\nHello\n";

    public function testServesTheTextOfALinkedCaptionFileAlsoWhenItIsPrivate(): void
    {
        $context = Context::createDefaultContext(new SalesChannelApiSource('sales-channel'));

        $videoCaptionService = $this->createMock(VideoCaptionService::class);
        $videoCaptionService->expects($this->once())
            ->method('getLinkedCaptionFile')
            ->with(self::VIDEO_ID, self::CAPTION_FILE_ID, $context)
            ->willReturn($this->captionFile());

        $loadedInScope = null;
        $mediaService = static::createStub(MediaService::class);
        $mediaService->method('loadFile')->willReturnCallback(
            static function (string $mediaId, Context $context) use (&$loadedInScope): string {
                $loadedInScope = $context->getScope();

                return self::CAPTIONS;
            }
        );

        $response = (new VideoCaptionController($videoCaptionService, $mediaService))
            ->captionFile(self::VIDEO_ID, self::CAPTION_FILE_ID, new Request(), $context);

        static::assertSame(self::CAPTIONS, $response->getContent());
        static::assertSame('text/vtt; charset=utf-8', $response->headers->get('Content-Type'));
        static::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        static::assertNotNull($response->getEtag());
        static::assertSame(Context::SYSTEM_SCOPE, $loadedInScope);
        static::assertSame(Context::USER_SCOPE, $context->getScope());
    }

    public function testDoesNotReadTheFileAgainWhenTheBrowserHasTheCurrentVersion(): void
    {
        $videoCaptionService = static::createStub(VideoCaptionService::class);
        $videoCaptionService->method('getLinkedCaptionFile')->willReturn($this->captionFile());

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->expects($this->once())->method('loadFile')->willReturn(self::CAPTIONS);

        $controller = new VideoCaptionController($videoCaptionService, $mediaService);
        $context = Context::createDefaultContext();

        $etag = $controller->captionFile(self::VIDEO_ID, self::CAPTION_FILE_ID, new Request(), $context)->getEtag();
        static::assertNotNull($etag);

        $request = new Request();
        $request->headers->set('If-None-Match', $etag);

        $response = $controller->captionFile(self::VIDEO_ID, self::CAPTION_FILE_ID, $request, $context);

        static::assertSame(Response::HTTP_NOT_MODIFIED, $response->getStatusCode());
        static::assertSame('', $response->getContent());
    }

    public function testEtagChangesWhenTheFileIsReplaced(): void
    {
        $replaced = $this->captionFile();
        $replaced->setUploadedAt(new \DateTimeImmutable('2026-01-02 00:00:00'));

        $videoCaptionService = static::createStub(VideoCaptionService::class);
        $videoCaptionService->method('getLinkedCaptionFile')->willReturn($this->captionFile(), $replaced);

        $mediaService = static::createStub(MediaService::class);
        $mediaService->method('loadFile')->willReturn(self::CAPTIONS);

        $controller = new VideoCaptionController($videoCaptionService, $mediaService);
        $context = Context::createDefaultContext();

        $first = $controller->captionFile(self::VIDEO_ID, self::CAPTION_FILE_ID, new Request(), $context)->getEtag();
        $second = $controller->captionFile(self::VIDEO_ID, self::CAPTION_FILE_ID, new Request(), $context)->getEtag();

        static::assertNotSame($first, $second);
    }

    public function testDoesNotReadMediaThatIsNoLinkedCaptionFile(): void
    {
        $videoCaptionService = static::createStub(VideoCaptionService::class);
        $videoCaptionService->method('getLinkedCaptionFile')
            ->willThrowException(MediaException::mediaNotFound(self::CAPTION_FILE_ID));

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->expects($this->never())->method('loadFile');

        $this->expectExceptionObject(MediaException::mediaNotFound(self::CAPTION_FILE_ID));

        (new VideoCaptionController($videoCaptionService, $mediaService))
            ->captionFile(self::VIDEO_ID, self::CAPTION_FILE_ID, new Request(), Context::createDefaultContext());
    }

    private function captionFile(): MediaEntity
    {
        $file = new MediaEntity();
        $file->setId(self::CAPTION_FILE_ID);
        $file->setPath('media/captions.vtt');
        $file->setFileSize(1024);
        $file->setUploadedAt(new \DateTimeImmutable('2026-01-01 00:00:00'));

        return $file;
    }
}
