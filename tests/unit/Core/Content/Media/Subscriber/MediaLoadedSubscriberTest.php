<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailCollection;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailDefinition;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailEntity;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnailSize\MediaThumbnailSizeDefinition;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaType\ImageType;
use Shopware\Core\Content\Media\Subscriber\MediaLoadedSubscriber;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityHydrator;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityReader;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityLoadedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\PartialEntityLoadedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\PartialEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(MediaLoadedSubscriber::class)]
class MediaLoadedSubscriberTest extends TestCase
{
    private MediaLoadedSubscriber $subscriber;

    private Context $context;

    protected function setUp(): void
    {
        $thumbnailDefinition = new MediaThumbnailDefinition();
        new StaticDefinitionInstanceRegistry(
            [MediaDefinition::class, $thumbnailDefinition, MediaThumbnailSizeDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );
        $container = new ContainerBuilder();
        $hydrator = new EntityHydrator($container);
        $container->set(EntityHydrator::class, $hydrator);
        $this->subscriber = new MediaLoadedSubscriber($hydrator, $thumbnailDefinition);
        $this->context = Context::createDefaultContext();
    }

    public function testRestoresMediaTypeAndThumbnailsOnFullEntity(): void
    {
        $media = new MediaEntity();
        $media->setId(Uuid::randomHex());
        $media->setMediaTypeRaw(serialize(new ImageType()));

        $this->subscriber->unserialize(new EntityLoadedEvent(new MediaDefinition(), [$media], $this->context));

        static::assertInstanceOf(ImageType::class, $media->getMediaType());
        static::assertInstanceOf(MediaThumbnailCollection::class, $media->getThumbnails());
        static::assertCount(0, $media->getThumbnails());
    }

    public function testRestoresMediaTypeAndThumbnailsOnPartialEntity(): void
    {
        $media = new PartialEntity();
        $media->assign([
            'id' => Uuid::randomHex(),
            'mediaTypeRaw' => serialize(new ImageType()),
        ]);

        $this->subscriber->unserialize(new PartialEntityLoadedEvent(new MediaDefinition(), [$media], $this->context));

        static::assertInstanceOf(ImageType::class, $media->get('mediaType'));
        static::assertInstanceOf(MediaThumbnailCollection::class, $media->get('thumbnails'));
        static::assertCount(0, $media->get('thumbnails'));
    }

    public function testKeepsAlreadyLoadedThumbnailsOnPartialEntity(): void
    {
        $thumbnails = new MediaThumbnailCollection();

        $media = new PartialEntity();
        $media->assign([
            'id' => Uuid::randomHex(),
            'thumbnails' => $thumbnails,
        ]);

        $this->subscriber->unserialize(new PartialEntityLoadedEvent(new MediaDefinition(), [$media], $this->context));

        static::assertSame($thumbnails, $media->get('thumbnails'));
    }

    public function testKeepsProjectedThumbnailsOnFullMedia(): void
    {
        $id = Uuid::randomHex();
        $media = new MediaEntity();
        $thumbnail = (new MediaThumbnailEntity())->assign(['id' => $id, 'path' => 'thumbnail/cover.jpg']);
        $thumbnails = new MediaThumbnailCollection([$thumbnail]);
        $media->setThumbnails($thumbnails);

        $this->subscriber->unserialize(new EntityLoadedEvent(new MediaDefinition(), [$media], $this->context));

        static::assertSame($thumbnails, $media->getThumbnails());
        static::assertSame($thumbnail, $media->getThumbnails()->get($id));
    }

    #[DataProvider('mediaEntityProvider')]
    public function testHydratesProjectedRows(bool $partial, bool $withSize): void
    {
        $id = Uuid::randomHex();
        $mediaId = Uuid::randomHex();
        $sizeId = $withSize ? Uuid::randomHex() : null;
        $media = $partial ? new PartialEntity() : new MediaEntity();
        $media->assign([
            'id' => $mediaId,
            'thumbnailsRo' => [[
                'id' => $id,
                'mediaId' => $mediaId,
                'mediaThumbnailSizeId' => $sizeId,
                'width' => 200,
                'height' => 100,
                'createdAt' => '2026-01-02 03:04:05.000',
                'updatedAt' => null,
                'customFields' => '{"caption":"Café"}',
            ]],
        ]);

        if ($media instanceof PartialEntity) {
            $event = new PartialEntityLoadedEvent(new MediaDefinition(), [$media], $this->context);
        } else {
            $event = new EntityLoadedEvent(new MediaDefinition(), [$media], $this->context);
        }
        $this->subscriber->unserialize($event);

        $thumbnails = $media->get('thumbnails');
        static::assertInstanceOf(MediaThumbnailCollection::class, $thumbnails);
        $thumbnail = $thumbnails->get($id);
        static::assertNotNull($thumbnail);
        static::assertSame($mediaId, $thumbnail->getMediaId());
        static::assertSame($sizeId, $thumbnail->get('mediaThumbnailSizeId'));
        static::assertSame(200, $thumbnail->getWidth());
        static::assertSame(100, $thumbnail->getHeight());
        static::assertSame('2026-01-02 03:04:05', $thumbnail->getCreatedAt()?->format('Y-m-d H:i:s'));
        static::assertNull($thumbnail->getUpdatedAt());
        static::assertSame('Café', $thumbnail->getCustomFieldsValue('caption'));
        static::assertSame('media_thumbnail', $thumbnail->getInternalEntityName());
        static::assertSame($id, $thumbnail->getUniqueIdentifier());
        static::assertFalse($thumbnail->hasExtension(EntityReader::INTERNAL_MAPPING_STORAGE));
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function mediaEntityProvider(): iterable
    {
        yield 'full media' => [false, true];
        yield 'partial media' => [true, true];
        yield 'legacy thumbnail without size' => [false, false];
    }

    public function testDoesNotSetMediaTypeWhenRawIsMissingOnPartialEntity(): void
    {
        $media = new PartialEntity();
        $media->assign(['id' => Uuid::randomHex()]);

        $this->subscriber->unserialize(new PartialEntityLoadedEvent(new MediaDefinition(), [$media], $this->context));

        static::assertFalse($media->has('mediaType'));
        static::assertInstanceOf(MediaThumbnailCollection::class, $media->get('thumbnails'));
    }
}
