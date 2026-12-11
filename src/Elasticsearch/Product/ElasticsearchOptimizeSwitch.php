<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\Product;

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Shopware\Elasticsearch\Framework\Indexing\Event\ElasticsearchIndexAliasSwitchedEvent;
use Shopware\Elasticsearch\Framework\Indexing\Event\ElasticsearchIndexingFinishedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * @internal
 *
 * @deprecated tag:v6.8.0 - will be removed without alternative
 */
#[Package('inventory')]
class ElasticsearchOptimizeSwitch implements EventSubscriberInterface
{
    /**
     * @deprecated tag:v6.8.0 - will be removed, this app_config value will be always true
     */
    public const FLAG = 'ELASTIC_OPTIMIZE_FLAG';

    /**
     * @internal
     */
    public function __construct(
        private readonly AbstractKeyValueStorage $storage,
        private readonly Connection $connection,
        private readonly ElasticsearchHelper $helper,
        private readonly ProductDefinition $productDefinition,
    ) {
    }

    /**
     * @deprecated tag:v6.8.0 - will be removed without alternative
     */
    public static function getSubscribedEvents(): array
    {
        if (Feature::isActive('v6.8.0.0')) {
            return [];
        }

        return [
            ElasticsearchIndexingFinishedEvent::class => 'onIndexingFinished',
            ElasticsearchIndexAliasSwitchedEvent::class => 'onAliasSwitched',
        ];
    }

    /**
     * @deprecated tag:v6.8.0 - will be removed without alternative
     */
    public function onIndexingFinished(ElasticsearchIndexingFinishedEvent $event): void
    {
        Feature::throwIfActive('v6.8.0.0', Feature::deprecatedClassMessage(self::class, 'v6.8.0.0'));

        $aliasSwitchPending = $this->connection->fetchOne(
            'SELECT 1 FROM elasticsearch_index_task WHERE `entity` = :entity LIMIT 1',
            ['entity' => ProductDefinition::ENTITY_NAME]
        );

        if ($aliasSwitchPending !== false) {
            return;
        }

        $this->storage->set(self::FLAG, true);
    }

    /**
     * @deprecated tag:v6.8.0 - will be removed without alternative
     */
    public function onAliasSwitched(ElasticsearchIndexAliasSwitchedEvent $event): void
    {
        Feature::throwIfActive('v6.8.0.0', Feature::deprecatedClassMessage(self::class, 'v6.8.0.0'));

        if (!\in_array($this->helper->getIndexName($this->productDefinition), $event->getChanges(), true)) {
            return;
        }

        $this->storage->set(self::FLAG, true);
    }
}
