<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\Subscriber;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Media\Event\UnusedMediaSearchEvent;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Caption files are only referenced in the meta data of their video, which the unused media search does not see.
 *
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Content\Media\Subscriber\VideoCaptionUnusedMediaSubscriberTest
 */
#[Package('discovery')]
class VideoCaptionUnusedMediaSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            UnusedMediaSearchEvent::class => 'removeLinkedCaptionFiles',
        ];
    }

    public function removeLinkedCaptionFiles(UnusedMediaSearchEvent $event): void
    {
        if ($event->getUnusedIds() === []) {
            return;
        }

        $linkedIds = $this->connection->fetchFirstColumn(
            <<<'SQL'
            SELECT JSON_EXTRACT(meta_data, '$.video.captions[*].mediaId')
            FROM media
            WHERE JSON_OVERLAPS(
                JSON_EXTRACT(meta_data, '$.video.captions[*].mediaId'),
                JSON_ARRAY(:ids)
            )
            SQL,
            ['ids' => $event->getUnusedIds()],
            ['ids' => ArrayParameterType::STRING],
        );

        foreach ($linkedIds as $ids) {
            $event->markAsUsed(json_decode((string) $ids, true, flags: \JSON_THROW_ON_ERROR));
        }
    }
}
