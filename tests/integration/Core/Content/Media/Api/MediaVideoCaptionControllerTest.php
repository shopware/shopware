<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Media\Api;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Api\MediaVideoCaptionController;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Content\Media\MediaType\BinaryType;
use Shopware\Core\Content\Media\MediaType\VideoType;
use Shopware\Core\Content\Media\Subscriber\VideoCaptionLoadedSubscriber;
use Shopware\Core\Content\Media\VideoCaption\VideoCaption;
use Shopware\Core\Content\Media\VideoCaption\VideoCaptionCollection;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('discovery')]
class MediaVideoCaptionControllerTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    /**
     * @var EntityRepository<MediaCollection>
     */
    private EntityRepository $mediaRepository;

    private Context $context;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();
        $this->mediaRepository = static::getContainer()->get('media.repository');
    }

    public function testLinkedCaptionsAreLoadedWithTheVideo(): void
    {
        $video = $this->createMedia('video/mp4', 'mp4');
        $english = $this->createMedia('text/vtt', 'vtt');
        $german = $this->createMedia('text/vtt', 'vtt');

        $response = $this->getController()->assignVideoCaptions(
            $video,
            new Request([], ['captions' => [
                ['mediaId' => $english, 'language' => 'en'],
                ['mediaId' => $german, 'language' => 'de', 'label' => 'Deutsch', 'default' => true],
            ]]),
            $this->context,
        );

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());

        $captions = $this->getMedia($video)->getExtension(VideoCaptionLoadedSubscriber::EXTENSION_NAME);

        static::assertInstanceOf(VideoCaptionCollection::class, $captions);
        static::assertSame([$english, $german], $captions->getMediaIds());

        $germanCaption = $captions->last();
        static::assertInstanceOf(VideoCaption::class, $germanCaption);
        static::assertSame($german, $germanCaption->media?->getId());
        static::assertTrue($germanCaption->default);
        static::assertSame('Deutsch', $germanCaption->label);
    }

    public function testCaptionFileCannotBeLinkedToASecondVideo(): void
    {
        $firstVideo = $this->createMedia('video/mp4', 'mp4');
        $secondVideo = $this->createMedia('video/mp4', 'mp4');
        $file = $this->createMedia('text/vtt', 'vtt');

        $request = new Request([], ['captions' => [['mediaId' => $file, 'language' => 'en']]]);

        $this->getController()->assignVideoCaptions($firstVideo, $request, $this->context);

        $this->expectExceptionObject(MediaException::videoCaptionAlreadyLinked($file));

        $this->getController()->assignVideoCaptions($secondVideo, $request, $this->context);
    }

    public function testPrivateCaptionFileCannotBeLinked(): void
    {
        $video = $this->createMedia('video/mp4', 'mp4');
        $file = $this->createMedia('text/vtt', 'vtt', true);

        try {
            $this->getController()->assignVideoCaptions(
                $video,
                new Request([], ['captions' => [['mediaId' => $file, 'language' => 'en']]]),
                Context::createDefaultContext(new AdminApiSource(null)),
            );
            static::fail('Expected the private caption file to be rejected');
        } catch (MediaException $exception) {
            static::assertEquals(MediaException::mediaNotFound($file), $exception);
        }

        static::assertNull($this->getMedia($video)->getMetaData());
    }

    public function testPrivateProductDownloadCannotBeLinked(): void
    {
        $folderId = static::getContainer()->get(Connection::class)->fetchOne(
            <<<'SQL'
                SELECT LOWER(HEX(`media_folder`.`id`))
                FROM `media_folder`
                INNER JOIN `media_default_folder`
                    ON `media_default_folder`.`id` = `media_folder`.`default_folder_id`
                WHERE `media_default_folder`.`entity` = 'product_download'
            SQL,
        );
        static::assertIsString($folderId);

        $video = $this->createMedia('video/mp4', 'mp4');
        $file = $this->createMedia('text/vtt', 'vtt', true, $folderId);
        $context = Context::createDefaultContext(new AdminApiSource(null));

        static::assertNotNull($this->mediaRepository->search(new Criteria([$file]), $context)->getEntities()->get($file));

        try {
            $this->getController()->assignVideoCaptions(
                $video,
                new Request([], ['captions' => [['mediaId' => $file, 'language' => 'en']]]),
                $context,
            );
            static::fail('Expected the private product download to be rejected');
        } catch (MediaException $exception) {
            static::assertEquals(MediaException::mediaNotFound($file), $exception);
        }

        static::assertNull($this->getMedia($video)->getMetaData());
    }

    public function testPrivateCaptionFileOfTheVideoStaysLinked(): void
    {
        $video = $this->createMedia('video/mp4', 'mp4');
        $english = $this->createMedia('text/vtt', 'vtt', true);
        $german = $this->createMedia('text/vtt', 'vtt');

        $this->getController()->assignVideoCaptions(
            $video,
            new Request([], ['captions' => [['mediaId' => $english, 'language' => 'en']]]),
            $this->context,
        );

        $this->getController()->assignVideoCaptions(
            $video,
            new Request([], ['captions' => [
                ['mediaId' => $english, 'language' => 'en'],
                ['mediaId' => $german, 'language' => 'de'],
            ]]),
            Context::createDefaultContext(new AdminApiSource(null)),
        );

        $captions = $this->getMedia($video)->getExtension(VideoCaptionLoadedSubscriber::EXTENSION_NAME);

        static::assertInstanceOf(VideoCaptionCollection::class, $captions);
        static::assertSame([$english, $german], $captions->getMediaIds());
    }

    public function testDeletingACaptionFileUnlinksItFromItsVideo(): void
    {
        $video = $this->createMedia('video/mp4', 'mp4');
        $english = $this->createMedia('text/vtt', 'vtt');
        $german = $this->createMedia('text/vtt', 'vtt');

        $this->getController()->assignVideoCaptions(
            $video,
            new Request([], ['captions' => [
                ['mediaId' => $english, 'language' => 'en', 'default' => true],
                ['mediaId' => $german, 'language' => 'de'],
            ]]),
            $this->context,
        );

        $this->mediaRepository->delete([['id' => $english]], $this->context);

        // Not assertSame: MySQL returns the keys of a JSON object in its own order
        static::assertEquals([
            ['mediaId' => $german, 'language' => 'de', 'label' => null, 'default' => false],
        ], $this->getMedia($video)->getMetaData()['video']['captions'] ?? null);

        $this->mediaRepository->delete([['id' => $german]], $this->context);

        static::assertNull($this->getMedia($video)->getMetaData());
    }

    private function getController(): MediaVideoCaptionController
    {
        return static::getContainer()->get(MediaVideoCaptionController::class);
    }

    private function createMedia(string $mimeType, string $fileExtension, bool $private = false, ?string $folderId = null): string
    {
        $id = Uuid::randomHex();

        $this->mediaRepository->create([[
            'id' => $id,
            'private' => $private,
            'mediaFolderId' => $folderId,
            'mimeType' => $mimeType,
            'fileExtension' => $fileExtension,
            'fileName' => 'media-' . $id,
            'fileSize' => 1024,
            'mediaType' => $fileExtension === 'mp4' ? new VideoType() : new BinaryType(),
        ]], $this->context);

        return $id;
    }

    private function getMedia(string $id): MediaEntity
    {
        $media = $this->mediaRepository->search(new Criteria([$id]), $this->context)->getEntities()->get($id);

        static::assertInstanceOf(MediaEntity::class, $media);

        return $media;
    }
}
