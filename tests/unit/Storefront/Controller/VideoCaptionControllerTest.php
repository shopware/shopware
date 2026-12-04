<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Content\Media\Service\VideoCaptionService;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Controller\VideoCaptionController;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(VideoCaptionController::class)]
class VideoCaptionControllerTest extends TestCase
{
    private const CAPTION_FILE_ID = '0190a0000000700000000000000000b1';

    public function testServesTheTextOfALinkedCaptionFileAlsoWhenItIsPrivate(): void
    {
        $context = Context::createDefaultContext(new SalesChannelApiSource('sales-channel'));

        $videoCaptionService = $this->createMock(VideoCaptionService::class);
        $videoCaptionService->expects($this->once())
            ->method('assertLinkedCaptionFile')
            ->with(self::CAPTION_FILE_ID, $context);

        $loadedInScope = null;
        $mediaService = static::createStub(MediaService::class);
        $mediaService->method('loadFile')->willReturnCallback(
            static function (string $mediaId, Context $context) use (&$loadedInScope): string {
                $loadedInScope = $context->getScope();

                return "WEBVTT\n\n00:00.000 --> 00:02.000\nHello\n";
            }
        );

        $response = (new VideoCaptionController($videoCaptionService, $mediaService))->captionFile(self::CAPTION_FILE_ID, $context);

        static::assertSame("WEBVTT\n\n00:00.000 --> 00:02.000\nHello\n", $response->getContent());
        static::assertSame('text/vtt; charset=utf-8', $response->headers->get('Content-Type'));
        static::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        static::assertSame(Context::SYSTEM_SCOPE, $loadedInScope);
        static::assertSame(Context::USER_SCOPE, $context->getScope());
    }

    public function testDoesNotReadMediaThatIsNoLinkedCaptionFile(): void
    {
        $videoCaptionService = static::createStub(VideoCaptionService::class);
        $videoCaptionService->method('assertLinkedCaptionFile')
            ->willThrowException(MediaException::mediaNotFound(self::CAPTION_FILE_ID));

        $mediaService = $this->createMock(MediaService::class);
        $mediaService->expects($this->never())->method('loadFile');

        $this->expectExceptionObject(MediaException::mediaNotFound(self::CAPTION_FILE_ID));

        (new VideoCaptionController($videoCaptionService, $mediaService))->captionFile(self::CAPTION_FILE_ID, Context::createDefaultContext());
    }
}
