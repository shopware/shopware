<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Storefront\Controller;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Content\Media\MediaType\VideoType;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Storefront\Test\Controller\StorefrontControllerTestBehaviour;

/**
 * @internal
 */
#[Package('discovery')]
class VideoCaptionControllerTest extends TestCase
{
    use IntegrationTestBehaviour;
    use StorefrontControllerTestBehaviour;

    private const CAPTIONS = "WEBVTT\n\n00:00.000 --> 00:02.000\nPitch the tent.\n";

    private Context $context;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();
    }

    public function testServesAPrivateCaptionFileThatIsLinkedToAVideo(): void
    {
        $captionFileId = $this->createCaptionFile(private: true);
        $videoId = $this->createVideo([['mediaId' => $captionFileId, 'language' => 'en', 'label' => null, 'default' => false]]);

        $response = $this->request('GET', '/video-caption/' . $videoId . '/' . $captionFileId, []);

        static::assertSame(200, $response->getStatusCode());
        static::assertSame(self::CAPTIONS, $response->getContent());
        static::assertSame('text/vtt; charset=utf-8', $response->headers->get('Content-Type'));
    }

    public function testAnswersWithNotModifiedWhenTheBrowserHasTheCurrentVersion(): void
    {
        $captionFileId = $this->createCaptionFile(private: false);
        $videoId = $this->createVideo([['mediaId' => $captionFileId, 'language' => 'en', 'label' => null, 'default' => false]]);
        $url = '/video-caption/' . $videoId . '/' . $captionFileId;

        $etag = $this->request('GET', $url, [])->headers->get('ETag');
        static::assertNotNull($etag);

        $response = $this->request('GET', $url, [], [], ['HTTP_IF_NONE_MATCH' => $etag]);

        static::assertSame(304, $response->getStatusCode());
        static::assertSame('', $response->getContent());
    }

    public function testDoesNotServeACaptionFileThatNoVideoShows(): void
    {
        $captionFileId = $this->createCaptionFile(private: false);
        $videoId = $this->createVideo([]);

        $response = $this->request('GET', '/video-caption/' . $videoId . '/' . $captionFileId, []);

        static::assertSame(404, $response->getStatusCode());
        static::assertStringNotContainsString('Pitch the tent.', (string) $response->getContent());
    }

    private function createCaptionFile(bool $private): string
    {
        return static::getContainer()->get(MediaService::class)->saveFile(
            self::CAPTIONS,
            'vtt',
            'text/vtt',
            'captions-' . Uuid::randomHex(),
            $this->context,
            private: $private,
        );
    }

    /**
     * @param list<array{mediaId: string, language: string, label: string|null, default: bool}> $captions
     */
    private function createVideo(array $captions): string
    {
        /** @var EntityRepository<MediaCollection> $mediaRepository */
        $mediaRepository = static::getContainer()->get('media.repository');

        $id = Uuid::randomHex();

        $mediaRepository->create([[
            'id' => $id,
            'mimeType' => 'video/mp4',
            'fileExtension' => 'mp4',
            'fileName' => 'video-' . Uuid::randomHex(),
            'fileSize' => 1024,
            'mediaType' => new VideoType(),
            'metaData' => $captions === [] ? null : ['video' => ['captions' => $captions]],
        ]], $this->context);

        return $id;
    }
}
