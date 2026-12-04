<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\Subscriber\VideoCaptionCleanupSubscriber;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeleteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(VideoCaptionCleanupSubscriber::class)]
class VideoCaptionCleanupSubscriberTest extends TestCase
{
    private const VIDEO_ID = '0190a0000000700000000000000000a1';
    private const ENGLISH_FILE_ID = '0190a0000000700000000000000000b1';
    private const GERMAN_FILE_ID = '0190a0000000700000000000000000b2';

    public function testSubscribesToEntityDelete(): void
    {
        static::assertSame(
            [EntityDeleteEvent::class => 'removeDanglingCaptionReferences'],
            VideoCaptionCleanupSubscriber::getSubscribedEvents()
        );
    }

    public function testRemovesDeletedCaptionFileWithoutPassingTheDefaultOn(): void
    {
        $repository = new StaticEntityRepository([
            new MediaCollection([$this->video([
                'video' => [
                    'coverMediaId' => 'cover',
                    'captions' => [
                        ['mediaId' => self::ENGLISH_FILE_ID, 'language' => 'en', 'label' => null, 'default' => true],
                        ['mediaId' => self::GERMAN_FILE_ID, 'language' => 'de', 'label' => 'Deutsch', 'default' => false],
                    ],
                ],
            ])]),
        ]);

        (new VideoCaptionCleanupSubscriber($repository))->removeDanglingCaptionReferences(
            $this->deleteEvent(self::ENGLISH_FILE_ID)
        );

        static::assertSame([[[
            'id' => self::VIDEO_ID,
            'metaData' => [
                'video' => [
                    'coverMediaId' => 'cover',
                    'captions' => [
                        ['mediaId' => self::GERMAN_FILE_ID, 'language' => 'de', 'label' => 'Deutsch', 'default' => false],
                    ],
                ],
            ],
        ]]], $repository->updates);
    }

    public function testRemovesTheCaptionsKeyWithTheLastCaptionFile(): void
    {
        $repository = new StaticEntityRepository([
            new MediaCollection([$this->video([
                'video' => ['captions' => [['mediaId' => self::ENGLISH_FILE_ID, 'language' => 'en', 'default' => true]]],
            ])]),
        ]);

        (new VideoCaptionCleanupSubscriber($repository))->removeDanglingCaptionReferences(
            $this->deleteEvent(self::ENGLISH_FILE_ID)
        );

        static::assertSame([[['id' => self::VIDEO_ID, 'metaData' => null]]], $repository->updates);
    }

    public function testKeepsVideosThatMentionTheFileOutsideOfTheirCaptions(): void
    {
        $repository = new StaticEntityRepository([
            new MediaCollection([$this->video(['video' => ['coverMediaId' => self::ENGLISH_FILE_ID]])]),
        ]);

        (new VideoCaptionCleanupSubscriber($repository))->removeDanglingCaptionReferences(
            $this->deleteEvent(self::ENGLISH_FILE_ID)
        );

        static::assertSame([], $repository->updates);
    }

    public function testDoesNotSearchWhenNoMediaIsDeleted(): void
    {
        $repository = StaticEntityRepository::of(MediaCollection::class, []);

        (new VideoCaptionCleanupSubscriber($repository))->removeDanglingCaptionReferences(
            EntityDeleteEvent::create(WriteContext::createFromContext(Context::createDefaultContext()), [])
        );

        static::assertSame([], $repository->searchedCriteria);
    }

    /**
     * @param array<string, mixed> $metaData
     */
    private function video(array $metaData): MediaEntity
    {
        $video = new MediaEntity();
        $video->setId(self::VIDEO_ID);
        $video->setMimeType('video/mp4');
        $video->setMetaData($metaData);

        return $video;
    }

    private function deleteEvent(string $mediaId): EntityDeleteEvent
    {
        new StaticDefinitionInstanceRegistry(
            [$definition = new MediaDefinition()],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );

        return EntityDeleteEvent::create(
            WriteContext::createFromContext(Context::createDefaultContext()),
            [
                new DeleteCommand(
                    $definition,
                    ['id' => Uuid::fromHexToBytes($mediaId)],
                    new EntityExistence(MediaDefinition::ENTITY_NAME, ['id' => $mediaId], true, false, false, []),
                ),
            ],
        );
    }
}
