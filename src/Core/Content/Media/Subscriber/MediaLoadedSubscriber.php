<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\Subscriber;

use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailCollection;
use Shopware\Core\Content\Media\Aggregate\MediaThumbnail\MediaThumbnailDefinition;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityHydrator;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityReader;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityLoadedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\PartialEntityLoadedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

#[Package('discovery')]
class MediaLoadedSubscriber
{
    /**
     * @internal
     */
    public function __construct(
        private readonly EntityHydrator $hydrator,
        private readonly MediaThumbnailDefinition $thumbnailDefinition,
    ) {
    }

    /**
     * Accessed via generic entity accessors so it can serve both fully hydrated `MediaEntity`
     * instances (`media.loaded`) and `PartialEntity` instances from partial loading
     * (`media.partial_loaded`), which do not expose the typed media getters/setters.
     *
     * @param EntityLoadedEvent<MediaEntity>|PartialEntityLoadedEvent $event
     */
    public function unserialize(EntityLoadedEvent $event): void
    {
        foreach ($event->getEntities() as $media) {
            $mediaTypeRaw = $media->has('mediaTypeRaw') ? $media->get('mediaTypeRaw') : null;

            if ($mediaTypeRaw) {
                /** @phpstan-ignore shopware.unserializeUsage */
                $media->assign(['mediaType' => \unserialize($mediaTypeRaw)]);
            }

            if (($media->has('thumbnails') ? $media->get('thumbnails') : null) !== null) {
                foreach ($media->get('thumbnails') as $thumbnail) {
                    if ($thumbnail instanceof Entity && $media->has('aiOrigin')) {
                        $thumbnail->assign(['aiOrigin' => $media->get('aiOrigin')]);
                    }
                }

                continue;
            }

            /** @var list<array<string, mixed>>|string|null $rows */
            $rows = $media->has('thumbnailsRo') ? $media->get('thumbnailsRo') : null;
            $thumbnails = \is_array($rows) && $rows !== []
                ? $this->hydrateThumbnails($rows, $event->getContext())
                : new MediaThumbnailCollection();

            foreach ($thumbnails as $thumbnail) {
                if ($media->has('aiOrigin')) {
                    $thumbnail->assign(['aiOrigin' => $media->get('aiOrigin')]);
                }
            }

            $media->assign(['thumbnails' => $thumbnails]);
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function hydrateThumbnails(array $rows, Context $context): MediaThumbnailCollection
    {
        $root = $this->thumbnailDefinition->getEntityName();
        $mapped = [];
        foreach ($rows as $values) {
            $row = [];
            foreach ($values as $property => $value) {
                $field = $this->thumbnailDefinition->getField($property);
                if ($value !== null) {
                    // JSON preserves numeric types; the DAL hydrator expects raw PDO strings.
                    $value = (string) $value;
                    if ($field instanceof IdField || $field instanceof FkField) {
                        $value = Uuid::fromHexToBytes($value);
                    }
                }
                $row[$root . '.' . $property] = $value;
            }
            $mapped[] = $row;
        }

        $thumbnails = $this->hydrator->hydrate(
            new MediaThumbnailCollection(),
            $this->thumbnailDefinition->getEntityClass(),
            $this->thumbnailDefinition,
            $mapped,
            $root,
            $context,
        );

        foreach ($thumbnails as $thumbnail) {
            $thumbnail->removeExtension(EntityReader::INTERNAL_MAPPING_STORAGE);
        }

        return $thumbnails;
    }
}
