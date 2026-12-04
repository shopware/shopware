<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\Subscriber;

use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaEvents;
use Shopware\Core\Content\Media\VideoCaption\VideoCaption;
use Shopware\Core\Content\Media\VideoCaption\VideoCaptionCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityLoadedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\PartialEntityLoadedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 */
#[Package('discovery')]
class VideoCaptionLoadedSubscriber implements EventSubscriberInterface
{
    final public const EXTENSION_NAME = 'videoCaptions';

    private bool $isLoadingCaptionFiles = false;

    /**
     * @param EntityRepository<MediaCollection> $mediaRepository
     */
    public function __construct(private readonly EntityRepository $mediaRepository)
    {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            MediaEvents::MEDIA_LOADED_EVENT => 'addVideoCaptionsExtension',
            'media.partial_loaded' => 'addVideoCaptionsExtension',
        ];
    }

    /**
     * Partially loaded media only carries captions when `metaData` is one of the requested fields.
     *
     * @param EntityLoadedEvent<MediaEntity>|PartialEntityLoadedEvent $event
     */
    public function addVideoCaptionsExtension(EntityLoadedEvent $event): void
    {
        if ($this->isLoadingCaptionFiles) {
            return;
        }

        $captionsByVideo = [];
        $captionMediaIds = [];

        foreach ($event->getEntities() as $media) {
            $metaData = $media->has('metaData') ? $media->get('metaData') : null;
            $captions = VideoCaptionCollection::fromMetaData(\is_array($metaData) ? $metaData : null);

            if ($captions->count() === 0) {
                continue;
            }

            $captionsByVideo[$media->getId()] = $captions;

            foreach ($captions->getMediaIds() as $captionMediaId) {
                $captionMediaIds[$captionMediaId] = $captionMediaId;
            }
        }

        if ($captionMediaIds === []) {
            return;
        }

        /**
         * Loading the caption files dispatches this event again.
         * Their own captions are never resolved, so stored data that links media in a cycle cannot recurse.
         */
        $this->isLoadingCaptionFiles = true;

        try {
            $files = $this->mediaRepository->search(new Criteria(array_values($captionMediaIds)), $event->getContext())->getEntities();
        } finally {
            $this->isLoadingCaptionFiles = false;
        }

        foreach ($event->getEntities() as $media) {
            $captions = $captionsByVideo[$media->getId()] ?? null;

            if ($captions === null) {
                continue;
            }

            $available = new VideoCaptionCollection();

            foreach ($captions as $caption) {
                $file = $files->get($caption->mediaId);

                if ($file === null) {
                    continue;
                }

                $available->add(new VideoCaption(
                    mediaId: $caption->mediaId,
                    language: $caption->language,
                    label: $caption->label,
                    default: $caption->default,
                    media: $file,
                ));
            }

            $media->addExtension(self::EXTENSION_NAME, $available);
        }
    }
}
