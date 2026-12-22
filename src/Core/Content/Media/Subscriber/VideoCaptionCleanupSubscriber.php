<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\Subscriber;

use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Content\Media\VideoCaption\VideoCaptionCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeleteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 */
#[Package('discovery')]
class VideoCaptionCleanupSubscriber implements EventSubscriberInterface
{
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
            EntityDeleteEvent::class => 'removeDanglingCaptionReferences',
        ];
    }

    public function removeDanglingCaptionReferences(EntityDeleteEvent $event): void
    {
        $deletedIds = array_values(array_filter($event->getIds(MediaDefinition::ENTITY_NAME), \is_string(...)));
        if ($deletedIds === []) {
            return;
        }

        $criteria = new Criteria();
        $criteria->addFilter(
            new PrefixFilter('mimeType', 'video/'),
            new MultiFilter(MultiFilter::CONNECTION_OR, array_map(
                static fn (string $deletedId): ContainsFilter => new ContainsFilter('metaData', $deletedId),
                $deletedIds,
            )),
        );

        // The user scope hides private videos, whose captions would keep pointing to the deleted file
        $videos = $event->getContext()->scope(
            Context::SYSTEM_SCOPE,
            fn (Context $context): MediaCollection => $this->mediaRepository->search($criteria, $context)->getEntities(),
        );

        $updates = [];

        foreach ($videos as $video) {
            $captions = VideoCaptionCollection::fromMetaData($video->getMetaData());
            $remaining = $captions->withoutMedia($deletedIds);

            if ($remaining->count() === $captions->count()) {
                continue;
            }

            $remaining->ensureSingleDefault();

            $updates[] = [
                'id' => $video->getId(),
                'metaData' => $remaining->applyToMetaData($video->getMetaData()),
            ];
        }

        if ($updates === []) {
            return;
        }

        $event->getContext()->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($updates): void {
            $this->mediaRepository->update($updates, $context);
        });
    }
}
