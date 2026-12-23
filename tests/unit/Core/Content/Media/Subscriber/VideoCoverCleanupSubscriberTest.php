<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\Subscriber\VideoCoverCleanupSubscriber;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeleteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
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
#[CoversClass(VideoCoverCleanupSubscriber::class)]
class VideoCoverCleanupSubscriberTest extends TestCase
{
    private const VIDEO_ID = '0190a0000000700000000000000000a1';
    private const COVER_ID = '0190a0000000700000000000000000b1';

    public function testSubscribesToEntityDelete(): void
    {
        static::assertSame(
            [EntityDeleteEvent::class => 'removeDanglingCoverReferences'],
            VideoCoverCleanupSubscriber::getSubscribedEvents()
        );
    }

    public function testMatchesVideosByMimeTypePrefix(): void
    {
        $repository = new StaticEntityRepository([new MediaCollection()]);

        (new VideoCoverCleanupSubscriber($repository))->removeDanglingCoverReferences(
            $this->createDeleteEvent(self::COVER_ID)
        );

        $filter = $repository->searchedCriteria[0]->getFilters()[0];
        static::assertInstanceOf(MultiFilter::class, $filter);
        static::assertContainsEquals(
            new PrefixFilter('mimeType', 'video/'),
            $filter->getQueries(),
            'Only a prefix match can use the mime type index, anything else scans the whole media table'
        );
    }

    public function testRemovesOnlyTheDeletedCoverFromTheMetaData(): void
    {
        $repository = new StaticEntityRepository([
            new MediaCollection([$this->createVideo([
                'width' => 800,
                'video' => ['coverMediaId' => self::COVER_ID],
            ])]),
        ]);

        (new VideoCoverCleanupSubscriber($repository))->removeDanglingCoverReferences(
            $this->createDeleteEvent(self::COVER_ID)
        );

        static::assertSame([[['id' => self::VIDEO_ID, 'metaData' => ['width' => 800]]]], $repository->updates);
    }

    public function testKeepsVideosThatMentionTheFileOutsideOfTheirCover(): void
    {
        $repository = new StaticEntityRepository([
            new MediaCollection([$this->createVideo(['video' => ['captions' => [['mediaId' => self::COVER_ID]]]])]),
        ]);

        (new VideoCoverCleanupSubscriber($repository))->removeDanglingCoverReferences(
            $this->createDeleteEvent(self::COVER_ID)
        );

        static::assertSame([], $repository->updates);
    }

    public function testDoesNotSearchWhenNoMediaIsDeleted(): void
    {
        $repository = StaticEntityRepository::of(MediaCollection::class, []);

        (new VideoCoverCleanupSubscriber($repository))->removeDanglingCoverReferences(
            EntityDeleteEvent::create(WriteContext::createFromContext(Context::createDefaultContext()), [])
        );

        static::assertSame([], $repository->searchedCriteria);
    }

    /**
     * @param array<string, mixed> $metaData
     */
    private function createVideo(array $metaData): MediaEntity
    {
        $video = new MediaEntity();
        $video->setId(self::VIDEO_ID);
        $video->setMimeType('video/mp4');
        $video->setMetaData($metaData);

        return $video;
    }

    private function createDeleteEvent(string $mediaId): EntityDeleteEvent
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
