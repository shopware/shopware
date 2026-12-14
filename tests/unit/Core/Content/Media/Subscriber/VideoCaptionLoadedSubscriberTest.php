<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaEvents;
use Shopware\Core\Content\Media\Subscriber\VideoCaptionLoadedSubscriber;
use Shopware\Core\Content\Media\VideoCaption\VideoCaption;
use Shopware\Core\Content\Media\VideoCaption\VideoCaptionCollection;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityLoadedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\PartialEntityLoadedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(VideoCaptionLoadedSubscriber::class)]
class VideoCaptionLoadedSubscriberTest extends TestCase
{
    public function testSubscribesToFullyAndPartiallyLoadedMedia(): void
    {
        static::assertSame(
            [
                MediaEvents::MEDIA_LOADED_EVENT => 'addVideoCaptionsExtension',
                'media.partial_loaded' => 'addVideoCaptionsExtension',
            ],
            VideoCaptionLoadedSubscriber::getSubscribedEvents()
        );
    }

    public function testAddsCaptionsToPartiallyLoadedVideos(): void
    {
        $video = new PartialEntity();
        $video->assign([
            'id' => 'video',
            'metaData' => ['video' => ['captions' => [['mediaId' => 'en-file', 'language' => 'en', 'default' => true]]]],
        ]);
        $withoutMetaData = new PartialEntity();
        $withoutMetaData->assign(['id' => 'other-video']);
        $englishFile = $this->media('en-file');

        $repository = new StaticEntityRepository([new MediaCollection([$englishFile])]);

        (new VideoCaptionLoadedSubscriber($repository))->addVideoCaptionsExtension(
            new PartialEntityLoadedEvent(new MediaDefinition(), [$video, $withoutMetaData], Context::createDefaultContext())
        );

        $captions = $video->getExtension(VideoCaptionLoadedSubscriber::EXTENSION_NAME);
        static::assertInstanceOf(VideoCaptionCollection::class, $captions);
        static::assertSame($englishFile, $captions->first()?->media);
        static::assertFalse($withoutMetaData->hasExtension(VideoCaptionLoadedSubscriber::EXTENSION_NAME));
    }

    public function testAddsCaptionsWithTheirFilesToTheVideo(): void
    {
        $video = $this->media('video', [
            'video' => [
                'captions' => [
                    ['mediaId' => 'en-file', 'language' => 'en', 'label' => null, 'default' => true],
                    ['mediaId' => 'de-file', 'language' => 'de', 'label' => 'Deutsch', 'default' => false],
                ],
            ],
        ]);
        $image = $this->media('image', ['width' => 100]);
        $englishFile = $this->media('en-file');
        $germanFile = $this->media('de-file');

        $repository = new StaticEntityRepository([new MediaCollection([$germanFile, $englishFile])]);

        (new VideoCaptionLoadedSubscriber($repository))->addVideoCaptionsExtension(
            new EntityLoadedEvent(new MediaDefinition(), [$video, $image], Context::createDefaultContext())
        );

        $captions = $video->getExtension(VideoCaptionLoadedSubscriber::EXTENSION_NAME);
        static::assertInstanceOf(VideoCaptionCollection::class, $captions);
        static::assertSame(['en-file', 'de-file'], $captions->getMediaIds());

        $english = $captions->first();
        static::assertInstanceOf(VideoCaption::class, $english);
        static::assertSame($englishFile, $english->media);
        static::assertTrue($english->default);

        $german = $captions->last();
        static::assertInstanceOf(VideoCaption::class, $german);
        static::assertSame($germanFile, $german->media);
        static::assertSame('Deutsch', $german->label);

        static::assertFalse($image->hasExtension(VideoCaptionLoadedSubscriber::EXTENSION_NAME));
        static::assertSame(['en-file', 'de-file'], $repository->searchedCriteria[0]->getIds());
    }

    public function testLeavesOutCaptionsWhoseFileIsGone(): void
    {
        $video = $this->media('video', [
            'video' => [
                'captions' => [
                    ['mediaId' => 'en-file', 'language' => 'en', 'default' => true],
                    ['mediaId' => 'gone-file', 'language' => 'de'],
                ],
            ],
        ]);

        $repository = new StaticEntityRepository([new MediaCollection([$this->media('en-file')]), []]);

        (new VideoCaptionLoadedSubscriber($repository))->addVideoCaptionsExtension(
            new EntityLoadedEvent(new MediaDefinition(), [$video], Context::createDefaultContext())
        );

        $captions = $video->getExtension(VideoCaptionLoadedSubscriber::EXTENSION_NAME);
        static::assertInstanceOf(VideoCaptionCollection::class, $captions);
        static::assertSame(['en-file'], $captions->getMediaIds());
        static::assertSame(['gone-file'], $repository->searchedCriteria[1]->getIds());
    }

    public function testKeepsCaptionsOfPrivateFilesWithoutTheirMedia(): void
    {
        $video = $this->media('video', [
            'video' => [
                'captions' => [
                    ['mediaId' => 'en-file', 'language' => 'en', 'default' => true],
                    ['mediaId' => 'private-file', 'language' => 'de'],
                ],
            ],
        ]);
        $englishFile = $this->media('en-file');

        $scopes = [];
        $repository = StaticEntityRepository::of(MediaCollection::class, [
            new MediaCollection([$englishFile]),
            static function (Criteria $criteria, Context $context) use (&$scopes): array {
                $scopes[] = $context->getScope();

                return ['private-file'];
            },
        ]);

        (new VideoCaptionLoadedSubscriber($repository))->addVideoCaptionsExtension(
            new EntityLoadedEvent(
                new MediaDefinition(),
                [$video],
                Context::createDefaultContext(new SalesChannelApiSource('sales-channel')),
            )
        );

        $captions = $video->getExtension(VideoCaptionLoadedSubscriber::EXTENSION_NAME);
        static::assertInstanceOf(VideoCaptionCollection::class, $captions);
        static::assertSame(['en-file', 'private-file'], $captions->getMediaIds());
        static::assertSame($englishFile, $captions->first()?->media);
        static::assertNull($captions->last()?->media);
        static::assertSame([Context::SYSTEM_SCOPE], $scopes);
    }

    public function testDoesNotRecurseWhenStoredCaptionsLinkAVideoToItself(): void
    {
        $video = $this->media('video', [
            'video' => ['captions' => [['mediaId' => 'video', 'language' => 'en', 'default' => true]]],
        ]);

        $holder = new \stdClass();
        $nestedCalls = 0;

        // Like the real repository, the stub dispatches the loaded event for what it found
        $repository = StaticEntityRepository::of(MediaCollection::class, [
            static function () use ($holder, &$nestedCalls, $video): MediaCollection {
                ++$nestedCalls;
                $subscriber = $holder->subscriber;
                static::assertInstanceOf(VideoCaptionLoadedSubscriber::class, $subscriber);
                $subscriber->addVideoCaptionsExtension(
                    new EntityLoadedEvent(new MediaDefinition(), [$video], Context::createDefaultContext())
                );

                return new MediaCollection([$video]);
            },
        ]);

        $holder->subscriber = new VideoCaptionLoadedSubscriber($repository);
        $holder->subscriber->addVideoCaptionsExtension(
            new EntityLoadedEvent(new MediaDefinition(), [$video], Context::createDefaultContext())
        );

        static::assertSame(1, $nestedCalls);
        static::assertCount(1, $repository->searchedCriteria);
        static::assertTrue($video->hasExtension(VideoCaptionLoadedSubscriber::EXTENSION_NAME));
    }

    public function testResolvesCaptionsAgainAfterAFailedSearch(): void
    {
        $video = $this->media('video', [
            'video' => ['captions' => [['mediaId' => 'en-file', 'language' => 'en', 'default' => true]]],
        ]);

        $repository = StaticEntityRepository::of(MediaCollection::class, [
            static fn (): never => throw new \RuntimeException('database is gone'),
            new MediaCollection([$this->media('en-file')]),
        ]);

        $subscriber = new VideoCaptionLoadedSubscriber($repository);
        $event = new EntityLoadedEvent(new MediaDefinition(), [$video], Context::createDefaultContext());

        try {
            $subscriber->addVideoCaptionsExtension($event);
            static::fail('Expected the search to fail');
        } catch (\RuntimeException) {
        }

        $subscriber->addVideoCaptionsExtension($event);

        static::assertTrue($video->hasExtension(VideoCaptionLoadedSubscriber::EXTENSION_NAME));
    }

    public function testDoesNotSearchWithoutCaptions(): void
    {
        $video = $this->media('video', ['video' => ['coverMediaId' => 'cover']]);

        $repository = StaticEntityRepository::of(MediaCollection::class, []);

        (new VideoCaptionLoadedSubscriber($repository))->addVideoCaptionsExtension(
            new EntityLoadedEvent(new MediaDefinition(), [$video], Context::createDefaultContext())
        );

        static::assertSame([], $repository->searchedCriteria);
        static::assertFalse($video->hasExtension(VideoCaptionLoadedSubscriber::EXTENSION_NAME));
    }

    /**
     * @param array<string, mixed>|null $metaData
     */
    private function media(string $id, ?array $metaData = null): MediaEntity
    {
        $media = new MediaEntity();
        $media->setId($id);

        if ($metaData !== null) {
            $media->setMetaData($metaData);
        }

        return $media;
    }
}
