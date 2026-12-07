<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\VideoCaption;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\VideoCaption\VideoCaption;
use Shopware\Core\Content\Media\VideoCaption\VideoCaptionCollection;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(VideoCaptionCollection::class)]
class VideoCaptionCollectionTest extends TestCase
{
    public function testFromMetaDataReadsCaptionsOfAVideo(): void
    {
        $captions = VideoCaptionCollection::fromMetaData([
            'video' => [
                'captions' => [
                    ['mediaId' => 'en-file', 'language' => 'en', 'label' => null, 'default' => true],
                    ['mediaId' => 'de-file', 'language' => 'de', 'label' => 'Deutsch', 'default' => false],
                ],
            ],
        ]);

        static::assertCount(2, $captions);
        static::assertSame(['en-file', 'de-file'], $captions->getMediaIds());

        $german = $captions->last();
        static::assertInstanceOf(VideoCaption::class, $german);
        static::assertSame('de', $german->language);
        static::assertSame('Deutsch', $german->label);
        static::assertFalse($german->default);
    }

    public function testFromMetaDataSkipsMalformedEntries(): void
    {
        $captions = VideoCaptionCollection::fromMetaData([
            'video' => [
                'captions' => [
                    'not-an-array',
                    ['language' => 'en'],
                    ['mediaId' => 'fr-file'],
                    ['mediaId' => 'de-file', 'language' => 'de', 'label' => '', 'default' => 'yes'],
                ],
            ],
        ]);

        static::assertSame(['de-file'], $captions->getMediaIds());

        $german = $captions->first();
        static::assertInstanceOf(VideoCaption::class, $german);
        static::assertNull($german->label);
        static::assertFalse($german->default);
    }

    public function testFromMetaDataWithoutCaptionsIsEmpty(): void
    {
        static::assertCount(0, VideoCaptionCollection::fromMetaData(null));
        static::assertCount(0, VideoCaptionCollection::fromMetaData(['video' => 'broken']));
        static::assertCount(0, VideoCaptionCollection::fromMetaData(['video' => ['captions' => 'broken']]));
    }

    public function testApplyToMetaDataKeepsOtherVideoData(): void
    {
        $captions = new VideoCaptionCollection([
            new VideoCaption(mediaId: 'en-file', language: 'en', default: true),
        ]);

        $metaData = $captions->applyToMetaData(['width' => 1920, 'video' => ['coverMediaId' => 'cover']]);

        static::assertSame([
            'width' => 1920,
            'video' => [
                'coverMediaId' => 'cover',
                'captions' => [
                    ['mediaId' => 'en-file', 'language' => 'en', 'label' => null, 'default' => true],
                ],
            ],
        ], $metaData);
    }

    public function testApplyToMetaDataRemovesTheKeyWithoutCaptions(): void
    {
        $captions = new VideoCaptionCollection();

        static::assertSame(
            ['video' => ['coverMediaId' => 'cover']],
            $captions->applyToMetaData(['video' => ['coverMediaId' => 'cover', 'captions' => [['mediaId' => 'en-file', 'language' => 'en']]]])
        );
        static::assertNull($captions->applyToMetaData(['video' => ['captions' => []]]));
        static::assertNull($captions->applyToMetaData(null));
    }

    public function testEnsureSingleDefaultKeepsTheFirstMarkedCaption(): void
    {
        $captions = new VideoCaptionCollection([
            new VideoCaption(mediaId: 'en-file', language: 'en'),
            new VideoCaption(mediaId: 'de-file', language: 'de', default: true),
            new VideoCaption(mediaId: 'fr-file', language: 'fr', default: true),
        ]);

        $captions->ensureSingleDefault();

        static::assertSame([false, true, false], $captions->map(static fn (VideoCaption $caption): bool => $caption->default));
    }

    public function testEnsureSingleDefaultLeavesCaptionsWithoutDefaultAsTheyAre(): void
    {
        $captions = new VideoCaptionCollection([
            new VideoCaption(mediaId: 'en-file', language: 'en'),
            new VideoCaption(mediaId: 'de-file', language: 'de'),
        ]);

        $captions->ensureSingleDefault();

        static::assertSame([false, false], $captions->map(static fn (VideoCaption $caption): bool => $caption->default));
    }

    public function testWithoutMediaRemovesTheGivenFiles(): void
    {
        $captions = new VideoCaptionCollection([
            new VideoCaption(mediaId: 'en-file', language: 'en'),
            new VideoCaption(mediaId: 'de-file', language: 'de'),
        ]);

        static::assertSame(['de-file'], $captions->withoutMedia(['en-file', 'unknown'])->getMediaIds());
    }

    public function testApiAlias(): void
    {
        static::assertSame('media_video_caption_collection', (new VideoCaptionCollection())->getApiAlias());
    }
}
