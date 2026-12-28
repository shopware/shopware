<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Content\Media\MediaType\VideoType;
use Shopware\Core\Content\Media\Service\VideoCaptionService;
use Shopware\Core\Content\Media\VideoCaption\VideoCaption;
use Shopware\Core\Content\Media\VideoCaption\VideoCaptionCollection;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(VideoCaptionService::class)]
class VideoCaptionServiceTest extends TestCase
{
    private const VIDEO_ID = '0190a0000000700000000000000000a1';
    private const OTHER_VIDEO_ID = '0190a0000000700000000000000000a2';
    private const ENGLISH_FILE_ID = '0190a0000000700000000000000000b1';
    private const GERMAN_FILE_ID = '0190a0000000700000000000000000b2';

    private Context $context;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();
    }

    public function testAssignsCaptionsAndKeepsOtherMetaData(): void
    {
        $repository = new StaticEntityRepository([
            new MediaCollection([$this->video(self::VIDEO_ID, ['video' => ['coverMediaId' => 'cover']])]),
            new MediaCollection([$this->captionFile(self::ENGLISH_FILE_ID), $this->captionFile(self::GERMAN_FILE_ID)]),
            new MediaCollection(),
        ]);

        (new VideoCaptionService($repository))->assignCaptionsToVideo(
            self::VIDEO_ID,
            new VideoCaptionCollection([
                new VideoCaption(mediaId: self::ENGLISH_FILE_ID, language: 'en'),
                new VideoCaption(mediaId: self::GERMAN_FILE_ID, language: 'de', label: 'Deutsch', default: true),
            ]),
            $this->context,
        );

        static::assertSame([[[
            'id' => self::VIDEO_ID,
            'metaData' => [
                'video' => [
                    'coverMediaId' => 'cover',
                    'captions' => [
                        ['mediaId' => self::ENGLISH_FILE_ID, 'language' => 'en', 'label' => null, 'default' => false],
                        ['mediaId' => self::GERMAN_FILE_ID, 'language' => 'de', 'label' => 'Deutsch', 'default' => true],
                    ],
                ],
            ],
        ]]], $repository->updates);
    }

    public function testNoCaptionBecomesDefaultWhenNoneIsMarked(): void
    {
        $repository = new StaticEntityRepository([
            new MediaCollection([$this->video(self::VIDEO_ID)]),
            new MediaCollection([$this->captionFile(self::ENGLISH_FILE_ID), $this->captionFile(self::GERMAN_FILE_ID)]),
            new MediaCollection(),
        ]);

        (new VideoCaptionService($repository))->assignCaptionsToVideo(
            self::VIDEO_ID,
            new VideoCaptionCollection([
                new VideoCaption(mediaId: self::ENGLISH_FILE_ID, language: 'en'),
                new VideoCaption(mediaId: self::GERMAN_FILE_ID, language: 'de'),
            ]),
            $this->context,
        );

        $captions = $repository->updates[0][0]['metaData']['video']['captions'];

        static::assertFalse($captions[0]['default']);
        static::assertFalse($captions[1]['default']);
    }

    public function testEmptyCollectionRemovesAllCaptions(): void
    {
        $repository = new StaticEntityRepository([
            new MediaCollection([$this->video(self::VIDEO_ID, [
                'video' => ['captions' => [['mediaId' => self::ENGLISH_FILE_ID, 'language' => 'en', 'default' => true]]],
            ])]),
        ]);

        (new VideoCaptionService($repository))->assignCaptionsToVideo(self::VIDEO_ID, new VideoCaptionCollection(), $this->context);

        static::assertSame([[['id' => self::VIDEO_ID, 'metaData' => null]]], $repository->updates);
    }

    public function testThrowsWhenVideoDoesNotExist(): void
    {
        $repository = new StaticEntityRepository([new MediaCollection()]);

        $this->expectExceptionObject(MediaException::mediaNotFound(self::VIDEO_ID));

        (new VideoCaptionService($repository))->assignCaptionsToVideo(self::VIDEO_ID, new VideoCaptionCollection(), $this->context);
    }

    public function testThrowsWhenMediaIsNotAVideo(): void
    {
        $repository = new StaticEntityRepository([new MediaCollection([$this->captionFile(self::VIDEO_ID)])]);

        $this->expectExceptionObject(MediaException::mediaFileTypeNotSupported(self::VIDEO_ID, 'video'));

        (new VideoCaptionService($repository))->assignCaptionsToVideo(self::VIDEO_ID, new VideoCaptionCollection(), $this->context);
    }

    public function testAcceptsVideoByMimeTypeWithoutMediaType(): void
    {
        $video = new MediaEntity();
        $video->setId(self::VIDEO_ID);
        $video->setMimeType('video/mp4');

        $repository = new StaticEntityRepository([new MediaCollection([$video])]);

        (new VideoCaptionService($repository))->assignCaptionsToVideo(self::VIDEO_ID, new VideoCaptionCollection(), $this->context);

        static::assertCount(1, $repository->updates);
    }

    public function testThrowsWhenALanguageIsGivenTwice(): void
    {
        $repository = new StaticEntityRepository([new MediaCollection([$this->video(self::VIDEO_ID)])]);

        $this->expectExceptionObject(MediaException::duplicateVideoCaptionLanguage('EN'));

        (new VideoCaptionService($repository))->assignCaptionsToVideo(
            self::VIDEO_ID,
            new VideoCaptionCollection([
                new VideoCaption(mediaId: self::ENGLISH_FILE_ID, language: 'en'),
                new VideoCaption(mediaId: self::GERMAN_FILE_ID, language: 'EN'),
            ]),
            $this->context,
        );
    }

    public function testThrowsWhenAFileIsGivenTwice(): void
    {
        $repository = new StaticEntityRepository([new MediaCollection([$this->video(self::VIDEO_ID)])]);

        $this->expectExceptionObject(MediaException::videoCaptionAlreadyLinked(self::ENGLISH_FILE_ID));

        (new VideoCaptionService($repository))->assignCaptionsToVideo(
            self::VIDEO_ID,
            new VideoCaptionCollection([
                new VideoCaption(mediaId: self::ENGLISH_FILE_ID, language: 'en'),
                new VideoCaption(mediaId: self::ENGLISH_FILE_ID, language: 'de'),
            ]),
            $this->context,
        );
    }

    public function testThrowsWhenCaptionFileDoesNotExist(): void
    {
        $repository = new StaticEntityRepository([
            new MediaCollection([$this->video(self::VIDEO_ID)]),
            new MediaCollection(),
        ]);

        $this->expectExceptionObject(MediaException::mediaNotFound(self::ENGLISH_FILE_ID));

        (new VideoCaptionService($repository))->assignCaptionsToVideo(
            self::VIDEO_ID,
            new VideoCaptionCollection([new VideoCaption(mediaId: self::ENGLISH_FILE_ID, language: 'en')]),
            $this->context,
        );
    }

    public function testThrowsWhenCaptionFileIsNotWebVtt(): void
    {
        $image = new MediaEntity();
        $image->setId(self::ENGLISH_FILE_ID);
        $image->setFileExtension('png');
        $image->setMimeType('image/png');

        $repository = new StaticEntityRepository([
            new MediaCollection([$this->video(self::VIDEO_ID)]),
            new MediaCollection([$image]),
        ]);

        $this->expectExceptionObject(MediaException::mediaFileTypeNotSupported(self::ENGLISH_FILE_ID, 'vtt'));

        (new VideoCaptionService($repository))->assignCaptionsToVideo(
            self::VIDEO_ID,
            new VideoCaptionCollection([new VideoCaption(mediaId: self::ENGLISH_FILE_ID, language: 'en')]),
            $this->context,
        );
    }

    public function testThrowsWhenCaptionFileIsTooLargeToBeRead(): void
    {
        $file = $this->captionFile(self::ENGLISH_FILE_ID);
        $file->setFileSize(5 * 1024 * 1024 + 1);

        $repository = new StaticEntityRepository([
            new MediaCollection([$this->video(self::VIDEO_ID)]),
            new MediaCollection([$file]),
        ]);

        $this->expectExceptionObject(MediaException::fileSizeLimitExceeded());

        (new VideoCaptionService($repository))->assignCaptionsToVideo(
            self::VIDEO_ID,
            new VideoCaptionCollection([new VideoCaption(mediaId: self::ENGLISH_FILE_ID, language: 'en')]),
            $this->context,
        );
    }

    public function testThrowsWhenCaptionEntityHasNoUploadedFile(): void
    {
        $file = new MediaEntity();
        $file->setId(self::ENGLISH_FILE_ID);
        $file->setMimeType('text/vtt');

        $repository = new StaticEntityRepository([
            new MediaCollection([$this->video(self::VIDEO_ID)]),
            new MediaCollection([$file]),
        ]);

        $this->expectExceptionObject(MediaException::missingFile(self::ENGLISH_FILE_ID));

        (new VideoCaptionService($repository))->assignCaptionsToVideo(
            self::VIDEO_ID,
            new VideoCaptionCollection([new VideoCaption(mediaId: self::ENGLISH_FILE_ID, language: 'en')]),
            $this->context,
        );
    }

    public function testThrowsWhenAVideoIsLinkedAsItsOwnCaption(): void
    {
        $video = $this->video(self::VIDEO_ID);
        $video->setFileExtension('vtt');

        $repository = new StaticEntityRepository([new MediaCollection([$video])]);

        try {
            (new VideoCaptionService($repository))->assignCaptionsToVideo(
                self::VIDEO_ID,
                new VideoCaptionCollection([new VideoCaption(mediaId: self::VIDEO_ID, language: 'en')]),
                $this->context,
            );
            static::fail('Expected the self reference to be rejected');
        } catch (MediaException $exception) {
            static::assertEquals(MediaException::mediaFileTypeNotSupported(self::VIDEO_ID, 'vtt'), $exception);
        }

        static::assertSame([], $repository->updates);
    }

    public function testThrowsWhenAnotherVideoPosesAsCaptionFile(): void
    {
        $otherVideo = $this->video(self::OTHER_VIDEO_ID);
        $otherVideo->setFileExtension('vtt');

        $repository = new StaticEntityRepository([
            new MediaCollection([$this->video(self::VIDEO_ID)]),
            new MediaCollection([$otherVideo]),
        ]);

        $this->expectExceptionObject(MediaException::mediaFileTypeNotSupported(self::OTHER_VIDEO_ID, 'vtt'));

        (new VideoCaptionService($repository))->assignCaptionsToVideo(
            self::VIDEO_ID,
            new VideoCaptionCollection([new VideoCaption(mediaId: self::OTHER_VIDEO_ID, language: 'en')]),
            $this->context,
        );
    }

    public function testLooksForOtherVideosByMimeTypePrefix(): void
    {
        $repository = new StaticEntityRepository([
            new MediaCollection([$this->video(self::VIDEO_ID)]),
            new MediaCollection([$this->captionFile(self::ENGLISH_FILE_ID)]),
            new MediaCollection(),
        ]);

        (new VideoCaptionService($repository))->assignCaptionsToVideo(
            self::VIDEO_ID,
            new VideoCaptionCollection([new VideoCaption(mediaId: self::ENGLISH_FILE_ID, language: 'en')]),
            $this->context,
        );

        static::assertContainsEquals(
            new PrefixFilter('mimeType', 'video/'),
            $repository->searchedCriteria[2]->getFilters(),
            'Only a prefix match can use the mime type index, anything else scans the whole media table'
        );
    }

    public function testThrowsWhenCaptionFileBelongsToAnotherVideo(): void
    {
        $repository = new StaticEntityRepository([
            new MediaCollection([$this->video(self::VIDEO_ID)]),
            new MediaCollection([$this->captionFile(self::ENGLISH_FILE_ID)]),
            new MediaCollection([$this->video(self::OTHER_VIDEO_ID, [
                'video' => ['captions' => [['mediaId' => self::ENGLISH_FILE_ID, 'language' => 'en', 'default' => true]]],
            ])]),
        ]);

        $this->expectExceptionObject(MediaException::videoCaptionAlreadyLinked(self::ENGLISH_FILE_ID));

        (new VideoCaptionService($repository))->assignCaptionsToVideo(
            self::VIDEO_ID,
            new VideoCaptionCollection([new VideoCaption(mediaId: self::ENGLISH_FILE_ID, language: 'en')]),
            $this->context,
        );
    }

    public function testIgnoresOtherVideosThatOnlyMentionTheFileElsewhere(): void
    {
        $repository = new StaticEntityRepository([
            new MediaCollection([$this->video(self::VIDEO_ID)]),
            new MediaCollection([$this->captionFile(self::ENGLISH_FILE_ID)]),
            new MediaCollection([$this->video(self::OTHER_VIDEO_ID, ['video' => ['coverMediaId' => self::ENGLISH_FILE_ID]])]),
        ]);

        (new VideoCaptionService($repository))->assignCaptionsToVideo(
            self::VIDEO_ID,
            new VideoCaptionCollection([new VideoCaption(mediaId: self::ENGLISH_FILE_ID, language: 'en')]),
            $this->context,
        );

        static::assertCount(1, $repository->updates);
    }

    public function testVideoAndNewCaptionFilesAreResolvedInTheScopeOfTheCaller(): void
    {
        $scopes = [];
        $search = static function (MediaCollection $result) use (&$scopes): \Closure {
            return static function (Criteria $criteria, Context $context) use (&$scopes, $result): MediaCollection {
                $scopes[] = $context->getScope();

                return $result;
            };
        };

        $repository = StaticEntityRepository::of(MediaCollection::class, [
            $search(new MediaCollection([$this->video(self::VIDEO_ID)])),
            $search(new MediaCollection([$this->captionFile(self::ENGLISH_FILE_ID)])),
            $search(new MediaCollection()),
        ]);

        (new VideoCaptionService($repository))->assignCaptionsToVideo(
            self::VIDEO_ID,
            new VideoCaptionCollection([new VideoCaption(mediaId: self::ENGLISH_FILE_ID, language: 'en')]),
            Context::createDefaultContext(new AdminApiSource(null)),
        );

        static::assertSame([Context::USER_SCOPE, Context::USER_SCOPE, Context::SYSTEM_SCOPE], $scopes);
        static::assertCount(1, $repository->updates);
    }

    public function testThrowsWhenNewCaptionFileIsPrivate(): void
    {
        $privateFile = $this->captionFile(self::ENGLISH_FILE_ID);
        $privateFile->setPrivate(true);

        $repository = new StaticEntityRepository([
            new MediaCollection([$this->video(self::VIDEO_ID)]),
            new MediaCollection([$privateFile]),
        ]);

        try {
            (new VideoCaptionService($repository))->assignCaptionsToVideo(
                self::VIDEO_ID,
                new VideoCaptionCollection([new VideoCaption(mediaId: self::ENGLISH_FILE_ID, language: 'en')]),
                Context::createDefaultContext(new AdminApiSource(null)),
            );
            static::fail('Expected a private caption file to be rejected');
        } catch (MediaException $exception) {
            static::assertSame(MediaException::MEDIA_NOT_FOUND, $exception->getErrorCode());
        }

        static::assertSame([], $repository->updates);
    }

    public function testCaptionFileTheVideoAlreadyShowsStaysLinkedWhenItIsPrivate(): void
    {
        $linkedFile = $this->captionFile(self::ENGLISH_FILE_ID);
        $linkedFile->setPrivate(true);

        $scopes = [];
        $search = static function (MediaCollection $result) use (&$scopes): \Closure {
            return static function (Criteria $criteria, Context $context) use (&$scopes, $result): MediaCollection {
                $scopes[] = [$criteria->getIds(), $context->getScope()];

                return $result;
            };
        };

        $repository = StaticEntityRepository::of(MediaCollection::class, [
            new MediaCollection([$this->video(self::VIDEO_ID, [
                'video' => ['captions' => [['mediaId' => self::ENGLISH_FILE_ID, 'language' => 'en']]],
            ])]),
            $search(new MediaCollection([$this->captionFile(self::GERMAN_FILE_ID)])),
            $search(new MediaCollection([$linkedFile])),
            new MediaCollection(),
        ]);

        (new VideoCaptionService($repository))->assignCaptionsToVideo(
            self::VIDEO_ID,
            new VideoCaptionCollection([
                new VideoCaption(mediaId: self::ENGLISH_FILE_ID, language: 'en'),
                new VideoCaption(mediaId: self::GERMAN_FILE_ID, language: 'de'),
            ]),
            Context::createDefaultContext(new AdminApiSource(null)),
        );

        static::assertSame([
            [[self::GERMAN_FILE_ID], Context::USER_SCOPE],
            [[self::ENGLISH_FILE_ID], Context::SYSTEM_SCOPE],
        ], $scopes);
        static::assertCount(1, $repository->updates);
    }

    public function testReadableCaptionFilePasses(): void
    {
        $file = $this->captionFile(self::ENGLISH_FILE_ID);
        $file->setFileName('captions.en');
        $file->setFileSize(1024);

        $repository = new StaticEntityRepository([new MediaCollection([$file])]);

        (new VideoCaptionService($repository))->assertReadableCaptionFile(self::ENGLISH_FILE_ID, $this->context);

        static::assertSame([self::ENGLISH_FILE_ID], $repository->searchedCriteria[0]->getIds());
    }

    public function testUnknownMediaIsNotReadable(): void
    {
        $repository = new StaticEntityRepository([new MediaCollection()]);

        $this->expectExceptionObject(MediaException::mediaNotFound(self::ENGLISH_FILE_ID));

        (new VideoCaptionService($repository))->assertReadableCaptionFile(self::ENGLISH_FILE_ID, $this->context);
    }

    public function testVideoIsNotReadableAsCaptionFile(): void
    {
        $repository = new StaticEntityRepository([new MediaCollection([$this->video(self::VIDEO_ID)])]);

        $this->expectExceptionObject(MediaException::mediaFileTypeNotSupported(self::VIDEO_ID, 'vtt'));

        (new VideoCaptionService($repository))->assertReadableCaptionFile(self::VIDEO_ID, $this->context);
    }

    public function testCaptionEntityWithoutUploadedFileIsNotReadable(): void
    {
        $file = new MediaEntity();
        $file->setId(self::ENGLISH_FILE_ID);
        $file->setMimeType('text/vtt');

        $repository = new StaticEntityRepository([new MediaCollection([$file])]);

        $this->expectExceptionObject(MediaException::missingFile(self::ENGLISH_FILE_ID));

        (new VideoCaptionService($repository))->assertReadableCaptionFile(self::ENGLISH_FILE_ID, $this->context);
    }

    public function testOversizedCaptionFileIsNotReadable(): void
    {
        $file = $this->captionFile(self::ENGLISH_FILE_ID);
        $file->setFileSize(5 * 1024 * 1024 + 1);

        $repository = new StaticEntityRepository([new MediaCollection([$file])]);

        $this->expectExceptionObject(MediaException::fileSizeLimitExceeded());

        (new VideoCaptionService($repository))->assertReadableCaptionFile(self::ENGLISH_FILE_ID, $this->context);
    }

    public function testReturnsTheCaptionFileOfAVideoAlsoWhenItIsPrivate(): void
    {
        $file = $this->captionFile(self::ENGLISH_FILE_ID);
        $file->setPrivate(true);

        $video = $this->video(self::VIDEO_ID, [
            'video' => ['captions' => [['mediaId' => self::ENGLISH_FILE_ID, 'language' => 'en']]],
        ]);

        $scopes = [];
        $repository = StaticEntityRepository::of(MediaCollection::class, [
            static function (Criteria $criteria, Context $context) use (&$scopes, $video, $file): MediaCollection {
                $scopes[] = $context->getScope();

                return new MediaCollection([$video, $file]);
            },
        ]);

        $context = Context::createDefaultContext(new SalesChannelApiSource('sales-channel'));

        $linked = (new VideoCaptionService($repository))->getLinkedCaptionFile(self::VIDEO_ID, self::ENGLISH_FILE_ID, $context);

        static::assertSame($file, $linked);
        static::assertSame([self::VIDEO_ID, self::ENGLISH_FILE_ID], $repository->searchedCriteria[0]->getIds());
        static::assertSame([Context::SYSTEM_SCOPE], $scopes);
        static::assertSame(Context::USER_SCOPE, $context->getScope());
    }

    public function testCaptionFileThatTheVideoDoesNotShowIsNotLinked(): void
    {
        $repository = new StaticEntityRepository([new MediaCollection([
            $this->video(self::VIDEO_ID, ['video' => ['coverMediaId' => self::ENGLISH_FILE_ID]]),
            $this->captionFile(self::ENGLISH_FILE_ID),
        ])]);

        $this->expectExceptionObject(MediaException::mediaNotFound(self::ENGLISH_FILE_ID));

        (new VideoCaptionService($repository))->getLinkedCaptionFile(self::VIDEO_ID, self::ENGLISH_FILE_ID, $this->context);
    }

    public function testCaptionFileOfAnUnknownVideoIsNotLinked(): void
    {
        $repository = new StaticEntityRepository([new MediaCollection([$this->captionFile(self::ENGLISH_FILE_ID)])]);

        $this->expectExceptionObject(MediaException::mediaNotFound(self::ENGLISH_FILE_ID));

        (new VideoCaptionService($repository))->getLinkedCaptionFile(self::VIDEO_ID, self::ENGLISH_FILE_ID, $this->context);
    }

    public function testCaptionFileIsNotLinkedToMediaThatIsNoVideo(): void
    {
        $noVideo = $this->captionFile(self::VIDEO_ID);
        $noVideo->setMetaData(['video' => ['captions' => [['mediaId' => self::ENGLISH_FILE_ID, 'language' => 'en']]]]);

        $repository = new StaticEntityRepository([new MediaCollection([$noVideo, $this->captionFile(self::ENGLISH_FILE_ID)])]);

        $this->expectExceptionObject(MediaException::mediaNotFound(self::ENGLISH_FILE_ID));

        (new VideoCaptionService($repository))->getLinkedCaptionFile(self::VIDEO_ID, self::ENGLISH_FILE_ID, $this->context);
    }

    public function testLinkedMediaThatIsNoCaptionFileIsRejected(): void
    {
        $image = new MediaEntity();
        $image->setId(self::ENGLISH_FILE_ID);
        $image->setFileExtension('png');
        $image->setMimeType('image/png');

        $repository = new StaticEntityRepository([new MediaCollection([
            $this->video(self::VIDEO_ID, [
                'video' => ['captions' => [['mediaId' => self::ENGLISH_FILE_ID, 'language' => 'en']]],
            ]),
            $image,
        ])]);

        $this->expectExceptionObject(MediaException::mediaFileTypeNotSupported(self::ENGLISH_FILE_ID, 'vtt'));

        (new VideoCaptionService($repository))->getLinkedCaptionFile(self::VIDEO_ID, self::ENGLISH_FILE_ID, $this->context);
    }

    /**
     * @param array<string, mixed>|null $metaData
     */
    private function video(string $id, ?array $metaData = null): MediaEntity
    {
        $video = new MediaEntity();
        $video->setId($id);
        $video->setFileExtension('mp4');
        $video->setMimeType('video/mp4');
        $video->setMediaType(new VideoType());

        if ($metaData !== null) {
            $video->setMetaData($metaData);
        }

        return $video;
    }

    private function captionFile(string $id): MediaEntity
    {
        $file = new MediaEntity();
        $file->setId($id);
        $file->setFileName('captions-' . $id);
        $file->setFileExtension('vtt');
        $file->setMimeType('text/vtt');

        return $file;
    }
}
