<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Framework;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Update\Event\UpdatePostFinishEvent;
use Shopware\Elasticsearch\Framework\Indexing\ElasticsearchIndexer;
use Shopware\Elasticsearch\Framework\Indexing\IndexMappingUpdater;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @internal
 */
#[Package('framework')]
#[AsEventListener]
class SystemUpdateListener
{
    public const CONFIG_KEY = 'elasticsearch.indexing.entities';

    /**
     * @internal
     */
    public function __construct(
        private readonly AbstractKeyValueStorage $storage,
        private readonly ElasticsearchIndexer $indexer,
        private readonly MessageBusInterface $messageBus,
        private readonly IndexMappingUpdater $mappingUpdater,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(UpdatePostFinishEvent $event): void
    {
        try {
            $this->mappingUpdater->update($event->getContext());
        } catch (\Exception $exception) {
            $this->logger->error('Elasticsearch mapping update failed, the system update continues', ['exception' => $exception]);
        }

        try {
            $this->dispatchReindex();
        } catch (\Exception $exception) {
            $this->logger->error('Elasticsearch reindex could not be scheduled, the system update continues', ['exception' => $exception]);
        }
    }

    private function dispatchReindex(): void
    {
        $entitiesToReindex = $this->storage->get(self::CONFIG_KEY, []);

        if (empty($entitiesToReindex)) {
            return;
        }

        $offset = null;
        while ($message = $this->indexer->iterate($offset)) {
            $offset = $message->getOffset();

            $this->messageBus->dispatch($message);
        }

        $this->storage->remove(self::CONFIG_KEY);
    }
}
