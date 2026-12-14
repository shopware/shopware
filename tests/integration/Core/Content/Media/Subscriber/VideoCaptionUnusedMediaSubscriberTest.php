<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Media\Subscriber;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Event\UnusedMediaSearchEvent;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaType\BinaryType;
use Shopware\Core\Content\Media\MediaType\VideoType;
use Shopware\Core\Content\Media\Subscriber\VideoCaptionUnusedMediaSubscriber;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('discovery')]
class VideoCaptionUnusedMediaSubscriberTest extends TestCase
{
    use IntegrationTestBehaviour;

    /**
     * @var EntityRepository<MediaCollection>
     */
    private EntityRepository $mediaRepository;

    private Context $context;

    protected function setUp(): void
    {
        $connection = static::getContainer()->get(Connection::class);

        try {
            $connection->fetchOne('SELECT JSON_OVERLAPS(JSON_ARRAY(1), JSON_ARRAY(1));');
        } catch (\Exception) {
            static::markTestSkipped('JSON_OVERLAPS() function not supported on this database');
        }

        $this->context = Context::createDefaultContext();
        $this->mediaRepository = static::getContainer()->get('media.repository');
    }

    public function testCaptionFilesLinkedToAVideoAreNotUnused(): void
    {
        $english = $this->createMedia('text/vtt', 'vtt');
        $german = $this->createMedia('text/vtt', 'vtt');
        $unlinked = $this->createMedia('text/vtt', 'vtt');
        $cover = $this->createMedia('image/png', 'png');

        $this->createMedia('video/mp4', 'mp4', [
            'video' => [
                'coverMediaId' => $cover,
                'captions' => [
                    ['mediaId' => $english, 'language' => 'en', 'label' => null, 'default' => true],
                    ['mediaId' => $german, 'language' => 'de', 'label' => null, 'default' => false],
                ],
            ],
        ]);

        $event = new UnusedMediaSearchEvent([$english, $unlinked, $cover], $this->context);

        (new VideoCaptionUnusedMediaSubscriber(static::getContainer()->get(Connection::class)))->removeLinkedCaptionFiles($event);

        static::assertSame([$unlinked, $cover], $event->getUnusedIds());
    }

    public function testIdsStayUnusedWhenNoVideoHasCaptions(): void
    {
        $file = $this->createMedia('text/vtt', 'vtt');
        $this->createMedia('video/mp4', 'mp4');

        $event = new UnusedMediaSearchEvent([$file], $this->context);

        (new VideoCaptionUnusedMediaSubscriber(static::getContainer()->get(Connection::class)))->removeLinkedCaptionFiles($event);

        static::assertSame([$file], $event->getUnusedIds());
    }

    /**
     * @param array<string, mixed>|null $metaData
     */
    private function createMedia(string $mimeType, string $fileExtension, ?array $metaData = null): string
    {
        $id = Uuid::randomHex();

        $this->mediaRepository->create([[
            'id' => $id,
            'mimeType' => $mimeType,
            'fileExtension' => $fileExtension,
            'fileName' => 'media-' . $id,
            'fileSize' => 1024,
            'mediaType' => $fileExtension === 'mp4' ? new VideoType() : new BinaryType(),
            'metaData' => $metaData,
        ]], $this->context);

        return $id;
    }
}
